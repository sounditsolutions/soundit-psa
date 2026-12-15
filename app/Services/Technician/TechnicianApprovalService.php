<?php

namespace App\Services\Technician;

use App\Enums\NoteType;
use App\Enums\TechnicianRunState;
use App\Enums\TicketStatus;
use App\Enums\WhoType;
use App\Models\Asset;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\TicketNote;
use App\Models\User;
use App\Services\Email\EmailRecipientResolver;
use App\Services\Email\RecipientContext;
use App\Services\Email\RecipientValidationException;
use App\Services\Email\ResolvedRecipients;
use App\Services\EmailService;
use App\Services\Mcp\StaffCalendarToolExecutor;
use App\Services\Mcp\StaffCippWriteToolExecutor;
use App\Services\Mcp\StaffControlDOnboardingToolExecutor;
use App\Services\Mcp\StaffHuntressActionToolExecutor;
use App\Services\Mcp\StaffMeshAdminToolExecutor;
use App\Services\Mcp\StaffPrepayInvoiceToolExecutor;
use App\Services\Mcp\StaffTacticalActionToolExecutor;
use App\Services\Mcp\StaffTacticalAdminToolExecutor;
use App\Services\TicketService;
use App\Support\ClientSendOutcome;
use App\Support\RequiredTicketStatus;
use App\Support\StatusApplyOutcome;
use App\Support\TechnicianConfig;
use App\Support\TicketStatusMoveRefused;
use Illuminate\Support\Facades\Log;

/**
 * Turns a held draft into a real, human-approved, single-use client send (Plan 1B).
 * The run-state CAS latch (claimForExecution) makes it exactly-once even on a
 * double-tap / replayed grant; the gate enforces the signed identity-bound grant;
 * disclosure is appended by this sending layer. Recipients resolve only from
 * server-validated sources (the ticket contact, the ticket-client's contacts, and
 * addresses already on the ticket's email thread) via EmailRecipientResolver,
 * re-resolved at approval time (gate 3): the model/operator supply REFERENCES, never
 * free-text. Arbitrary addresses (not a known contact or thread participant) are
 * rejected unless the STAGED arbitrary-recipients policy is on (psa-w4e0:
 * allow_arbitrary_email_recipients_staged, or the global knob — both default off);
 * when admitted they are syntax-validated, prefilled + highlighted on the approval
 * card, and counted in the audit summary. The approval-time grant + audit hash binds
 * the CANONICAL RESOLVED PAYLOAD — body AND final To/CC (ResolvedRecipients::
 * hashPayload) — and the full resolved audience is persisted on the append-only
 * audit row (approved_recipients) inside the gate transaction, so the approved
 * recipient set can neither be swapped under the signed hash nor lost when delivery
 * fails (psa-w4e0 revise). The email is sent AFTER the gate transaction, never
 * inside it.
 */
class TechnicianApprovalService
{
    public const OPERATOR_APPROVED_CLOSE_NOTE = 'Closed by AI Technician (operator-approved).';

    public function __construct(
        private readonly TechnicianActionGate $gate,
        private readonly TechnicianDisclosure $disclosure,
        private readonly EmailService $email,
        private readonly EmailRecipientResolver $recipients,
    ) {}

    /**
     * #6256: close the run inside the gate transaction, or roll the transaction back. A false
     * advanceTo() means this request no longer holds the claim; throwing undoes the note,
     * status change or merge and the executed audit row, and no email is sent after it. This
     * keeps send_reply's RECOVERY_SAFE premise: a run still Executing never sent. approveClose
     * calls it BEFORE changeStatus, whose notification a rollback cannot recall (#6303).
     */
    private static function closeOrRollBack(TechnicianRun $run): void
    {
        if (! $run->advanceTo(TechnicianRunState::Done)) {
            throw new RunClaimLostException((int) $run->id);
        }
    }

    /**
     * #6256: the result when closeOrRollBack() rolled the transaction back. #6311: the rollback
     * also removed the gate's audit row, so this writes the durable record, outside the rolled
     * back transaction: one warning line with the run id and action type only.
     */
    private static function claimLost(TechnicianRun $run): TechnicianApprovalResult
    {
        Log::warning('[Technician] approval rolled back: this request no longer holds the run', [
            'run_id' => $run->id, 'action' => $run->action_type,
        ]);

        return new TechnicianApprovalResult('gate_declined', message: 'Nothing was applied: this request no longer holds the run, so its changes were rolled back. Check the run\'s current state before acting on it again.');
    }

    /**
     * The persona that DRAFTED this run, for note attribution and the AI half of the
     * dual credit (psa-u51h). Lives on the run itself so the cockpit approval card
     * previews the SAME drafter this send credits (psa-u51h.2).
     */
    private function drafterName(TechnicianRun $run): string
    {
        return $run->drafterDisplayName();
    }

    /**
     * Dual credit for the approved send: the AI that drafted it AND the technician who
     * reviewed and sent it (Charlie's rule — this path is human-approved, unlike the
     * auto-sent path, which keeps the AI-only banner). An approver that no longer
     * resolves to a named user degrades to AI-only rather than crediting a phantom
     * human (manager ruling, psa-u51h Q3).
     */
    private function disclosedForApproval(string $body, string $drafterName, int $approverId): string
    {
        $approverName = (string) (User::find($approverId)?->name ?? '');

        $disclosed = $this->disclosure->withDualDisclosure($body, $drafterName, $approverName);
        $this->disclosure->assertPresent($disclosed); // fail-closed pre-send check

        return $disclosed;
    }

