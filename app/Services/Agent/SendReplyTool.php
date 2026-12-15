<?php

namespace App\Services\Agent;

use App\Enums\NoteType;
use App\Enums\TechnicianRunState;
use App\Enums\TicketStatus;
use App\Enums\WhoType;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Services\Technician\TechnicianActionGate;
use App\Services\Technician\TechnicianReplyDrafter;
use App\Support\RequiredTicketStatus;
use App\Support\TechnicianConfig;
use LogicException;

/**
 * The AI Technician's HELD client-reply tool (A2).
 *
 * Calling send_reply lets the agent CHOOSE to draft a client-facing reply — but the
 * BODY is composed by the FENCED TechnicianReplyDrafter, never model
 * free-text. The draft is recorded as a held TechnicianRun in DraftPipeline's exact
 * shape (proposed_content = undisclosed body; proposed_meta = ['to', 'reasons'];
 * content_hash = sha256('send_reply:'.ticketId.':'.body) — the DRAFT identity/dedup
 * key; approveAndSend signs a separate approval-time hash that also binds the final
 * resolved To/CC, psa-w4e0 revise). The disclosure is appended.
 * RECIPIENT CONTRACT (psa-kt82): recipients resolve only from server-validated sources
 * — the ticket contact (the default To), the ticket-client's contacts, and addresses
 * already on the ticket's email thread — via EmailRecipientResolver, re-resolved at
 * approval time. The model never supplies an address here; the operator may edit To/CC
 * on the approval card (e.g. reply-all), but only from those validated sources.
 * Arbitrary/free-text addresses are rejected unless the staged arbitrary-recipients
 * policy is on (psa-w4e0: allow_arbitrary_email_recipients_staged or the global
 * allow_arbitrary_email_recipients — both default off). (The extra "must already be on
 * the thread" rule applies only to the direct MCP send_email path, not this staged
 * approval path.)
 *
 * NEVER AUTO-SENDS. send_reply is Approve-tier always (TechnicianTierClassifier
 * hard-codes it), so the gate records awaiting_approval WITHOUT executing. The
 * executor below is a throwing tripwire: if a misconfiguration ever routes send_reply
 * to execution, it fails loudly rather than sending AI text to a client unapproved.
 * Defense in depth, mirroring DraftPipeline::recordHeld + FlagAttentionTool.
 *
 * NOTE (A2a): this tool is built + unit-tested but is NOT yet offered to the live
 * agent loop (it is intentionally absent from TechnicianAgent's $tools). A2b wires it
 * in atomically with the DraftPipeline reply-branch subsumption, so the two never
 * double-produce a held reply.
 *
 * MCP/staff uses executeHeld(): if Chet supplies a body, that body is held verbatim
 * for cockpit review with attribution and no native drafter token spend.
 */
class SendReplyTool
{
    public function __construct(
        private readonly TechnicianActionGate $gate,
        private readonly TechnicianReplyDrafter $replyDrafter,
    ) {}