    private function resolveRecipients(Ticket $ticket, array $to, array $cc): ResolvedRecipients
    {
        // Every send below is operator-approved from the cockpit (the recipient list is
        // on the card), so the STAGED arbitrary-recipients policy applies — never the
        // immediate path's global-only knob.
        return $this->recipients->resolve(
            $ticket, $to, $cc, RecipientContext::Staged,
            TechnicianConfig::stagedSendsAllowArbitraryRecipients(),
            TechnicianConfig::directEmailNewRecipients(),
        );
    }

    public function approveAndSend(TechnicianRun $run, string $body, int $approverId, array $to = [], array $cc = []): TechnicianApprovalResult
    {
        $body = trim($body);

        // Single-use latch: only the winner of the CAS proceeds.
        if ($body === '' || ! $run->claimForExecution()) {
            return new TechnicianApprovalResult('already_handled');
        }

        $ticket = $run->ticket;
        $actorId = TechnicianConfig::aiActorUserId();
        $actorName = $this->drafterName($run);

        // GATE 3: re-resolve the operator's recipients at execution time — a ref that no
        // longer resolves (person deleted/re-parented, arbitrary knob off) fails closed
        // BEFORE any note is written or email sent.
        if (! $ticket) {
            $run->releaseClaim();

            return new TechnicianApprovalResult('gate_declined');
        }
        // Card lA3Go3Sb: re-check the run's status against the ticket's CURRENT status
        // before anything is written. A run staged before this shipped carries none. A
        // restatement of the status seen at staging is not checked; it yields (r4).
        $statusOnApproval = RequiredTicketStatus::fromRunMeta($run->proposed_meta);
        $seenAtStaging = RequiredTicketStatus::seenFromRunMeta($run->proposed_meta);
        if ($declined = $this->declineMovedTicket($run, $ticket, $statusOnApproval, $seenAtStaging, 'send_reply')) {
            return $declined;
        }
        try {
            $resolved = $this->resolveRecipients($ticket, $to, $cc);
        } catch (RecipientValidationException $e) {
            $run->releaseClaim();

            return new TechnicianApprovalResult('recipient_invalid', null, $e->getMessage());
        } catch (\Throwable $e) {
            // Unexpected error (e.g. a DB failure inside candidates()) — release the claim
            // so the run is retryable, never stranded in Executing.
            $run->releaseClaim();

            throw $e;
        }

        try {
            // The grant binds the EXACT (possibly edited) body the operator approved AND
            // the final resolved To/CC — a recipient swap is a different action (psa-w4e0
            // revise; same canonical payload as the stage/direct keys).
            $hash = hash('sha256', 'send_reply:'.$run->ticket_id.':'.$resolved->hashPayload($body));
            $token = TechnicianApprovalGrant::issue('send_reply', $run->ticket_id, $hash, $approverId);

            $disclosed = $this->disclosedForApproval($body, $actorName, $approverId);

            $createdNote = null;

            $result = $this->gate->dispatch(
                actionType: 'send_reply',
                ticketId: $run->ticket_id,
                clientId: $run->client_id,
                contentHash: $hash,
                summary: 'Operator-approved client reply. ['.$resolved->auditDescriptor().']',
                runId: $run->id,
                executor: function () use ($ticket, $actorId, $actorName, $disclosed, $run, &$createdNote): void {
                    $createdNote = TicketNote::create([
                        'ticket_id' => $ticket->id,
                        'author_id' => $actorId,
                        'author_name' => $actorName,
                        'who_type' => WhoType::Agent,
                        'ai_authored' => true,
                        'body' => $disclosed,
                        'note_type' => NoteType::Reply,
                        'is_private' => false,
                        'noted_at' => now(),
                    ]);
                    self::closeOrRollBack($run); // note + audit + state commit atomically
                },
                approvalToken: $token,
                approverUserId: $approverId,
                // Durable pre-send record: the exact approved audience lands on the
                // append-only audit row inside the gate transaction — a failed delivery
                // still leaves the attempted recipients on record.
                approvedRecipients: $resolved->toAuditArray(),
            );
        } catch (RunClaimLostException) {
            return self::claimLost($run);
        } catch (\Throwable $e) {
            // Unexpected throw between claim and email send — revert so the operator can retry.
            $run->releaseClaim();
            throw $e;
        }

        if ($result->status !== 'executed' || $createdNote === null) {
            // Gate declined (kill-switch flipped in-flight, etc.) — un-latch so the operator can retry.
            $run->releaseClaim();

            return new TechnicianApprovalResult('gate_declined');
        }

        // Recipients are the operator-approved, server-validated set (resolved above). Sent after the gate tx.
        $sent = $this->sendEmail($ticket, $createdNote, $resolved);

        return $this->sentResult($ticket, $createdNote, $statusOnApproval, $seenAtStaging, $sent, 'send_reply', 'sent', $resolved);
    }

    /**
     * Approve a held propose_close run through the gate (atomic + audited). Mirrors
     * approveAndSend exactly: single-use CAS latch, hash recompute, signed grant,
     * try/catch-releaseClaim (CO-3), releaseClaim on non-executed. No body, no email.
     *
     * The applied TERMINAL TARGET and closing note come from the RUN, never a hardcoded
     * Closed (psa-d9ayt): a close_ticket-originated run (stageClose) carries the requested
     * target in proposed_meta.close_status and a resolution_summary in proposed_content —
     * honor BOTH, so a staged status=resolved RESOLVES (not closes) and the summary is
     * written as the closing note AND the ticket resolution. Staging changes governance,
     * not action semantics: this must match the immediate closeTicket path exactly, side
     * effects included (Resolved notifies the client via changeStatus; Closed stays silent).
     * A LEGACY propose_close run (ProposeCloseTool) has no close_status marker → the
     * generic operator-approved note, Closed, and no resolution, exactly as before.
     */
    public function approveClose(TechnicianRun $run, int $approverId): TechnicianApprovalResult
    {
        // Single-use latch: only the winner of the CAS proceeds.
        if (! $run->claimForExecution()) {
            return new TechnicianApprovalResult('already_handled');
        }

        $target = $this->approvedCloseTarget($run);
        [$closeNote, $resolution] = $this->approvedCloseNoteAndResolution($run);

        $statusNoteId = null;

        try {
            // Bind the terminal target INTO the grant + audit hash: the approver approves a
            // specific transition and the audit records which one. The hash is recomputed at
            // approval time and only ever compared issue-vs-verify (never against the stored
            // run.content_hash), so this binding is safe for legacy runs too.
            $hash = hash('sha256', 'propose_close:'.$run->ticket_id.':'.$target->value.':'.$run->proposed_content);
            $token = TechnicianApprovalGrant::issue('propose_close', $run->ticket_id, $hash, $approverId);

            $result = $this->gate->dispatch(
                actionType: 'propose_close',
                ticketId: $run->ticket_id,
                clientId: $run->client_id,
                contentHash: $hash,
                summary: 'Operator-approved '.$target->label().'.',
                runId: $run->id,
                executor: function () use ($run, $target, $closeNote, $resolution, &$statusNoteId): void {
                    $ticket = $run->ticket; // belongsTo — null if the ticket was (soft-)deleted
                    // CO-23 + CO-Fix6: capture the fresh model once so both the guard and
                    // changeStatus operate on the same (current) row. If the ticket is gone —
                    // the relation returned null (soft-deleted: the default scope hides it),
                    // hard-deleted (fresh() returns null), or soft-deleted mid-flight (fresh()
                    // strips scopes, so it comes back TRASHED, not null) — treat as already-gone.
                    $fresh = $ticket?->fresh();
                    if ($fresh === null || $fresh->trashed()) {
                        self::closeOrRollBack($run);

                        return;
                    }

                    // Already at the requested terminal state, or the proposal is now STALE —
                    // the ticket moved to a terminal state that no longer permits this transition
                    // (e.g. a human Closed it under a pending resolve; Closed→Resolved is not a
                    // legal move). Treat as already-handled rather than letting changeStatus throw.
                    if ($fresh->status === $target
                        || ! in_array($target, $fresh->status->allowedTransitions(), true)) {
                        self::closeOrRollBack($run);

                        return;
                    }
                    // #6303: fence first. changeStatus notifies the client inside this transaction
                    // and a rollback cannot recall that, so a lost claim must throw before it runs.
                    // The fenced UPDATE locks the run row until commit, so no one re-claims meanwhile.
                    self::closeOrRollBack($run);
                    // Using $fresh ensures the status-change note's "from" state is accurate.
                    app(TicketService::class)->changeStatus(
                        $fresh,
                        $target,
                        TechnicianConfig::aiActorUserId(),
                        $closeNote,
                        $resolution,
                    );
                    $statusNoteId = TicketNote::query()
                        ->where('ticket_id', $fresh->id)
                        ->where('note_type', NoteType::StatusChange->value)
                        ->where('status_to', $target->value)
                        ->where('body', $closeNote)
                        ->latest('id')
                        ->value('id');
                },
                approvalToken: $token,
                approverUserId: $approverId,
                confidence: null,
            );
        } catch (RunClaimLostException) {
            return self::claimLost($run);
        } catch (\Throwable $e) {
            // Unexpected throw between claim and execution — revert so the operator can retry.
            $run->releaseClaim();
            throw $e;
        }

        if ($result->status !== 'executed') {
            // Gate declined (kill-switch, client exclusion, etc.) — un-latch so the operator can retry.
            $run->releaseClaim();

            return new TechnicianApprovalResult('gate_declined');
        }

        if ($statusNoteId === null) {
            return new TechnicianApprovalResult('already_handled');
        }

        // 'resolved' vs 'closed' so the cockpit flash + undo lane name the transition the
        // operator actually approved (Closed stays silent — CO-18; Resolved notified via changeStatus).
        return new TechnicianApprovalResult(
            $target === TicketStatus::Resolved ? 'resolved' : 'closed',
            noteId: (int) $statusNoteId,
        );
    }