    /** The Anthropic tool definition for `send_reply`. */
    public static function definition(): array
    {
        return [
            'name' => 'send_reply',
            'description' => 'Draft a client-facing reply for this ticket when the client is awaiting a substantive response and you can genuinely move it forward. The reply is ALWAYS held for operator approval — it is never sent automatically. You do NOT write the message yourself: the system drafts the body in the team house voice; you are only deciding that a reply is warranted and why. Use only when there is an unaddressed client message that needs a real answer; if the ticket is merely awaiting us internally, awaiting the client, or has nothing new to answer, do NOT call this.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'reason' => [
                        'type' => 'string',
                        'description' => 'One to three sentences on why a client reply is warranted now and what it should address (e.g. "The client asked for an ETA on the mailbox migration; we can confirm it completes tonight"). Recorded for the approving operator — it is NOT the reply body.',
                    ],
                ],
                'required' => ['reason'],
            ],
        ];
    }

    /**
     * Draft a held client reply (or leave the ticket). Returns a short string the model
     * sees in its tool_result.
     *
     * @param  array|null  $correctionContext  When the run was correction-driven, merged into
     *                                         proposed_meta as 'informed_by_correction' so the run
     *                                         is traceable to the operator correction. Null on a
     *                                         normal run — key absent from proposed_meta.
     */
    public function execute(Ticket $ticket, array $input, ?array $correctionContext = null): string
    {
        return $this->executeInternal(
            ticket: $ticket,
            input: $input,
            correctionContext: $correctionContext,
            allowSuppliedBody: false,
            draftedBy: 'technician-drafter',
        );
    }

    /**
     * Create a held reply draft from MCP/staff. A supplied body is held verbatim
     * for cockpit approval; bodyless calls preserve the native drafter fallback.
     *
     * $tokenLabel is the caller's BARE McpToken.label, recorded so the disclosure
     * written at APPROVAL time can name the persona that drafted this (psa-u51h) —
     * $draftedBy cannot serve, being the prefixed audit label.
     *
     * @param  int|null  $runId  Set to the id of the held run THIS call created, revived or
     *                           restaged (card lA3Go3Sb r1 diff:7), so the caller reports that
     *                           run's carried status and no other's. Left null when this call
     *                           drafted nothing.
     */
    public function executeHeld(Ticket $ticket, array $input, string $draftedBy, ?string $tokenLabel = null, ?TicketStatus $statusOnApproval = null, ?int &$runId = null): string
    {
        return $this->executeInternal(
            ticket: $ticket,
            input: $input,
            correctionContext: null,
            allowSuppliedBody: true,
            draftedBy: $draftedBy,
            tokenLabel: $tokenLabel,
            statusOnApproval: $statusOnApproval,
            runId: $runId,
        );
    }

    private function executeInternal(
        Ticket $ticket,
        array $input,
        ?array $correctionContext,
        bool $allowSuppliedBody,
        string $draftedBy,
        ?string $tokenLabel = null,
        ?TicketStatus $statusOnApproval = null,
        ?int &$runId = null,
    ): string {
        $runId = null;
        $reason = trim((string) ($input['reason'] ?? ''));

        // A held form ticket is contained as a whole: nothing is drafted or recorded on it, or
        // the run would take its one intake draft before staff verify it (contract-replacement:1).
        if ($ticket->fresh()?->isUnverifiedContactIntake()) {
            return "Left ticket #{$ticket->id} (an unverified web-form intake awaits staff verification; no reply drafted).";
        }

        // "Should I reply at all?" — carried from DraftPipeline. Only draft when there is
        // an unaddressed (non-AI) client message; the bot's own ack is ai_authored and is
        // ignored, so intake-only tickets don't trigger a needless reply.
        if (! $this->hasUnaddressedClientReply($ticket)) {
            return "Left ticket #{$ticket->id} (nothing unaddressed to reply to).";
        }

        // A contained client reply cannot be answered: the drafter's context excludes it, and a
        // run recorded now would mark it addressed for good once staff verify it (c1:v2:1).
        // Its noted_at is the backdated submission time, so no time cutoff applies (c2:v2:1).
        // Wait for verification instead of drafting blind.
        if ($this->hasUnverifiedContainedClientReply($ticket)) {
            return "Left ticket #{$ticket->id} (a client message awaits staff verification; no reply drafted).";
        }

        $body = null;
        $to = null;
        $tokensUsed = 0;
        if ($allowSuppliedBody && array_key_exists('body', $input) && is_string($input['body']) && trim($input['body']) !== '') {
            $body = $input['body'];
        } else {
            // The BODY comes from the fenced drafter. A null draft means the drafter
            // declined (no AI, an AI error or an empty draft).
            $draft = $this->replyDrafter->draft($ticket, TechnicianConfig::aiActorName());
            if ($draft === null) {
                return "Left ticket #{$ticket->id} (no reply drafted).";
            }

            $body = $draft->body;
            $to = $draft->to;
            $tokensUsed = $draft->tokensUsed;
            $draftedBy = 'technician-drafter';
            // The NATIVE drafter wrote these words, in the global actor's voice (it is
            // handed aiActorName() above). Crediting the caller's persona would name a
            // persona that did not write the reply, so drop the label and let the
            // tagline fall back to the global name (psa-u51h).
            $tokenLabel = null;
        }

        $hash = hash('sha256', 'send_reply:'.$ticket->id.':'.$body);
        $meta = $this->draftMeta($to, $reason, $draftedBy, $correctionContext, $tokenLabel);
        // Card lA3Go3Sb: the MCP caller's required status, applied after an approved send
        // succeeds and re-checked against the ticket's status at approval.
        if ($statusOnApproval !== null) {
            $meta[RequiredTicketStatus::META_KEY] = $statusOnApproval->value;
            // r4: the status this call read. At approval a carried status equal to it is a
            // restatement and yields to any move made since; one that differs is a move.
            $meta[RequiredTicketStatus::SEEN_META_KEY] = $ticket->status->value;
        }

        $run = TechnicianRun::firstOrCreate(
            [
                'ticket_id' => $ticket->id,
                'action_type' => 'send_reply',
                'content_hash' => $hash,
            ],
            [
                'client_id' => $ticket->client_id,
                'state' => TechnicianRunState::AwaitingApproval,
                'proposed_content' => $body,
                'proposed_meta' => $meta,
                'confidence' => null,
                'tokens_used' => $tokensUsed,
            ],
        );

        $runId = $run->id;

        // Idempotency (mirrors ProposeCloseTool/recordHeld): an identical held draft is
        // not re-dispatched; a stale (Superseded/Done/Denied) run with the same body is
        // revived so the cockpit re-surfaces it.
        if (! $run->wasRecentlyCreated) {
            if ($run->state === TechnicianRunState::AwaitingApproval) {
                // Same body restaged: the held run carries this call's status AND the status the
                // ticket has at this call (r4, bar 4), so a restatement is judged against what
                // this call read, not what the first staging read.
                if ($statusOnApproval !== null) {
                    $changed = RequiredTicketStatus::fromRunMeta($run->proposed_meta) !== $statusOnApproval;
                    $run->update(['proposed_meta' => array_merge((array) $run->proposed_meta, [
                        RequiredTicketStatus::META_KEY => $statusOnApproval->value,
                        RequiredTicketStatus::SEEN_META_KEY => $ticket->status->value,
                    ])]);
                    $seenNote = " The ticket's status as of this call ({$ticket->status->value}) is recorded as the status this was staged against.";

                    return $changed
                        ? "Already drafted a reply for ticket #{$ticket->id}; awaiting approval. The status on approval is now {$statusOnApproval->value}.".$seenNote
                        : "Already drafted a reply for ticket #{$ticket->id}; awaiting approval.".$seenNote;
                }

                return "Already drafted a reply for ticket #{$ticket->id}; awaiting approval.";
            }

            $run->update([
                'state' => TechnicianRunState::AwaitingApproval->value,
                'proposed_content' => $body,
                'proposed_meta' => $meta,
                'confidence' => null,
                'tokens_used' => $tokensUsed,
            ]);
        }

        // Latest-held-reply-wins (carried from DraftPipeline): a fresh draft supersedes any
        // OTHER held reply for this ticket, so the cockpit shows only the newest. Safe now
        // that the agent is the SOLE producer of send_reply runs (A2b) — this can never
        // clobber another producer's draft, the very collision A2b was designed to prevent.
        // #6306: every sibling is tried; a false return does not stop the sweep.
        TechnicianRun::supersedeEach(TechnicianRun::where('ticket_id', $ticket->id)
            ->where('action_type', 'send_reply')
            ->where('state', TechnicianRunState::AwaitingApproval->value)
            ->where('id', '!=', $run->id)
            ->get());

        $this->gate->dispatch(
            actionType: 'send_reply',
            ticketId: $ticket->id,
            clientId: $ticket->client_id,
            contentHash: $hash,
            summary: "The AI Technician drafted a client reply for ticket #{$ticket->id} (awaiting approval).",
            runId: $run->id,
            // Tripwire: send_reply is Approve-tier-without-grant, so the gate records
            // awaiting_approval WITHOUT calling this. If it ever runs, a misconfiguration
            // is trying to auto-send AI text to a client — fail loudly instead.
            executor: function () use ($ticket): void {
                throw new LogicException("[Technician] send_reply must not auto-execute — a client reply is hold-for-approval. Ticket #{$ticket->id}.");
            },
            confidence: null,
        );

        return "Drafted a client reply for #{$ticket->id}; held for approval.";
    }

    /**
     * @return array<string, mixed>
     */
    private function draftMeta(?string $to, string $reason, string $draftedBy, ?array $correctionContext, ?string $tokenLabel = null): array
    {
        $meta = [];
        if ($to !== null && trim($to) !== '') {
            $meta['to'] = $to;
        }

        $meta['reasons'] = $reason !== '' ? [$reason] : [];
        $meta['drafted_by'] = $draftedBy;
        // Bare label for approval-time persona resolution; null on natively-drafted
        // runs, which are in the global actor's voice (psa-u51h).
        $meta['drafted_by_token'] = $tokenLabel;

        if ($correctionContext !== null) {
            $meta['informed_by_correction'] = $correctionContext;
        }

        return $meta;
    }

    /**
     * True when the latest client (non-AI EndUser) reply is newer than our latest reply
     * draft — i.e. there is an unaddressed client message. At intake (no client reply note
     * yet) it is true iff we have never drafted a reply. Carried verbatim from
     * DraftPipeline so the agent's "should I reply" judgement matches the retired pipeline.
     * (A2b consolidates this when DraftPipeline's reply branch is retired.)
     */
    private function hasUnaddressedClientReply(Ticket $ticket): bool
    {
        // Contained web-form replies count: only noted_at is read, never the body (r2 diff:1).
        $latestClientReply = $ticket->notes()
            ->where('note_type', NoteType::Reply->value)
            ->where('ai_authored', false)
            ->where('who_type', WhoType::EndUser->value)
            ->latest('noted_at')
            ->first();

        $latestReplyRun = TechnicianRun::where('ticket_id', $ticket->id)
            ->where('action_type', 'send_reply')
            ->latest('created_at')
            ->first();

        if (! $latestClientReply) {
            return $latestReplyRun === null; // intake: draft once
        }

        // A web-form reply first becomes answerable when staff verify it; its noted_at is the
        // backdated submission time, so it is unaddressed if verified after our latest draft.
        return $latestReplyRun === null
            || $latestReplyRun->created_at === null
            || $latestReplyRun->created_at->lt($latestClientReply->noted_at)
            || $this->hasIntakeReplyVerifiedAfter($ticket, $latestReplyRun->created_at);
    }

    /** True while any untrashed unverified web-form client reply exists on the ticket. */
    private function hasUnverifiedContainedClientReply(Ticket $ticket): bool
    {
        return $ticket->notes()->withoutTrashed()
            ->where('note_type', NoteType::Reply->value)
            ->where('ai_authored', false)
            ->where('who_type', WhoType::EndUser->value)
            ->where('contact_intake_origin', true)
            ->whereNull('contact_intake_verified_at')
            ->exists();
    }

    /** True when a web-form client reply was verified after the given reply-draft time. */
    private function hasIntakeReplyVerifiedAfter(Ticket $ticket, \DateTimeInterface $since): bool
    {
        return $ticket->notes()->withoutTrashed()
            ->where('note_type', NoteType::Reply->value)
            ->where('ai_authored', false)
            ->where('who_type', WhoType::EndUser->value)
            ->where('contact_intake_origin', true)
            ->where('contact_intake_verified_at', '>', $since)
            ->exists();
    }
}