    /**
     * The terminal target an approved close applies. close_ticket-originated runs carry the
     * requested target in proposed_meta.close_status; legacy propose_close runs (no marker)
     * default to Closed. Fail-safe: an unrecognized or non-terminal marker also falls back to
     * Closed — never a non-terminal status (the historical, safe default).
     */
    private function approvedCloseTarget(TechnicianRun $run): TicketStatus
    {
        $raw = data_get($run->proposed_meta, 'close_status');
        $status = is_string($raw) ? TicketStatus::tryFrom($raw) : null;

        return $status !== null && $status->isTerminal() ? $status : TicketStatus::Closed;
    }

    /**
     * The closing status-change note body and the ticket resolution an approved close writes.
     * A close_ticket-originated run (close_status marker present) uses its resolution_summary
     * (proposed_content) as BOTH — no silent close. A legacy propose_close run keeps the generic
     * operator-approved note and writes NO resolution (its proposed_content is a reason, not a
     * client-facing resolution).
     *
     * @return array{0: string, 1: ?string} [note body, resolution]
     */
    private function approvedCloseNoteAndResolution(TechnicianRun $run): array
    {
        $isCloseTicketOriginated = data_get($run->proposed_meta, 'close_status') !== null;
        $summary = trim((string) $run->proposed_content);

        if ($isCloseTicketOriginated && $summary !== '') {
            return [$summary, $summary];
        }

        return [self::OPERATOR_APPROVED_CLOSE_NOTE, null];
    }

    public function approveStagedEmail(TechnicianRun $run, string $body, int $approverId, array $to = [], array $cc = []): TechnicianApprovalResult
    {
        return $this->approveStagedBodyAction(
            run: $run,
            body: $body,
            approverId: $approverId,
            actionType: 'stage_email',
            noteType: NoteType::Reply,
            summary: 'Operator-approved staged client email.',
            sendsEmail: true,
            successStatus: 'sent',
            to: $to,
            cc: $cc,
        );
    }

    public function approveStagedPublicNote(TechnicianRun $run, string $body, int $approverId): TechnicianApprovalResult
    {
        return $this->approveStagedBodyAction(
            run: $run,
            body: $body,
            approverId: $approverId,
            actionType: 'stage_public_note',
            noteType: NoteType::Note,
            summary: 'Operator-approved staged public note.',
            sendsEmail: false,
            successStatus: 'published',
        );
    }

    /** Intake has its own pair contract: either ticket may be the survivor. */
    public function intakeMerge(TechnicianRun $run, int $survivorId, int $suggestedTicketId, int $approverId): TechnicianApprovalResult
    {
        if ($run->action_type !== 'intake_route' || ! $run->claimForExecution()) {
            return new TechnicianApprovalResult('already_handled');
        }

        try {
            // Hold the pair through validation, gate execution and the merge. The
            // gate nests its audit transaction here, so no partial merge can commit.
            $result = \Illuminate\Support\Facades\DB::transaction(function () use ($run, $survivorId, $suggestedTicketId, $approverId) {
                $run->refresh();
                $meta = $run->proposed_meta ?? [];
                $createdId = (int) $run->ticket_id;
                $suggestedId = (int) ($meta['suggested_ticket_id'] ?? 0);
                if (($meta['decision'] ?? null) !== 'attach' || ($meta['attached'] ?? false)
                    || (int) ($meta['created_ticket_id'] ?? 0) !== $createdId
                    || $suggestedId !== $suggestedTicketId
                    || $createdId <= 0 || $suggestedId <= 0 || $createdId === $suggestedId
                    || ! in_array($survivorId, [$createdId, $suggestedId], true)) {
                    return new TechnicianApprovalResult('gate_declined');
                }

                $tickets = Ticket::query()->whereIn('id', [$createdId, $suggestedId])
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $survivor = $tickets->get($survivorId);
                $loser = $tickets->get($survivorId === $createdId ? $suggestedId : $createdId);
                if (! $survivor || ! $loser
                    || $survivor->client_id !== $run->client_id || $loser->client_id !== $run->client_id
                    || $survivor->parent_ticket_id || $loser->parent_ticket_id
                    || ! $survivor->status->isOpen() || ! $loser->status->isOpen()
                    || $loser->childTickets()->exists()) {
                    return new TechnicianApprovalResult('gate_declined');
                }

                // Reuse the always-human merge gate, NOT approveMerge's pinned
                // primary pair. The grant binds the operator's chosen direction.
                $hash = hash('sha256', 'intake_merge:'.$run->id.':'.$survivor->id.':'.$loser->id);
                $token = TechnicianApprovalGrant::issue('propose_merge', $run->ticket_id, $hash, $approverId);
                $gateResult = $this->gate->dispatch(
                    actionType: 'propose_merge',
                    ticketId: $run->ticket_id,
                    clientId: $run->client_id,
                    contentHash: $hash,
                    summary: 'Operator-confirmed intake merge: '.$loser->display_id.' into '.$survivor->display_id.'.',
                    runId: $run->id,
                    executor: function () use ($run, $survivor, $loser, $approverId): void {
                        app(TicketService::class)->mergeTickets($survivor, $loser, $approverId);
                        // #6306: every sibling is tried; a false return does not stop the sweep.
                        TechnicianRun::supersedeEach(TechnicianRun::query()->where('ticket_id', $loser->id)
                            ->whereKeyNot($run->id)
                            ->where('state', TechnicianRunState::AwaitingApproval->value)
                            ->get());
                        self::closeOrRollBack($run);
                    },
                    approvalToken: $token,
                    approverUserId: $approverId,
                );

                return new TechnicianApprovalResult($gateResult->status === 'executed' ? 'merged' : 'gate_declined');
            });
        } catch (RunClaimLostException) {
            return self::claimLost($run);
        } catch (\Throwable $e) {
            $run->releaseClaim();
            throw $e;
        }

        if ($result->status !== 'merged') {
            $run->releaseClaim();
        }

        return $result;
    }

    public function approveMerge(TechnicianRun $run, int $approverId): TechnicianApprovalResult
    {
        if ($run->action_type !== 'propose_merge' || ! $run->claimForExecution()) {
            return new TechnicianApprovalResult('already_handled');
        }

        $pair = $this->validMergePair($run);
        if ($pair === null) {
            $run->releaseClaim();

            return new TechnicianApprovalResult('gate_declined');
        }

        [$primary, $secondary] = $pair;

        try {
            $hash = hash('sha256', 'propose_merge:'.$primary->id.':'.$secondary->id.':'.$run->proposed_content);
            $token = TechnicianApprovalGrant::issue('propose_merge', $run->ticket_id, $hash, $approverId);

            $result = $this->gate->dispatch(
                actionType: 'propose_merge',
                ticketId: $run->ticket_id,
                clientId: $run->client_id,
                contentHash: $hash,
                summary: 'Operator-approved ticket merge.',
                runId: $run->id,
                executor: function () use ($run, $primary, $secondary, $approverId): void {
                    app(TicketService::class)->mergeTickets($primary, $secondary, $approverId);

                    // #6306: every sibling is tried; a false return does not stop the sweep.
                    TechnicianRun::supersedeEach(TechnicianRun::query()
                        ->where('ticket_id', $secondary->id)
                        ->whereKeyNot($run->id)
                        ->where('state', TechnicianRunState::AwaitingApproval->value)
                        ->get());

                    self::closeOrRollBack($run);
                },
                approvalToken: $token,
                approverUserId: $approverId,
                confidence: null,
            );
        } catch (RunClaimLostException) {
            return self::claimLost($run);
        } catch (\Throwable $e) {
            $run->releaseClaim();
            throw $e;
        }

        if ($result->status !== 'executed') {
            $run->releaseClaim();

            return new TechnicianApprovalResult('gate_declined');
        }

        return new TechnicianApprovalResult('merged');
    }

    /**
     * Approve a staged asset merge (#584). Revalidates the pair at approval
     * time — either asset gone, cross-client, already merged, newly conflicting
     * external identities, or a Tactical agent record now on both sides declines
     * rather than executes.
     * AssetService::mergeAssets re-enforces every guard inside its transaction
     * as the inner layer.
     */
    public function approveAssetMerge(TechnicianRun $run, int $approverId): TechnicianApprovalResult
    {
        if ($run->action_type !== 'propose_asset_merge' || ! $run->claimForExecution()) {
            return new TechnicianApprovalResult('already_handled');
        }

        $pair = $this->validAssetMergePair($run);
        if ($pair === null) {
            $run->releaseClaim();

            return new TechnicianApprovalResult('gate_declined');
        }

        [$survivor, $duplicate] = $pair;

        try {
            $hash = hash('sha256', 'propose_asset_merge:'.$survivor->id.':'.$duplicate->id.':'.$run->proposed_content);
            $token = TechnicianApprovalGrant::issue('propose_asset_merge', $run->ticket_id, $hash, $approverId);

            $result = $this->gate->dispatch(
                actionType: 'propose_asset_merge',
                ticketId: $run->ticket_id,
                clientId: $run->client_id,
                contentHash: $hash,
                summary: 'Operator-approved asset merge.',
                runId: $run->id,
                executor: function () use ($run, $survivor, $duplicate, $approverId): void {
                    app(\App\Services\AssetService::class)->mergeAssets($survivor, $duplicate, $approverId);

                    self::closeOrRollBack($run);
                },
                approvalToken: $token,
                approverUserId: $approverId,
                confidence: null,
            );
        } catch (RunClaimLostException) {
            return self::claimLost($run);
        } catch (\Throwable $e) {
            $run->releaseClaim();
            throw $e;
        }

        if ($result->status !== 'executed') {
            $run->releaseClaim();

            return new TechnicianApprovalResult('gate_declined');
        }

        return new TechnicianApprovalResult('merged');
    }

    /** @return array{0: Asset, 1: Asset}|null */
    private function validAssetMergePair(TechnicianRun $run): ?array
    {
        $meta = $run->proposed_meta ?? [];
        $survivorId = (int) ($meta['survivor_asset_id'] ?? 0);
        $duplicateId = (int) ($meta['duplicate_asset_id'] ?? 0);

        if ($survivorId <= 0 || $duplicateId <= 0 || $survivorId === $duplicateId) {
            return null;
        }

        // Survivor must still be live and unmerged; the duplicate may be
        // retired (trashed) but not already merged away.
        $survivor = Asset::query()->find($survivorId);
        $duplicate = Asset::withTrashed()->find($duplicateId);

        if (! $survivor || ! $duplicate) {
            return null;
        }

        if ($survivor->client_id !== $run->client_id || $duplicate->client_id !== $run->client_id) {
            return null;
        }

        if ($survivor->merged_into_asset_id !== null || $duplicate->merged_into_asset_id !== null) {
            return null;
        }

        $assetService = app(\App\Services\AssetService::class);

        if ($assetService->assetMergeIdentityConflicts($survivor, $duplicate) !== []) {
            return null;
        }

        // mergeAssets refuses a pair where BOTH rows carry a Tactical agent record
        // with a RuntimeException, and this method's caller rethrows anything the
        // executor throws — so revalidate it here and decline the card instead.
        if ($assetService->assetMergeHasTacticalConflict($survivor, $duplicate)) {
            return null;
        }

        return [$survivor, $duplicate];
    }

    public function approveStagedTacticalAction(TechnicianRun $run, int $approverId): TechnicianApprovalResult
    {
        return app(StaffTacticalActionToolExecutor::class)->approveStagedRun($run, $approverId);
    }

    public function approveStagedTacticalAdminAction(TechnicianRun $run, int $approverId): TechnicianApprovalResult
    {
        return app(StaffTacticalAdminToolExecutor::class)->approveStagedRun($run, $approverId);
    }

    public function approveStagedCippWriteAction(TechnicianRun $run, int $approverId, array $approvalInputs = []): TechnicianApprovalResult
    {
        return app(StaffCippWriteToolExecutor::class)->approveStagedRun($run, $approverId, $approvalInputs);
    }

    public function approveStagedCalendarAction(TechnicianRun $run, int $approverId): TechnicianApprovalResult
    {
        return app(StaffCalendarToolExecutor::class)->approveStagedRun($run, $approverId);
    }

    public function approveStagedHuntressAction(TechnicianRun $run, int $approverId): TechnicianApprovalResult
    {
        return app(StaffHuntressActionToolExecutor::class)->approveStagedRun($run, $approverId);
    }

    public function approveStagedMeshAdminAction(TechnicianRun $run, int $approverId): TechnicianApprovalResult
    {
        return app(StaffMeshAdminToolExecutor::class)->approveStagedRun($run, $approverId);
    }

    public function approveStagedControlDOnboarding(TechnicianRun $run, int $approverId): TechnicianApprovalResult
    {
        return app(StaffControlDOnboardingToolExecutor::class)->approveStagedRun($run, $approverId);
    }

    public function approveStagedPrepayInvoice(TechnicianRun $run, int $approverId): TechnicianApprovalResult
    {
        return app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($run, $approverId);
    }

    public function deny(TechnicianRun $run): bool
    {
        return $run->deny();
    }

    private function approveStagedBodyAction(
        TechnicianRun $run,
        string $body,
        int $approverId,
        string $actionType,
        NoteType $noteType,
        string $summary,
        bool $sendsEmail,
        string $successStatus,
        array $to = [],
        array $cc = [],
    ): TechnicianApprovalResult {
        $body = trim($body);

        if ($body === '' || $run->action_type !== $actionType || ! $run->claimForExecution()) {
            return new TechnicianApprovalResult('already_handled');
        }

        $ticket = $run->ticket;
        if (! $ticket) {
            $run->releaseClaim();

            return new TechnicianApprovalResult('gate_declined');
        }

        // Card lA3Go3Sb: re-check the run's status against the ticket's CURRENT status
        // before anything is written. A run staged before this shipped carries none and
        // executes as before, with no status change. A restatement of the status seen at
        // staging is not checked; it yields (r4).
        $statusOnApproval = RequiredTicketStatus::fromRunMeta($run->proposed_meta);
        $seenAtStaging = RequiredTicketStatus::seenFromRunMeta($run->proposed_meta);
        if ($declined = $this->declineMovedTicket($run, $ticket, $statusOnApproval, $seenAtStaging, $actionType)) {
            return $declined;
        }

        // GATE 3: for the email-sending path, re-resolve recipients at execution — fail closed.
        $resolved = null;
        if ($sendsEmail) {
            try {
                $resolved = $this->resolveRecipients($ticket, $to, $cc);
            } catch (RecipientValidationException $e) {
                $run->releaseClaim();

                return new TechnicianApprovalResult('recipient_invalid', null, $e->getMessage());
            } catch (\Throwable $e) {
                // Unexpected error — release the claim so the run is retryable, not stranded.
                $run->releaseClaim();

                throw $e;
            }
        }

        $actorId = TechnicianConfig::aiActorUserId();
        $actorName = $this->drafterName($run);
        $applied = null;

        try {
            // Email-sending action: the grant + audit hash binds body AND the final
            // resolved To/CC (psa-w4e0 revise — recipient swap ⇒ different hash). The
            // no-email action (stage_public_note) has no audience, so body-only stands.
            $hash = hash('sha256', $actionType.':'.$run->ticket_id.':'.($resolved !== null ? $resolved->hashPayload($body) : $body));
            $token = TechnicianApprovalGrant::issue($actionType, $run->ticket_id, $hash, $approverId);

            $disclosed = $this->disclosedForApproval($body, $actorName, $approverId);

            $createdNote = null;

            $result = $this->gate->dispatch(
                actionType: $actionType,
                ticketId: $run->ticket_id,
                clientId: $run->client_id,
                contentHash: $hash,
                // Counts-only recipient descriptor (never addresses) — flags approvals
                // that included recipients outside the client's known contacts.
                summary: $resolved !== null ? $summary.' ['.$resolved->auditDescriptor().']' : $summary,
                runId: $run->id,
                executor: function () use ($ticket, $actorId, $actorName, $disclosed, $noteType, $run, $sendsEmail, $statusOnApproval, $seenAtStaging, $actionType, &$createdNote, &$applied): void {
                    $createdNote = TicketNote::create([
                        'ticket_id' => $ticket->id,
                        'author_id' => $actorId,
                        'author_name' => $actorName,
                        'who_type' => WhoType::Agent,
                        'ai_authored' => true,
                        'body' => $disclosed,
                        'note_type' => $noteType,
                        'is_private' => false,
                        'noted_at' => now(),
                    ]);
                    // Notes-only (stage_public_note): the note and the status commit together.
                    // A client send applies its status only after the send succeeds (below).
                    if (! $sendsEmail && $statusOnApproval !== null) {
                        // $seen is the status the ticket had at staging, so a restatement
                        // yields to a move made at any point since (r4, bar 2).
                        $applied = app(TicketService::class)->applyStatusWithinTransaction($ticket, $statusOnApproval, $actorId, RequiredTicketStatus::portalNoticeFor($actionType), $actionType, $seenAtStaging);
                    }
                    self::closeOrRollBack($run);
                },
                approvalToken: $token,
                approverUserId: $approverId,
                confidence: null,
                // Durable pre-send record (email path only): the exact approved audience
                // is committed on the append-only audit row before the external send.
                approvedRecipients: $resolved?->toAuditArray(),
            );
        } catch (RunClaimLostException) {
            return self::claimLost($run);
        } catch (TicketStatusMoveRefused $e) {
            // The ticket moved under this approval: the note and audit rolled back with it.
            $run->releaseClaim();

            return new TechnicianApprovalResult('gate_declined', message: $e->getMessage().' '.RequiredTicketStatus::NOTHING_WRITTEN);
        } catch (\Throwable $e) {
            $run->releaseClaim();
            throw $e;
        }

        if ($result->status !== 'executed' || $createdNote === null) {
            $run->releaseClaim();

            return new TechnicianApprovalResult('gate_declined');
        }

        if ($sendsEmail) {
            $sent = $this->sendEmail($ticket, $createdNote, $resolved);

            return $this->sentResult($ticket, $createdNote, $statusOnApproval, $seenAtStaging, $sent, $actionType, $successStatus, $resolved);
        }

        if ($applied === StatusApplyOutcome::Yielded) {
            return new TechnicianApprovalResult($successStatus, $createdNote->id, RequiredTicketStatus::yieldedAtApprovalSentence('Published.', $statusOnApproval, $ticket->status));
        }

        return new TechnicianApprovalResult($successStatus, $createdNote->id);
    }

    /**
     * @return array{0: Ticket, 1: Ticket}|null
     */
    private function validMergePair(TechnicianRun $run): ?array
    {
        $meta = $run->proposed_meta ?? [];
        $primaryId = (int) ($meta['primary_ticket_id'] ?? $run->ticket_id);
        $secondaryId = (int) ($meta['secondary_ticket_id'] ?? 0);

        if ($primaryId <= 0 || $secondaryId <= 0 || $primaryId !== (int) $run->ticket_id || $primaryId === $secondaryId) {
            return null;
        }

        $primary = Ticket::query()->find($primaryId);
        $secondary = Ticket::query()->find($secondaryId);

        if (! $primary || ! $secondary) {
            return null;
        }

        if ($primary->client_id !== $run->client_id || $secondary->client_id !== $run->client_id) {
            return null;
        }

        if ($primary->parent_ticket_id || $secondary->parent_ticket_id || $secondary->childTickets()->exists()) {
            return null;
        }

        return [$primary, $secondary];
    }

    /**
     * What is known about the send (card lA3Go3Sb, r2 diff:6): Sent only when Graph accepted
     * it and it is recorded on the note; NotSent only where nothing went (the null return or
     * the refusal before the Graph call); otherwise it may have gone. See ClientSendOutcome.
     */
    private function sendEmail(\App\Models\Ticket $ticket, TicketNote $note, ResolvedRecipients $resolved): ClientSendOutcome
    {
        // Recipients were resolved + validated at approval time (gate 3). resolve() throws
        // when there is no To and no contact, so $resolved->to is always a real address here.
        [$outcome] = ClientSendOutcome::attempt(
            fn () => $this->email->sendTicketReplyNote($ticket, $note, $resolved->to, $resolved->cc),
            fn (\App\Models\Email $email) => $note->update(['email_id' => $email->id]),
            fn (\Throwable $e, ClientSendOutcome $o) => Log::warning('[Technician] Approved reply email not confirmed', ['ticket_id' => $ticket->id, 'outcome' => $o->name, 'error' => $e->getMessage()]),
        );

        return $outcome;
    }

    /**
     * Card lA3Go3Sb: refuse an approval whose carried status is no longer an allowed move
     * from the ticket's CURRENT status. Nothing has been written yet; the claim is released.
     *
     * Round 4 (ruled 05:33Z 12/12):
     * - a carried status that is present but unreadable (wrong case, not a string): declined,
     *   "stage it again"; never read as "no status" (ruled 10:04Z 12/12);
     * - no carried status (staged before this shipped): no check, as before;
     * - a carried status with no stored stage-time status: declined, "stage it again";
     *   unknown is never treated as a move;
     * - a restatement (carried == the status seen at staging) is not checked: it never
     *   moves the ticket, so it yields to whatever status the ticket has now;
     * - a real move (carried != seen) keeps the check against the current status.
     */
    private function declineMovedTicket(TechnicianRun $run, Ticket $ticket, ?TicketStatus $statusOnApproval, ?TicketStatus $seenAtStaging, string $verb): ?TechnicianApprovalResult
    {
        if (RequiredTicketStatus::carriedStatusUnreadable($run->proposed_meta)) {
            $run->releaseClaim();

            return new TechnicianApprovalResult('gate_declined', message: RequiredTicketStatus::unreadableCarriedMessage());
        }
        if ($statusOnApproval === null) {
            return null;
        }
        if ($seenAtStaging === null) {
            $run->releaseClaim();

            return new TechnicianApprovalResult('gate_declined', message: RequiredTicketStatus::unknownSeenMessage($statusOnApproval));
        }
        if ($statusOnApproval === $seenAtStaging || RequiredTicketStatus::permits($ticket->status, $statusOnApproval)) {
            return null;
        }
        $run->releaseClaim();

        return new TechnicianApprovalResult('gate_declined', message: 'Not approved: the ticket moved since this was staged. '.RequiredTicketStatus::moveRefusalMessage($ticket->status, $statusOnApproval, $verb));
    }

    /**
     * Card lA3Go3Sb, client sends: the carried status is applied only after the send
     * returned success. A failed send keeps the note (as before) and leaves the status
     * unchanged; a status write that fails after a good send says the email went and the
     * status did not. Both go out on the error channel (executed_with_fault); nothing is
     * retried. A run with no carried status (staged before this shipped) is unchanged.
     * $resolved (the To and CC the email went to) decides the portal notice (portalNoticeFor()).
     */
    private function sentResult(Ticket $ticket, TicketNote $note, ?TicketStatus $statusOnApproval, ?TicketStatus $seenAtStaging, ClientSendOutcome $outcome, string $verb, string $successStatus, ResolvedRecipients $resolved): TechnicianApprovalResult
    {
        if ($statusOnApproval === null) {
            return new TechnicianApprovalResult($successStatus, $note->id);
        }

        // The status the ticket had when the run was staged (r4, bar 2): a restatement of it
        // yields to a move made at any point since, not only one made during this approval.
        // declineMovedTicket() has already declined a carried status with no stored one.
        $seen = $seenAtStaging ?? $ticket->status;

        if ($outcome !== ClientSendOutcome::Sent) {
            $current = $ticket->fresh()?->status?->value ?? $seen->value;
            $advice = match ($outcome) {
                ClientSendOutcome::NotSent => '',
                ClientSendOutcome::Unconfirmed => ' Do NOT re-approve or stage it again until the ticket\'s email thread shows whether it went.',
                default => ' Do NOT re-approve.',
            };

            return new TechnicianApprovalResult('executed_with_fault', $note->id, $outcome->faultSentence($current, $statusOnApproval->value).$advice);
        }

        try {
            $applied = \Illuminate\Support\Facades\DB::transaction(fn (): StatusApplyOutcome => app(TicketService::class)->applyStatusWithinTransaction(
                $ticket, $statusOnApproval, TechnicianConfig::aiActorUserId(), RequiredTicketStatus::portalNoticeFor($verb, $ticket, [$resolved->to, ...$resolved->cc]), $verb, $seen,
            ));
        } catch (\Throwable $e) {
            Log::warning('[Technician] Status write failed after a successful approved send', ['ticket_id' => $ticket->id, 'verb' => $verb, 'exception' => $e::class]);

            // r2 diff:7: the email and the reply note are written; only the status was refused.
            $reason = $e instanceof TicketStatusMoveRefused ? ' '.$e->getMessage() : '';

            return new TechnicianApprovalResult('executed_with_fault', $note->id, "The email was sent. The status was NOT changed to {$statusOnApproval->value}; set it on the ticket. Nothing was retried.".$reason);
        }

        return new TechnicianApprovalResult($successStatus, $note->id, match ($applied) {
            StatusApplyOutcome::Moved => "Sent. Status set to {$statusOnApproval->value}.",
            StatusApplyOutcome::Unchanged => "Sent. Status unchanged ({$statusOnApproval->value}).",
            StatusApplyOutcome::Yielded => RequiredTicketStatus::yieldedAtApprovalSentence('Sent.', $statusOnApproval, $ticket->status),
        });
    }
}
