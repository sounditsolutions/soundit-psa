<?php

namespace App\Services\Mcp;

use App\Enums\NoteType;
use App\Enums\TechnicianRunState;
use App\Enums\TechnicianTier;
use App\Enums\TicketStatus;
use App\Enums\WhoType;
use App\Helpers\MarkdownRenderer;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Email;
use App\Models\Person;
use App\Models\PhoneCall;
use App\Models\Setting;
use App\Models\TechnicianActionLog;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\TicketCategory;
use App\Models\TicketNote;
use App\Models\User;
use App\Services\Agent\CloseAutoEligibility;
use App\Services\AssetService;
use App\Services\Assistant\AssistantTicketCreator;
use App\Services\ClientService;
use App\Services\ContractResolver;
use App\Services\Email\EmailRecipientResolver;
use App\Services\Email\RecipientContext;
use App\Services\Email\RecipientValidationException;
use App\Services\Email\ResolvedRecipients;
use App\Services\EmailService;
use App\Services\PersonService;
use App\Services\PhoneCallActionService;
use App\Services\PhoneCallService;
use App\Services\Technician\TechnicianActionGate;
use App\Services\Technician\TechnicianDisclosure;
use App\Services\TicketService;
use App\Support\ClientSendOutcome;
use App\Support\EmailRedactor;
use App\Support\PersonAddressRules;
use App\Support\RequiredTicketStatus;
use App\Support\StatusApplyOutcome;
use App\Support\TechnicianConfig;
use App\Support\TicketStatusMoveRefused;
use App\Support\UnlinkedTicketScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StaffPsaActionToolExecutor
{
    private const DIRECT_DEDUP_HOURS = 24;

    /** PhoneCallActionService's reason limit for set_call_billable (its REASON_MAX is private). */
    private const CALL_LINK_REASON_MAX = 800;

    /**
     * Actionable recovery copy for a rejected category_id (so-0ftg, psa-bk13g UX
     * fix). An autonomous agent (Chet) cannot self-correct from the bare Laravel
     * "selected category id is invalid" line, so we name (1) the active-node
     * requirement, (2) how to enumerate valid ids — list_ticket_categories WITHOUT
     * include_inactive (see StaffPsaTaxonomyToolExecutor::definitions(), the tool
     * and param names verified there), and (3) that null clears the assignment.
     */
    private const CATEGORY_ID_RECOVERY_COPY = 'category_id must reference an ACTIVE ticket taxonomy node; retired or unknown ids are rejected. Call the list_ticket_categories tool without include_inactive to list the valid active node ids, then retry update_ticket with one of them. Pass null to clear the ticket category.';

    /**
     * The create_ticket counterpart of CATEGORY_ID_RECOVERY_COPY (so-0ftg,
     * psa-begf3.2). Same guidance, reworded for the create surface: retry
     * create_ticket, and the escape hatch is to omit the field / pass null
     * (there is nothing to "clear" on a brand-new ticket).
     */
    private const CREATE_CATEGORY_ID_RECOVERY_COPY = 'category_id must reference an ACTIVE ticket taxonomy node; retired or unknown ids are rejected. Call the list_ticket_categories tool without include_inactive to list the valid active node ids, then retry create_ticket with one of them. Omit category_id (or pass null) to create the ticket uncategorized.';

    public function __construct(
        private readonly TechnicianActionGate $gate,
        private readonly TechnicianDisclosure $disclosure,
        private readonly EmailService $email,
        private readonly AssistantTicketCreator $ticketCreator,
        private readonly TicketService $ticketService,
        private readonly ClientService $clientService,
        private readonly PersonService $personService,
        private readonly AssetService $assetService,
        private readonly PhoneCallService $phoneCallService,
        private readonly EmailRecipientResolver $recipients,
    ) {}

    /** @return array<string, mixed> */
    private function portalGetOrCreateInstallLink(array $arguments, int $clientId): array
    {
        if ($this->requiredString($arguments, 'reason') === null) {
            return ['error' => 'reason is required'];
        }
        $client = Client::find($clientId);
        if (! $client) {
            return ['error' => 'Client not found'];
        }

        try {
            return app(\App\Services\Portal\PortalInstallService::class)->getOrCreateInstallLink($client);
        } catch (\Illuminate\Database\QueryException) {
            // Query exceptions include bound token values. Do not let the transport log them.
            return ['error' => 'Install-link storage failed. Retry after the database problem is resolved.'];
        }
    }

    /**
     * $actorLabel is the prefixed audit label (McpStaffToken::actorLabel()); $tokenLabel
     * is the caller's BARE McpToken.label. They are NOT interchangeable: only the bare
     * one resolves a Teams persona for the client-facing tagline (psa-u51h). Handlers
     * that emit no client-facing text take $actorLabel alone, as before.
     *
     * @return array<string, mixed>
     */
    public function execute(string $name, array $arguments, int|UnlinkedTicketScope $clientId, string $actorLabel, ?string $tokenLabel = null): array
    {
        if ($clientId instanceof UnlinkedTicketScope && ! UnlinkedTicketScope::admits($name)) {
            return ['error' => 'Unlinked ticket: link with move_ticket_to_client (confirm_client_name required) before this action.'];
        }

        $result = match ($name) {
            'create_ticket' => $this->createTicket($arguments, $clientId, $actorLabel),
            'send_email' => $this->sendEmail($arguments, $clientId, $actorLabel, $tokenLabel),
            'write_public_note' => $this->writePublicNote($arguments, $clientId, $actorLabel, $tokenLabel),
            'stage_email' => $this->stageTicketAction('stage_email', $arguments, $clientId, $actorLabel, sendsEmail: true, tokenLabel: $tokenLabel),
            'stage_public_note' => $this->stageTicketAction('stage_public_note', $arguments, $clientId, $actorLabel, sendsEmail: false, tokenLabel: $tokenLabel),
            'merge_ticket' => $this->mergeTicketNow($arguments, $clientId, $actorLabel),
            'propose_merge' => $this->proposeMerge($arguments, $clientId, $actorLabel, $tokenLabel),
            'rebind_tactical_asset' => $this->rebindTacticalAsset($arguments, $clientId, $actorLabel),
            'unlink_tactical_asset' => $this->unlinkTacticalAsset($arguments, $clientId, $actorLabel),
            'merge_asset' => $this->mergeAssetNow($arguments, $clientId, $actorLabel),
            'propose_asset_merge' => $this->proposeAssetMerge($arguments, $clientId, $actorLabel, $tokenLabel),
            'update_ticket' => $this->updateTicket($arguments, $clientId, $actorLabel),
            'set_ticket_status' => $this->setTicketStatus($arguments, $clientId, $actorLabel),
            'close_ticket' => $this->closeTicket($arguments, $clientId, $actorLabel),
            'stage_close_ticket' => $this->stageClose($arguments, $clientId, $actorLabel, $tokenLabel),
            'assign_ticket' => $this->assignTicket($arguments, $clientId, $actorLabel),
            'assign_asset' => $this->assignAsset($arguments, $clientId, $actorLabel),
            'unassign_asset' => $this->unassignAsset($arguments, $clientId, $actorLabel),
            'set_ticket_contact' => $this->setTicketContact($arguments, $clientId, $actorLabel),
            'move_ticket_to_client' => $this->moveTicketToClient($arguments, $clientId, $actorLabel),
            'create_client' => $this->createClient($arguments, $actorLabel),
            'update_client' => $this->updateClient($arguments, $clientId, $actorLabel),
            'update_client_site_notes' => $this->updateClientSiteNotes($arguments, $clientId, $actorLabel),
            'portal_get_or_create_install_link' => $this->portalGetOrCreateInstallLink($arguments, $clientId),
            'delete_client' => $this->deleteClient($arguments, $clientId, $actorLabel),
            'create_contact' => $this->createContact($arguments, $clientId, $actorLabel),
            'update_contact' => $this->updateContact($arguments, $actorLabel),
            'set_primary_contact' => $this->setPrimaryContact($arguments, $actorLabel),
            'move_contact_to_client' => $this->moveContactToClient($arguments, $actorLabel),
            'delete_contact' => $this->deleteContact($arguments, $actorLabel),
            'create_asset' => $this->createAsset($arguments, $clientId, $actorLabel),
            'update_asset' => $this->updateAsset($arguments, $actorLabel),
            'retire_asset' => $this->retireAsset($arguments, $actorLabel),
            'restore_asset' => $this->restoreAsset($arguments, $actorLabel),
            'link_asset_user' => $this->linkAssetUser($arguments, $actorLabel),
            'unlink_asset_user' => $this->unlinkAssetUser($arguments, $actorLabel),
            'set_primary_asset_user' => $this->setPrimaryAssetUser($arguments, $actorLabel),
            'link_email_to_ticket' => $this->linkEmailToTicket($arguments, $actorLabel),
            'create_ticket_from_email' => $this->createTicketFromEmail($arguments, $actorLabel),
            'resolve_email_item' => ['error' => 'Email resolution is held-only; use staged=true.'],
            // The scope argument is int|UnlinkedTicketScope. Casting the scope object
            // to int yields 1, which would bind a whole sender backlog to client #1 —
            // resolve it like every sibling arm instead of hard-casting it.
            'stage_resolve_email_item' => $clientId instanceof UnlinkedTicketScope
                ? ['error' => 'Unlinked intake scope carries no client; call with an explicit positive integer client_id.']
                : app(\App\Services\Email\EmailResolutionService::class)->stage($arguments, $clientId, $actorLabel),
            'dismiss_email_item' => $this->dismissEmailItem($arguments, $actorLabel),
            'resolve_phone_call', 'stage_resolve_phone_call' => $clientId instanceof UnlinkedTicketScope
                ? ['error' => 'An explicit positive integer client_id is required.']
                : app(\App\Services\PhoneCallResolutionService::class)->execute($arguments, $clientId, $actorLabel, $name === 'stage_resolve_phone_call'),
            'link_call_to_ticket' => $this->linkCallToTicket($arguments, $actorLabel),
            'create_ticket_from_call' => $this->createTicketFromCall($arguments, $actorLabel),
            // Call-log writes (card 6aac3226dfebbc36fd7ff4f9). Thin reuse of the
            // same service methods the staff call page uses; the money-touching
            // and caller-silencing three ride the held-proposal lane, exactly as
            // resolve_phone_call does, so a bare grant cannot execute now.
            'set_billable_time', 'stage_set_billable_time' => $this->setBillableTime($arguments, $actorLabel, $name === 'stage_set_billable_time'),
            'set_call_billable', 'stage_set_call_billable' => app(PhoneCallActionService::class)
                ->execute(PhoneCallActionService::ACTION_BILLABLE, $arguments, $actorLabel, $name === 'stage_set_call_billable'),
            'move_time_entry_contract', 'stage_move_time_entry_contract' => app(\App\Services\TimeEntryContractMoveService::class)
                ->agentMove($arguments, $actorLabel, $name === 'stage_move_time_entry_contract'),
            'block_caller', 'stage_block_caller' => app(PhoneCallActionService::class)
                ->execute(PhoneCallActionService::ACTION_BLOCK, $arguments, $actorLabel, $name === 'stage_block_caller'),
            'allow_caller', 'stage_allow_caller' => app(PhoneCallActionService::class)
                ->execute(PhoneCallActionService::ACTION_ALLOW, $arguments, $actorLabel, $name === 'stage_allow_caller'),
            'mark_call_followed_up', 'retry_call_transcription' => app(PhoneCallActionService::class)
                ->execute($name, $arguments, $actorLabel, false),
            // Card XUiMXNEH: scope is the run's drafting token, never the client scope
            // argument, so $clientId is deliberately not passed.
            WithdrawStagedActionTool::NAME => app(WithdrawStagedActionTool::class)
                ->execute($arguments, $tokenLabel, $actorLabel),
            default => ['error' => "Unknown PSA action tool: {$name}"],
        };
        TicketToolActivityContext::current()?->finish($result);

        return $result;
    }

    /** @return array<string, mixed> */
    private function setBillableTime(array $arguments, string $actorLabel, bool $staged): array
    {
        // Agent billing writes stop with the technician kill-switch, as sibling agent actions do.
        if (TechnicianConfig::killSwitchEngaged()) {
            return ['error' => 'Technician kill-switch engaged.'];
        }
        if (! in_array($arguments['entry_type'] ?? null, ['note', 'call'], true)
            || ! is_int($arguments['entry_id'] ?? null) || $arguments['entry_id'] < 1
            || ! array_key_exists('billable_minutes', $arguments)
            || ($arguments['billable_minutes'] !== null && (! is_int($arguments['billable_minutes']) || $arguments['billable_minutes'] < 0))
            || ! is_string($arguments['reason'] ?? null) || trim($arguments['reason']) === '' || mb_strlen($arguments['reason']) > 800) {
            throw \Illuminate\Validation\ValidationException::withMessages(['billable_minutes' => 'Invalid billing parameters.']);
        }
        $entry = $arguments['entry_type'] === 'note'
            ? \App\Models\TicketNote::find($arguments['entry_id']) : \App\Models\PhoneCall::find($arguments['entry_id']);
        if (! $entry) {
            throw \Illuminate\Validation\ValidationException::withMessages(['entry_id' => 'Entry not found.']);
        }
        $service = app(\App\Services\BillableTimeService::class);
        if ($staged) {
            $proposal = $service->propose($entry, $arguments['billable_minutes'], $arguments['reason'], null, $actorLabel);

            return ['success' => true, 'staged' => true, 'proposal_id' => $proposal->id];
        }
        $entry instanceof \App\Models\TicketNote
            ? $service->setNote($entry, $arguments['billable_minutes'], $arguments['reason'], 'mcp', null, $actorLabel)
            : $service->setCall($entry, $arguments['billable_minutes'], $arguments['reason'], 'mcp', null, $actorLabel);

        return ['success' => true, 'staged' => false, 'entry_id' => $entry->id];
    }

    private function createTicket(array $arguments, int $clientId, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $reason = $this->requiredString($arguments, 'reason');
        if ($reason === null) {
            return ['error' => 'reason is required'];
        }

        // Card lA3Go3Sb: the ticket is born new; the required status is refused before any
        // write, and any other status is a new -> X move inside the creation transaction.
        $status = $this->requiredStatusForNewTicket($arguments, 'create_ticket');
        if (is_array($status)) {
            return $status;
        }

        // ITIL taxonomy node (so-0ftg, psa-begf3.2): validate before building the
        // payload so a bad node fails fast with actionable recovery copy.
        $categoryId = $this->validateCreateCategoryId($arguments);
        if (is_array($categoryId)) {
            return $categoryId;
        }

        try {
            $payload = $this->ticketCreator->payload($clientId, $arguments);
        } catch (\InvalidArgumentException $e) {
            return ['error' => $e->getMessage()];
        }

        // A chosen node rides into TicketService::createTicket (category_id is
        // fillable); TicketObserver stamps category_source=System + logs it. The
        // dedup content hash intentionally ignores category_id (it is not part of
        // ticket identity), so it stays computed on subject/description/client.
        if ($categoryId !== null) {
            $payload['category_id'] = $categoryId;
        }

        // Contract (card I3EvQKUV PR 3): refused BEFORE dedup, so a bad contract_id never
        // reads as an idempotent success. The content hash ignores it (not ticket identity).
        try {
            $this->ticketService->contractForNewTicket($clientId, $payload['contract_id'] ?? null);
        } catch (\App\Services\ContractNotAllowedException $e) {
            return $e->toolRefusal();
        }

        $contentHash = $this->ticketCreator->contentHashFromPayload($payload);
        $existing = $this->alreadyCreatedTicketLog($clientId, $contentHash);
        if ($existing !== null) {
            return $this->idempotentCreateTicketResult($existing, $clientId, $status);
        }

        try {
            $ticket = DB::transaction(function () use ($payload, $actorLabel, $contentHash, $reason, $status): Ticket {
                $actorId = TechnicianConfig::requiredAiActorUserId();
                $ticket = $this->ticketCreator->createFromPayload($payload, $actorId);
                $this->ticketService->applyStatusWithinTransaction($ticket, $status, $actorId, RequiredTicketStatus::portalNoticeFor('create_ticket'), 'create_ticket');
                $this->auditDirectExecution(
                    'create_ticket',
                    $ticket,
                    $actorLabel,
                    $contentHash,
                    'Direct MCP ticket created: '.$reason,
                    $actorId,
                );

                return $ticket;
            });
        } catch (\App\Services\ContractNotAllowedException $e) {
            return $e->toolRefusal();
        } catch (TicketStatusMoveRefused $e) {
            return $this->statusMoveRefusal($e);
        }

        return [
            'success' => true,
            'ticket_id' => $ticket->id,
            'ticket_display_id' => $ticket->display_id,
            'display_id' => $ticket->display_id,
            'status' => $ticket->status->value,
            'url' => route('tickets.show', $ticket),
            'message' => 'Ticket created.',
        ] + $this->createdContractBlock($ticket);
    }

    /**
     * The contract block a create response reports (card I3EvQKUV PR 3): the outcome
     * TicketService::createTicket recorded for this ticket.
     *
     * @return array<string, mixed>
     */
    private function createdContractBlock(Ticket $ticket): array
    {
        $outcome = \App\Services\TicketService::contractOutcomeOf($ticket);
        if ($outcome !== null) {
            return $outcome->toArray();
        }

        // A ticket this call did not create (an email already ticketed, a vendor
        // burst linked to an open ticket): report the ticket's own contract.
        return $this->existingTicketContractBlock($ticket);
    }

    /**
     * For a deleted ticket, report the stored contract and ticket_deleted.
     * For a live existing ticket, report ContractResolver::forEntry($ticket),
     * in the same shape as a fresh create (r2, review r1 diff:8). The stored
     * tickets.contract_id (null included) is added as ticket_contract_id only when it
     * differs from the resolved contract's id.
     *
     * @return array<string, mixed>
     */
    private function existingTicketContractBlock(?Ticket $ticket): array
    {
        if ($ticket === null) {
            return \App\Services\TicketContractOutcome::fromResolution(\App\Services\ContractResolution::none())->toArray();
        }

        if ($ticket->trashed()) {
            $stored = $ticket->contract_id === null ? null : (int) $ticket->contract_id;

            return [
                'contract' => $stored === null ? null : [
                    'id' => $stored,
                    'name' => \App\Models\Contract::withTrashed()->whereKey($stored)->value('name'),
                    'rule' => 'ticket',
                ],
                'contract_rule' => $stored === null ? 'none' : 'ticket',
                'ticket_contract_id' => $stored,
                'ticket_deleted' => true,
            ];
        }

        $resolution = app(\App\Services\ContractResolver::class)->forEntry($ticket);
        $block = \App\Services\TicketContractOutcome::fromResolution($resolution)->toArray();

        $stored = $ticket->contract_id === null ? null : (int) $ticket->contract_id;
        if ($stored !== $resolution->contract?->id) {
            $block['ticket_contract_id'] = $stored;
        }

        return $block;
    }

    /** @return array<string, mixed> */
    private function updateTicket(array $arguments, int $clientId, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $ticket = $this->ticketForClient($arguments['ticket_id'] ?? null, $clientId);
        if (is_array($ticket)) {
            return $ticket;
        }

        // Card lA3Go3Sb: required, and refused before any write; never defaulted.
        $status = RequiredTicketStatus::resolveFor($ticket, $arguments[RequiredTicketStatus::PARAMETER] ?? null, 'update_ticket');
        if (is_array($status)) {
            return $status;
        }
        unset($arguments[RequiredTicketStatus::PARAMETER]);

        $reason = $this->optionalString($arguments, 'reason');
        $validated = $this->validateTicketUpdatePayload($arguments);
        if (is_array($validated) && isset($validated['error'])) {
            return $validated;
        }
        // contract_id changes the ticket only (card I3EvQKUV PR 2): an ACTIVE contract of
        // this ticket's client, or null. Earlier time stays where it was logged.
        if (array_key_exists('contract_id', $validated ?? []) && $validated['contract_id'] !== null) {
            $contractOk = app(ContractResolver::class)->activeForClient($ticket->client_id)->whereKey((int) $validated['contract_id'])->exists();
            if (! $contractOk) {
                return [
                    'error' => "contract_id must be an ACTIVE contract of this ticket's client; contract {$validated['contract_id']} is not. Call list_client_contracts for valid ids.",
                    'error_code' => 'contract_not_allowed',
                ];
            }
        }
        if ($validated === []) {
            return ['error' => 'update_ticket requires at least one editable field'];
        }

        $before = [
            'subject' => $ticket->subject,
            'description' => $ticket->description,
            'priority' => $ticket->priority?->value,
            'type' => $ticket->type?->value,
            'contract_id' => $ticket->contract_id,
        ];

        // The status the caller's ticket had when its status was checked (updateTicket() below
        // returns a fresh model, which may already show someone else's move).
        $seen = $ticket->status;
        $applied = null;
        try {
            $updated = DB::transaction(function () use ($ticket, $validated, $actorLabel, $reason, $before, $status, $seen, &$applied): Ticket {
                // "No time moved" (below) holds for held entries too.
                $updated = \App\Observers\TicketObserver::withoutHeldRelease(fn () => $this->ticketService->updateTicket($ticket, $validated));
                $applied = $this->ticketService->applyStatusWithinTransaction($updated, $status, TechnicianConfig::requiredAiActorUserId(), RequiredTicketStatus::portalNoticeFor('update_ticket'), 'update_ticket', $seen);
                $after = [
                    'subject' => $updated->subject,
                    'description' => $updated->description,
                    'priority' => $updated->priority?->value,
                    'type' => $updated->type?->value,
                    'contract_id' => $updated->contract_id,
                ];
                $diff = $this->fieldDiff($before, $after);
                $summary = 'Ticket updated'.($reason ? ': '.$reason : '.');
                if ($diff !== []) {
                    $summary .= ' Changes: '.$this->stringifyDiff($diff).'.';
                }
                $summary .= match ($applied) {
                    StatusApplyOutcome::Moved => " Status set to {$status->value}.",
                    StatusApplyOutcome::Unchanged => " Status unchanged ({$status->value}).",
                    StatusApplyOutcome::Yielded => " Status left at {$updated->status->value}: moved by someone else while this call ran; {$status->value} only restated the status seen.",
                };

                $this->auditDirectExecution(
                    'update_ticket',
                    $updated,
                    $actorLabel,
                    $this->mutationContentHash('update_ticket', $updated->id, $validated + ['status' => $status->value], $reason),
                    $summary,
                    TechnicianConfig::requiredAiActorUserId(),
                );

                return $updated;
            });
        } catch (TicketStatusMoveRefused $e) {
            return $this->statusMoveRefusal($e);
        }

        $response = [
            'success' => true,
            'ticket_id' => $updated->id,
            'ticket_display_id' => $updated->display_id,
            'status' => $updated->status->value,
            'message' => $applied === StatusApplyOutcome::Yielded
                ? RequiredTicketStatus::yieldedSentence('Ticket updated.', $status, $updated->status)
                : 'Ticket updated.',
        ];
        if (array_key_exists('contract_id', $validated)) {
            $response['contract_id'] = $updated->contract_id;
            $response += $this->existingTicketContractBlock($updated);
            $response['entries_on_other_contracts'] = app(\App\Services\TimeEntryContractMoveService::class)->entriesOnOtherContracts($updated);
            $response['message'] = 'Ticket updated. No time moved: entries_on_other_contracts stay where they were logged; move one with move_time_entry_contract.';
        }

        return $response;
    }

    /** @return array<string, mixed> */
    private function setTicketStatus(array $arguments, int $clientId, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $ticket = $this->ticketForClient($arguments['ticket_id'] ?? null, $clientId);
        if (is_array($ticket)) {
            return $ticket;
        }

        $status = $this->ticketStatusFrom($arguments['status'] ?? null);
        if ($status === null) {
            return ['error' => 'status is required'];
        }

        // psa-d9ayt: set_ticket_status handles NON-terminal transitions only. Resolving or
        // closing routes through close_ticket, which carries the resolution summary and the
        // full auto-close safety envelope — a terminal transition must never slip through the
        // general status changer. Use the isTerminal() predicate, never a hardcoded list.
        if ($status->isTerminal()) {
            return ['error' => 'Resolving or closing a ticket must go through close_ticket.'];
        }

        $reason = $this->optionalString($arguments, 'reason');
        $note = $this->optionalString($arguments, 'note');

        try {
            $updated = $this->ticketService->changeStatus(
                $ticket,
                $status,
                TechnicianConfig::requiredAiActorUserId(),
                $note,
                null,
            );
        } catch (\InvalidArgumentException $e) {
            return ['error' => $e->getMessage()];
        }

        $summary = "Status changed to {$status->label()}".($reason ? ': '.$reason : '.');
        $this->auditDirectExecution(
            'set_ticket_status',
            $updated,
            $actorLabel,
            $this->mutationContentHash('set_ticket_status', $updated->id, [
                'status' => $status->value,
                'note' => $note,
                'reason' => $reason,
            ]),
            $summary,
            TechnicianConfig::requiredAiActorUserId(),
        );

        return [
            'success' => true,
            'ticket_id' => $updated->id,
            'ticket_display_id' => $updated->display_id,
            'status' => $updated->status->value,
            'message' => "Status changed to {$status->label()}.",
        ];
    }

    /**
     * close_ticket (psa-d9ayt) — the ONLY sanctioned terminal transition. The psa-y4ft
     * auto-close safety envelope moved here wholesale from set_ticket_status: ->Closed is
     * eligibility-gated (a ticket still awaiting us, with recent client activity, or already
     * closed is refused); the already-in-state + pending-held-close dedup covers BOTH terminal
     * transitions; ->Resolved is a legitimate everyday action and is not eligibility-gated.
     * resolution_summary is written as BOTH the closing note and the ticket resolution — no
     * silent closes. An executed ->Closed records a Done direct_close run so the cockpit reopen
     * lane can offer one-click Reopen.
     *
     * @return array<string, mixed>
     */
    private function closeTicket(array $arguments, int|UnlinkedTicketScope $clientId, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        // Before ticketForClient() and before every write (Jeeves, crRnwaQJ 9/26 18:07 PT).
        if ($error = $this->refuseUndeclaredCloseArguments('close_ticket', $arguments)) {
            return $error;
        }

        $ticket = $this->ticketForClient($arguments['ticket_id'] ?? null, $clientId);
        if (is_array($ticket)) {
            return $ticket;
        }

        // status defaults to closed; only a terminal status may pass. Validate with the
        // enum predicate, never a hardcoded ['resolved','closed'] list (a second definition
        // would drift from TicketStatus).
        $status = $this->closeTargetStatus($arguments['status'] ?? null);
        if ($status === null) {
            return ['error' => 'status must be resolved or closed.'];
        }

        $resolutionSummary = $this->requiredString($arguments, 'resolution_summary');
        if ($resolutionSummary === null) {
            return ['error' => 'resolution_summary is required — a ticket is never closed silently.'];
        }

        $reason = $this->requiredString($arguments, 'reason');
        if ($reason === null) {
            return ['error' => 'reason is required'];
        }

        // Reject a supplied-but-invalid confidence BEFORE the ticket is touched (a bad value
        // must not silently become a band bypass — nor close the ticket off it).
        $confidence = $this->resolveCloseConfidence($arguments);
        if (is_array($confidence)) {
            return $confidence;
        }

        // Eligibility gates ->Closed ONLY (resolving an active ticket is legitimate).
        if ($status === TicketStatus::Closed && ! CloseAutoEligibility::eligible($ticket)) {
            return ['error' => $this->directCloseIneligibleReason($ticket)];
        }

        // Already-in-state + pending-held-close dedup: both terminal transitions.
        if ($ticket->status === $status) {
            return ['error' => "Ticket #{$ticket->id} is already {$status->label()} — leaving it as-is."];
        }

        if ($this->hasPendingProposedClose($ticket)) {
            return ['error' => "A close is already proposed for ticket #{$ticket->id} and awaiting approval — not re-actioning it via close_ticket."];
        }

        try {
            $updated = $this->ticketService->changeStatus(
                $ticket,
                $status,
                TechnicianConfig::requiredAiActorUserId(),
                $resolutionSummary,
                $resolutionSummary,
            );
        } catch (\InvalidArgumentException $e) {
            return ['error' => $e->getMessage()];
        }

        $summary = "Ticket {$status->label()} via close_ticket: {$reason}";
        $this->auditDirectExecution(
            'close_ticket',
            $updated,
            $actorLabel,
            $this->mutationContentHash('close_ticket', $updated->id, [
                'status' => $status->value,
                'resolution_summary' => $resolutionSummary,
                'reason' => $reason,
                'confidence' => $confidence,
            ]),
            $summary,
            TechnicianConfig::requiredAiActorUserId(),
        );

        if ($status === TicketStatus::Closed) {
            $this->recordDirectCloseUndoCard($updated, $reason, $actorLabel);
        }

        return [
            'success' => true,
            'ticket_id' => $updated->id,
            'ticket_display_id' => $updated->display_id,
            'status' => $updated->status->value,
            'message' => "Ticket {$status->label()}.",
        ];
    }

    /**
     * Staged twin of close_ticket. Records a HELD propose_close proposal routed through the
     * existing cockpit approval machinery (TechnicianApprovalService::approveClose), so the
     * approval UI, the close dedup, and the CloseBandEvaluator calibration all work unchanged.
     * Held-only: the gate is dispatched with a null confidence so it never auto-fires, while the
     * confidence enum is mapped to a representative float and recorded on the run (where the
     * band reads it). Omitted confidence records null — the band bypasses it.
     *
     * @return array<string, mixed>
     */
    private function stageClose(array $arguments, int|UnlinkedTicketScope $clientId, string $actorLabel, ?string $tokenLabel = null): array
    {
        // Before ticketForClient() and before every write (Jeeves, crRnwaQJ 9/26 18:07 PT).
        if ($error = $this->refuseUndeclaredCloseArguments('stage_close_ticket', $arguments)) {
            return $error;
        }

        $ticket = $this->ticketForClient($arguments['ticket_id'] ?? null, $clientId);
        if (is_array($ticket)) {
            return $ticket;
        }

        $status = $this->closeTargetStatus($arguments['status'] ?? null);
        if ($status === null) {
            return ['error' => 'status must be resolved or closed.'];
        }

        $resolutionSummary = $this->requiredString($arguments, 'resolution_summary');
        if ($resolutionSummary === null) {
            return ['error' => 'resolution_summary is required — a ticket is never closed silently.'];
        }

        $reason = $this->requiredString($arguments, 'reason');
        if ($reason === null) {
            return ['error' => 'reason is required'];
        }

        // Reject a supplied-but-invalid confidence before any run is created (a bad value must
        // not silently become a band bypass on the held run the operator later approves).
        $confidence = $this->resolveCloseConfidence($arguments);
        if (is_array($confidence)) {
            return $confidence;
        }

        if ($ticket->status === TicketStatus::Closed) {
            return ['error' => "Ticket #{$ticket->id} is already closed — nothing to propose."];
        }

        // Ticket-level dedup: never stack a second held close on top of a pending one.
        if ($this->hasPendingProposedClose($ticket)) {
            return [
                'success' => true,
                'ticket_id' => $ticket->id,
                'ticket_display_id' => $ticket->display_id,
                'message' => "A close is already proposed for ticket #{$ticket->id}; awaiting approval.",
            ];
        }

        // action_type is propose_close (NOT stage_close_ticket) so approval flows through the
        // existing approveClose lane. The stored content_hash is the firstOrCreate DEDUP key and
        // binds the TARGET too: propose-resolved and propose-closed on the same summary are
        // genuinely different proposals and must not collide on one run. (This is the dedup key
        // ONLY — approveClose recomputes its own target-bound grant hash at approval time; the
        // two are never compared, so the formulas need not agree.) Held-only: run.confidence
        // carries the mapped float for calibration while the gate is dispatched with null so the
        // auto band never fires.
        $hash = hash('sha256', 'propose_close:'.$ticket->id.':'.$status->value.':'.$resolutionSummary);
        $meta = [
            'confidence' => $confidence,
            'close_status' => $status->value,
            ...DraftedByToken::meta($actorLabel, $tokenLabel),
        ];

        $run = TechnicianRun::firstOrCreate(
            [
                'ticket_id' => $ticket->id,
                'action_type' => 'propose_close',
                'content_hash' => $hash,
            ],
            [
                'client_id' => $ticket->client_id,
                'state' => TechnicianRunState::AwaitingApproval,
                'proposed_content' => $resolutionSummary,
                'proposed_meta' => $meta,
                'confidence' => $confidence,
                'tokens_used' => 0,
            ],
        );

        if (! $run->wasRecentlyCreated) {
            if ($run->state === TechnicianRunState::AwaitingApproval) {
                return [
                    'success' => true,
                    'ticket_id' => $ticket->id,
                    'ticket_display_id' => $ticket->display_id,
                    'run_id' => $run->id,
                    'message' => 'Already proposed closing this ticket; awaiting approval.',
                ];
            }

            $run->update([
                'state' => TechnicianRunState::AwaitingApproval->value,
                'proposed_content' => $resolutionSummary,
                'proposed_meta' => $meta,
                'confidence' => $confidence,
                'tokens_used' => 0,
            ]);
        }

        $this->gate->dispatch(
            actionType: 'propose_close',
            ticketId: $ticket->id,
            clientId: $ticket->client_id,
            contentHash: $hash,
            summary: "MCP proposed closing ticket #{$ticket->id}: {$reason}",
            runId: $run->id,
            executor: static function (): void {
                throw new \LogicException('Held-only staged close path must not execute directly.');
            },
            confidence: null,
        );

        return [
            'success' => true,
            'ticket_id' => $ticket->id,
            'ticket_display_id' => $ticket->display_id,
            'run_id' => $run->id,
            'message' => 'Close proposed for cockpit approval.',
        ];
    }

    /**
     * Resolve the close_ticket target status: defaults to Closed when omitted, and only a
     * TERMINAL status may pass (validated with TicketStatus::isTerminal(), never a hardcoded
     * list). Returns null for any non-terminal or unrecognized value.
     */
    private function closeTargetStatus(mixed $value): ?TicketStatus
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return TicketStatus::Closed;
        }

        $status = $this->ticketStatusFrom($value);
        if ($status === null || ! $status->isTerminal()) {
            return null;
        }

        return $status;
    }

    /**
     * Map a close_ticket confidence value to a representative float in the band the
     * CloseBandEvaluator reads. DORMANT — this only records the value; it never enables an
     * automatic close. STRICT exact membership of the published schema enum [high, medium, low]
     * (McpToolRegistry) — no lowercasing or trimming: a published schema is an execution
     * boundary, so "HIGH", " high ", a non-string, or null are OUT of the enum and return the
     * null sentinel. That sentinel means "not a valid enum member", NOT "bypass":
     * resolveCloseConfidence() turns it into a REJECTED call for a SUPPLIED value; only an
     * OMITTED key bypasses the band (architecture psa-d9ayt R3).
     */
    private function closeConfidenceFloat(mixed $value): ?float
    {
        // match() compares with === , so only the exact enum strings map to a band; every other
        // value (wrong case, padded, non-string, null) falls through to the null sentinel.
        return match ($value) {
            'high' => 0.95,
            'medium' => 0.75,
            'low' => 0.55,
            default => null,
        };
    }

    /**
     * Resolve the close_ticket confidence argument, distinguishing OMITTED (a legitimate band
     * bypass → null) from SUPPLIED-BUT-INVALID (a caller bug → error). A malformed confidence
     * must never silently collapse to null: that would turn bad input into the exact value that
     * bypasses the auto-close calibration band (architecture REVISE, psa-d9ayt). Returns a
     * float|null on success, or an ['error' => string] array to reject before any mutation.
     *
     * @param  array<string, mixed>  $arguments
     * @return float|null|array<string, string>
     */
    private function resolveCloseConfidence(array $arguments): float|null|array
    {
        // OMITTING confidence (key absent) is the sanctioned band bypass (owner policy).
        // A SUPPLIED value — INCLUDING an explicit null — is an input that must match the
        // published enum [high, medium, low]; anything else (null, a float string, garbage)
        // is REJECTED outright, never silently coerced to the bypass. A supplied confidence:null
        // is NOT in the non-null enum, so it must not fail open past the enum/calibration band
        // (security + architecture psa-d9ayt R2). Reject the call over guessing a band.
        if (! array_key_exists('confidence', $arguments)) {
            return null; // omitted → band bypass
        }

        $float = $this->closeConfidenceFloat($arguments['confidence']);
        if ($float === null) {
            return ['error' => 'confidence must be one of: high, medium, low — or omit it entirely to bypass the calibration band. A supplied null is not valid.'];
        }

        return $float;
    }

    /**
     * psa-y4ft.1: an autonomous DIRECT close must be as trivially reversible as an
     * operator-approved held close. Record the executed close as a Done direct_close
     * run — the cockpit's "Closed directly by the agent" lane reads these and offers
     * one-click Reopen (TechnicianCockpitController::reopenDirectClose). Anchored on
     * the close's status-change note id: one run per physical close event, so a
     * re-close after a human reopen gets a fresh card instead of colliding with the
     * reversed (Denied) run, which keeps its veto signal for calibration.
     */
    private function recordDirectCloseUndoCard(Ticket $ticket, string $reason, string $actorLabel): void
    {
        $statusNoteId = TicketNote::query()
            ->where('ticket_id', $ticket->id)
            ->where('note_type', NoteType::StatusChange->value)
            ->where('status_to', TicketStatus::Closed->value)
            ->where('author_id', TechnicianConfig::requiredAiActorUserId())
            ->latest('id')
            ->value('id');

        // changeStatus always writes the close note; without it there is nothing
        // safe to anchor a reopen on — skip the card rather than fail a close that
        // already executed.
        if ($statusNoteId === null) {
            return;
        }

        TechnicianRun::firstOrCreate(
            [
                'ticket_id' => $ticket->id,
                'action_type' => 'direct_close',
                'content_hash' => hash('sha256', 'direct_close:'.$ticket->id.':'.$statusNoteId),
            ],
            [
                'client_id' => $ticket->client_id,
                'state' => TechnicianRunState::Done,
                'proposed_content' => $reason,
                'proposed_meta' => [
                    'status_note_id' => (int) $statusNoteId,
                    'drafted_by' => $actorLabel,
                ],
                'confidence' => null,
                'tokens_used' => 0,
            ],
        );
    }

    /**
     * A specific, learnable reason a DIRECT ->Closed was refused, mirroring the
     * facts CloseAutoEligibility fails closed on so Chet reads it and moves on
     * (Charlie: "return a failure so the agent knows") instead of retrying blind.
     */
    private function directCloseIneligibleReason(Ticket $ticket): string
    {
        return match (true) {
            $ticket->status === TicketStatus::Closed => "Ticket #{$ticket->id} is already closed — nothing to do.",
            in_array($ticket->status, [TicketStatus::New, TicketStatus::InProgress], true) => "Cannot close ticket #{$ticket->id}: it is still awaiting us ({$ticket->status->label()}). Resolve it first, or leave it open.",
            $ticket->status === TicketStatus::PendingThirdParty => "Cannot close ticket #{$ticket->id}: it is pending a third party (vendor-blocked, not abandoned). Leave it open.",
            default => "Cannot close ticket #{$ticket->id}: there is recent client activity — leaving it open so we don't close over a live reply.",
        };
    }

    /**
     * True iff a close is already PENDING (awaiting_approval) for this ticket via the
     * held propose_close path. The direct set_ticket_status close/resolve must defer
     * to it rather than route around the review — the TICKET-level dedup mirror of the
     * propose_close guard (psa-y4ft #177), keyed on the ticket, not the reason text.
     * A terminal prior proposal (denied/superseded/done) does not block.
     */
    private function hasPendingProposedClose(Ticket $ticket): bool
    {
        return TechnicianRun::query()
            ->where('ticket_id', $ticket->id)
            ->where('action_type', 'propose_close')
            ->where('state', TechnicianRunState::AwaitingApproval->value)
            ->exists();
    }

    /** @return array<string, mixed> */
    private function assignTicket(array $arguments, int $clientId, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $ticket = $this->ticketForClient($arguments['ticket_id'] ?? null, $clientId);
        if (is_array($ticket)) {
            return $ticket;
        }

        $reason = $this->optionalString($arguments, 'reason');
        $userId = $this->nullableUserId($arguments['user_id'] ?? null);
        if (($arguments['user_id'] ?? null) !== null && $userId === null) {
            return ['error' => 'user_id must be a positive integer or null'];
        }

        if ($userId !== null && ! User::whereKey($userId)->exists()) {
            return ['error' => 'User not found'];
        }

        $updated = $this->ticketService->assignTicket($ticket, $userId, TechnicianConfig::requiredAiActorUserId());

        $summary = $userId === null
            ? 'Ticket unassigned'.($reason ? ': '.$reason : '.')
            : 'Ticket assigned to user #'.$userId.($reason ? ': '.$reason : '.');

        $this->auditDirectExecution(
            'assign_ticket',
            $updated,
            $actorLabel,
            $this->mutationContentHash('assign_ticket', $updated->id, ['user_id' => $userId, 'reason' => $reason]),
            $summary,
            TechnicianConfig::requiredAiActorUserId(),
        );

        return [
            'success' => true,
            'ticket_id' => $updated->id,
            'ticket_display_id' => $updated->display_id,
            'assignee_id' => $updated->assignee_id,
            'message' => $userId === null ? 'Ticket unassigned.' : 'Ticket assigned.',
        ];
    }

    /** @return array<string, mixed> */
    private function assignAsset(array $arguments, int $clientId, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $ticket = $this->ticketForClient($arguments['ticket_id'] ?? null, $clientId);
        if (is_array($ticket)) {
            return $ticket;
        }

        $assetId = $this->positiveInteger($arguments['asset_id'] ?? null);
        if ($assetId === null) {
            return ['error' => 'asset_id is required'];
        }

        $asset = Asset::find($assetId);
        if (! $asset) {
            return ['error' => 'Asset not found'];
        }

        if ((int) $asset->client_id !== (int) $ticket->client_id) {
            return ['error' => 'Asset does not belong to this client; different client boundary enforced.'];
        }

        $isPrimary = (bool) ($arguments['is_primary'] ?? false);
        $reason = $this->optionalString($arguments, 'reason');

        $ticket->assets()->syncWithoutDetaching([
            $asset->id => ['is_primary' => $isPrimary],
        ]);

        $this->auditDirectExecution(
            'assign_asset',
            $ticket,
            $actorLabel,
            $this->mutationContentHash('assign_asset', $ticket->id, ['asset_id' => $asset->id, 'is_primary' => $isPrimary, 'reason' => $reason]),
            'Asset '.$asset->id.' linked to ticket'.($reason ? ': '.$reason : '.'),
            TechnicianConfig::requiredAiActorUserId(),
        );

        return [
            'success' => true,
            'ticket_id' => $ticket->id,
            'ticket_display_id' => $ticket->display_id,
            'asset_id' => $asset->id,
            'is_primary' => $isPrimary,
            'message' => 'Asset linked.',
        ];
    }

    /** @return array<string, mixed> */
    private function unassignAsset(array $arguments, int $clientId, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $ticket = $this->ticketForClient($arguments['ticket_id'] ?? null, $clientId);
        if (is_array($ticket)) {
            return $ticket;
        }

        $assetId = $this->positiveInteger($arguments['asset_id'] ?? null);
        if ($assetId === null) {
            return ['error' => 'asset_id is required'];
        }

        $asset = Asset::find($assetId);
        if (! $asset) {
            return ['error' => 'Asset not found'];
        }

        if ((int) $asset->client_id !== (int) $ticket->client_id) {
            return ['error' => 'Asset does not belong to this client; different client boundary enforced.'];
        }

        $reason = $this->optionalString($arguments, 'reason');
        $ticket->assets()->detach($asset->id);

        $this->auditDirectExecution(
            'unassign_asset',
            $ticket,
            $actorLabel,
            $this->mutationContentHash('unassign_asset', $ticket->id, ['asset_id' => $asset->id, 'reason' => $reason]),
            'Asset '.$asset->id.' unlinked from ticket'.($reason ? ': '.$reason : '.'),
            TechnicianConfig::requiredAiActorUserId(),
        );

        return [
            'success' => true,
            'ticket_id' => $ticket->id,
            'ticket_display_id' => $ticket->display_id,
            'asset_id' => $asset->id,
            'message' => 'Asset unlinked.',
        ];
    }

    /** @return array<string, mixed> */
    private function setTicketContact(array $arguments, int $clientId, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $ticket = $this->ticketForClient($arguments['ticket_id'] ?? null, $clientId);
        if (is_array($ticket)) {
            return $ticket;
        }

        $contactId = $this->positiveInteger($arguments['contact_id'] ?? null);
        if ($contactId === null) {
            return ['error' => 'contact_id is required'];
        }

        $contact = Person::find($contactId);
        if (! $contact) {
            return ['error' => 'Contact not found'];
        }

        if ((int) $contact->client_id !== (int) $ticket->client_id) {
            return ['error' => 'Contact does not belong to this client; different client boundary enforced.'];
        }

        // psa-eu5la R2: the write choke point where routing harm actually lands. Refuse a
        // DEACTIVATED contact by default; allow_inactive_contact=true is the audited
        // opt-in for legitimate historical (offboarding/billing/audit) references.
        if ($guard = $this->guardInactiveContact($contact, $arguments)) {
            return $guard;
        }

        $reason = $this->optionalString($arguments, 'reason');
        $before = $ticket->contact_id;
        $ticket->update(['contact_id' => $contact->id]);

        $this->auditDirectExecution(
            'set_ticket_contact',
            $ticket,
            $actorLabel,
            $this->mutationContentHash('set_ticket_contact', $ticket->id, ['contact_id' => $contact->id, 'reason' => $reason]),
            'Contact changed from '.($before ?? 'none').' to '.$contact->id.($contact->is_active ? '' : ' [inactive contact — allow_inactive_contact opt-in]').($reason ? ': '.$reason : '.'),
            TechnicianConfig::requiredAiActorUserId(),
        );

        return [
            'success' => true,
            'ticket_id' => $ticket->id,
            'ticket_display_id' => $ticket->display_id,
            'contact_id' => $contact->id,
            'message' => 'Contact updated.',
        ];
    }

    /** @return array<string, mixed> */
    private function moveTicketToClient(array $arguments, int|UnlinkedTicketScope $clientId, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $ticket = $this->ticketForClient($arguments['ticket_id'] ?? null, $clientId);
        if (is_array($ticket)) {
            return $ticket;
        }

        $newClientId = $this->positiveInteger($arguments['new_client_id'] ?? null);
        if ($newClientId === null) {
            return ['error' => 'new_client_id is required'];
        }

        $confirm = $this->optionalString($arguments, 'confirm_client_name');
        $newClient = Client::find($newClientId);
        if (! $newClient) {
            return ['error' => 'Client not found'];
        }

        if (! $this->confirmClientMatches($newClient, $confirm)) {
            return ['error' => 'The typed confirm_client_name does not match the target client. Ticket move cancelled.'];
        }

        $newContactId = $this->positiveInteger($arguments['new_contact_id'] ?? null);
        if (($arguments['new_contact_id'] ?? null) !== null && $newContactId === null) {
            return ['error' => 'new_contact_id must be a positive integer or null'];
        }

        // psa-eu5la R2 / psa-iahn6: don't move a ticket onto a DEACTIVATED new contact by
        // default (moveToClient revalidates client ownership; this adds the active guard).
        // allow_inactive_contact=true is the audited opt-in for a deliberate historical move.
        $newContact = $newContactId !== null ? Person::find($newContactId) : null;
        if ($newContact !== null && ($guard = $this->guardInactiveContact($newContact, $arguments))) {
            return $guard;
        }

        $reason = $this->optionalString($arguments, 'reason');
        $detachedAssets = $ticket->assets()->where('assets.client_id', $ticket->client_id)->pluck('assets.id')->all();

        try {
            $this->ticketService->moveToClient(
                $ticket,
                $newClient->id,
                $newContactId,
                TechnicianConfig::requiredAiActorUserId(),
            );
        } catch (\InvalidArgumentException $e) {
            return ['error' => $e->getMessage()];
        }

        $moved = $ticket->fresh(['assets', 'contact']);
        $this->auditDirectExecution(
            'move_ticket_to_client',
            $moved,
            $actorLabel,
            $this->mutationContentHash('move_ticket_to_client', $moved->id, [
                'new_client_id' => $newClient->id,
                'new_contact_id' => $newContactId,
                'reason' => $reason,
            ]),
            'Ticket moved to client #'.$newClient->id.'. Detached assets: '.count($detachedAssets).($newContact && ! $newContact->is_active ? ' [inactive contact — allow_inactive_contact opt-in]' : '').($reason ? ': '.$reason : '.'),
            TechnicianConfig::requiredAiActorUserId(),
        );

        return [
            'success' => true,
            'ticket_id' => $moved->id,
            'ticket_display_id' => $moved->display_id,
            'client_id' => $moved->client_id,
            'contact_id' => $moved->contact_id,
            'detached_asset_ids' => array_values($detachedAssets),
            'message' => 'Ticket moved.',
        ];
    }

    /**
     * create_client — global write. Creates a new PSA client from the same
     * fields the web create form accepts (minus site_notes/credentials/stage
     * and integration IDs). No client scope: a new client has no parent.
     *
     * @return array<string, mixed>
     */
    private function createClient(array $arguments, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $validated = $this->validateClientPayload($arguments, isCreate: true);
        if (isset($validated['error'])) {
            return $validated;
        }

        // Pre-creation payload hash (NOT the old post-creation hash that baked in
        // the new client id and could never match a prior row). Honest refusal on
        // a recent identical create — a client create is not a replayable idempotent op.
        $contentHash = $this->createClientContentHash($validated);
        if ($this->duplicateCreateClientRecently($contentHash)) {
            return ['error' => 'A client with identical details was already created recently. Change at least one field, or use find_clients to check for an existing match, before retrying.'];
        }

        // Create + audit atomically: the audit row is now the dedup guard's only
        // memory, so a create that isn't recorded would let an identical retry slip
        // through. Mirrors create_ticket's transactional create+audit.
        $client = DB::transaction(function () use ($validated, $actorLabel, $contentHash): Client {
            $client = $this->clientService->createClient($validated);

            $this->auditEntityExecution(
                'create_client',
                'client',
                (int) $client->id,
                (int) $client->id,
                $actorLabel,
                $contentHash,
                'Client created: '.$client->name.'.',
                TechnicianConfig::requiredAiActorUserId(),
            );

            return $client;
        });

        return [
            'success' => true,
            'client_id' => $client->id,
            'name' => $client->name,
            'message' => 'Client created.',
        ];
    }

    /**
     * update_client — entity-scoped. client_id is the target (derived server-side
     * by the controller). Site notes and credentials are handled by their own
     * tools and are rejected here.
     *
     * @return array<string, mixed>
     */
    private function updateClient(array $arguments, int $clientId, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $client = Client::find($clientId);
        if (! $client) {
            return ['error' => 'Client not found'];
        }

        $validated = $this->validateClientPayload($arguments, isCreate: false);
        if (isset($validated['error'])) {
            return $validated;
        }

        if (array_key_exists('reseller_id', $validated) && (int) $validated['reseller_id'] === (int) $client->id) {
            return ['error' => 'A client cannot be its own reseller.'];
        }

        $updated = $this->clientService->updateClient($client, $validated);

        $this->auditEntityExecution(
            'update_client',
            'client',
            (int) $updated->id,
            (int) $updated->id,
            $actorLabel,
            $this->mutationContentHash('update_client', (int) $updated->id, $validated),
            'Client updated ('.implode(', ', array_keys($validated)).').',
            TechnicianConfig::requiredAiActorUserId(),
        );

        return [
            'success' => true,
            'client_id' => $updated->id,
            'name' => $updated->name,
            'message' => 'Client updated.',
        ];
    }

    /**
     * update_client_site_notes — entity-scoped. Passes expected_updated_at
     * through to the optimistic-concurrency guard; a stale write surfaces the
     * service RuntimeException as a clean tool error.
     *
     * @return array<string, mixed>
     */
    private function updateClientSiteNotes(array $arguments, int $clientId, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $client = Client::find($clientId);
        if (! $client) {
            return ['error' => 'Client not found'];
        }

        $unexpected = array_values(array_diff(array_keys($arguments), ['site_notes', 'expected_updated_at']));
        if ($unexpected !== []) {
            return ['error' => 'update_client_site_notes accepts only site_notes and expected_updated_at.'];
        }

        if (! array_key_exists('site_notes', $arguments)) {
            return ['error' => 'site_notes is required.'];
        }

        $siteNotes = $arguments['site_notes'];
        if ($siteNotes !== null && ! is_string($siteNotes)) {
            return ['error' => 'site_notes must be a string or null.'];
        }

        $expectedUpdatedAt = $this->optionalString($arguments, 'expected_updated_at');
        if ($expectedUpdatedAt !== null
            && Validator::make(['expected_updated_at' => $expectedUpdatedAt], ['expected_updated_at' => ['date']])->fails()) {
            return ['error' => 'expected_updated_at must be a valid ISO-8601 timestamp.'];
        }

        try {
            $this->clientService->updateSiteNotes($client, $siteNotes, $expectedUpdatedAt, TechnicianConfig::requiredAiActorUserId());
        } catch (\RuntimeException $e) {
            return ['error' => $e->getMessage()];
        }

        $length = is_string($siteNotes) ? mb_strlen($siteNotes) : 0;
        $this->auditEntityExecution(
            'update_client_site_notes',
            'client',
            (int) $client->id,
            (int) $client->id,
            $actorLabel,
            $this->mutationContentHash('update_client_site_notes', (int) $client->id, ['length' => $length], $expectedUpdatedAt),
            'Client site notes updated ('.$length.' chars).',
            TechnicianConfig::requiredAiActorUserId(),
        );

        return [
            'success' => true,
            'client_id' => $client->id,
            'message' => 'Client site notes updated.',
        ];
    }

    /**
     * delete_client — entity-scoped, typed-confirm. Requires the exact client
     * name; ClientService::deleteClient blocks on open tickets / active
     * contracts / unpaid invoices (surfaced as clean tool errors) and soft-deletes.
     *
     * @return array<string, mixed>
     */
    private function deleteClient(array $arguments, int $clientId, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $client = Client::find($clientId);
        if (! $client) {
            return ['error' => 'Client not found'];
        }

        $unexpected = array_values(array_diff(array_keys($arguments), ['confirm_client_name', 'reason']));
        if ($unexpected !== []) {
            return ['error' => 'delete_client accepts only confirm_client_name and reason.'];
        }

        $confirm = $this->optionalString($arguments, 'confirm_client_name');
        if (! $this->confirmClientMatches($client, $confirm)) {
            return ['error' => 'The typed confirm_client_name does not match the target client. Deletion cancelled.'];
        }

        $reason = $this->optionalString($arguments, 'reason');

        try {
            $this->clientService->deleteClient($client);
        } catch (\RuntimeException $e) {
            return ['error' => $e->getMessage()];
        }

        $this->auditEntityExecution(
            'delete_client',
            'client',
            (int) $client->id,
            (int) $client->id,
            $actorLabel,
            $this->mutationContentHash('delete_client', (int) $client->id, ['name' => $client->name], $reason),
            'Client soft-deleted: '.$client->name.($reason ? ' — '.$reason : '').'.',
            TechnicianConfig::requiredAiActorUserId(),
        );

        return [
            'success' => true,
            'client_id' => $client->id,
            'message' => 'Client deleted.',
        ];
    }

    /**
     * Allowlist + validate a client create/update payload against the same
     * rules as ClientStoreRequest / ClientUpdateRequest, minus site_notes,
     * credentials, stage, and all integration IDs (never client-editable via MCP).
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed> Validated data, or ['error' => string].
     */
    private function validateClientPayload(array $arguments, bool $isCreate): array
    {
        $allowed = ['name', 'notes', 'phone', 'email', 'website', 'address_line1', 'address_line2', 'city', 'state', 'postcode', 'is_active', 'primary_tech_id', 'reseller_id'];
        $unexpected = array_values(array_diff(array_keys($arguments), $allowed));
        if ($unexpected !== []) {
            return ['error' => 'This tool accepts only: '.implode(', ', $allowed).'.'];
        }

        $validator = Validator::make($arguments, [
            'name' => $isCreate ? ['required', 'string', 'max:255'] : ['sometimes', 'required', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'website' => ['sometimes', 'nullable', 'url', 'max:255'],
            'address_line1' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address_line2' => ['sometimes', 'nullable', 'string', 'max:255'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'state' => ['sometimes', 'nullable', 'string', 'max:50'],
            'postcode' => ['sometimes', 'nullable', 'string', 'max:20'],
            'is_active' => ['sometimes', 'boolean'],
            'primary_tech_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'reseller_id' => ['sometimes', 'nullable', 'integer', 'exists:clients,id,deleted_at,NULL'],
        ]);

        if ($validator->fails()) {
            return ['error' => $validator->errors()->first()];
        }

        $validated = $validator->validated();

        if (! $isCreate && $validated === []) {
            return ['error' => 'update_client requires at least one field to change.'];
        }

        return $validated;
    }

    /**
     * create_contact — parent-scoped. client_id is the required parent (supplied
     * by the controller). Wraps PersonService::createPerson (primary-demotion +
     * additional-email sync happen in the service).
     *
     * @return array<string, mixed>
     */
    private function createContact(array $arguments, int $clientId, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $validated = $this->validatePersonPayload($arguments);
        if (isset($validated['error'])) {
            return $validated;
        }

        $validated['client_id'] = $clientId;
        $person = $this->personService->createPerson($validated);

        $this->auditEntityExecution(
            'create_contact',
            'person',
            (int) $person->id,
            (int) $person->client_id,
            $actorLabel,
            $this->mutationContentHash('create_contact', (int) $person->id, $validated),
            'Contact created: '.$this->contactDisplayName($person).' (client #'.$person->client_id.').',
            TechnicianConfig::requiredAiActorUserId(),
        );

        return [
            'success' => true,
            'contact_id' => $person->id,
            'client_id' => $person->client_id,
            'name' => trim((string) $person->full_name),
            'message' => 'Contact created.',
        ];
    }

    /**
     * update_contact — contact-scoped. The controller derives client scope from
     * contact_id and forbids a stray client_id. Wraps PersonService::updatePerson.
     *
     * @return array<string, mixed>
     */
    private function updateContact(array $arguments, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $person = $this->personForContact($arguments);
        if (is_array($person)) {
            return $person;
        }

        $fields = $arguments;
        unset($fields['contact_id']);
        $validated = $this->validatePersonPayload($fields, $person);
        if (isset($validated['error'])) {
            return $validated;
        }

        $updated = $this->personService->updatePerson($person, $validated);

        $this->auditEntityExecution(
            'update_contact',
            'person',
            (int) $updated->id,
            (int) $updated->client_id,
            $actorLabel,
            $this->mutationContentHash('update_contact', (int) $updated->id, $validated),
            'Contact updated ('.implode(', ', array_keys($validated)).').',
            TechnicianConfig::requiredAiActorUserId(),
        );

        return [
            'success' => true,
            'contact_id' => $updated->id,
            'client_id' => $updated->client_id,
            'name' => trim((string) $updated->full_name),
            'message' => 'Contact updated.',
        ];
    }

    /**
     * set_primary_contact — contact-scoped convenience. Promotes the contact to
     * primary; the service demotes the prior primary for that client.
     *
     * @return array<string, mixed>
     */
    private function setPrimaryContact(array $arguments, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $person = $this->personForContact($arguments);
        if (is_array($person)) {
            return $person;
        }

        $unexpected = array_values(array_diff(array_keys($arguments), ['contact_id', 'allow_inactive_contact']));
        if ($unexpected !== []) {
            return ['error' => 'set_primary_contact accepts only contact_id and allow_inactive_contact.'];
        }

        // psa-eu5la R2 / psa-iahn6: promoting a DEACTIVATED person to primary is refused
        // by default; the audited allow_inactive_contact opt-in permits it deliberately.
        if ($guard = $this->guardInactiveContact($person, $arguments)) {
            return $guard;
        }

        $updated = $this->personService->updatePerson($person, ['is_primary' => true]);

        $this->auditEntityExecution(
            'set_primary_contact',
            'person',
            (int) $updated->id,
            (int) $updated->client_id,
            $actorLabel,
            $this->mutationContentHash('set_primary_contact', (int) $updated->id, ['is_primary' => true]),
            'Contact set as primary: '.$this->contactDisplayName($updated).($updated->is_active ? '' : ' [inactive contact — allow_inactive_contact opt-in]').'.',
            TechnicianConfig::requiredAiActorUserId(),
        );

        return [
            'success' => true,
            'contact_id' => $updated->id,
            'client_id' => $updated->client_id,
            'message' => 'Primary contact set.',
        ];
    }

    /**
     * move_contact_to_client — contact-scoped, typed-confirm. Reparents the
     * contact to the target client (via updatePerson client_id change).
     *
     * @return array<string, mixed>
     */
    private function moveContactToClient(array $arguments, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $person = $this->personForContact($arguments);
        if (is_array($person)) {
            return $person;
        }

        $unexpected = array_values(array_diff(array_keys($arguments), ['contact_id', 'new_client_id', 'confirm_client_name', 'reason']));
        if ($unexpected !== []) {
            return ['error' => 'move_contact_to_client accepts only contact_id, new_client_id, confirm_client_name, and reason.'];
        }

        $newClientId = $this->positiveInteger($arguments['new_client_id'] ?? null);
        if ($newClientId === null) {
            return ['error' => 'new_client_id is required'];
        }

        $newClient = Client::find($newClientId);
        if (! $newClient) {
            return ['error' => 'Client not found'];
        }

        $confirm = $this->optionalString($arguments, 'confirm_client_name');
        if (! $this->confirmClientMatches($newClient, $confirm)) {
            return ['error' => 'The typed confirm_client_name does not match the target client. Contact move cancelled.'];
        }

        $reason = $this->optionalString($arguments, 'reason');
        $oldClientId = (int) $person->client_id;

        // A same-client "move" is a no-op — reject it so we never report detach
        // counts for a move that didn't change client_id (updatePerson would skip
        // the pivot reconcile since client_id is unchanged).
        if ($newClient->id === $oldClientId) {
            return ['error' => 'Contact already belongs to that client; nothing to move.'];
        }

        // Count the links that will become cross-client BEFORE updatePerson detaches them.
        $pivots = $this->personService->crossClientPivotCounts($person, $newClient->id);

        // Reparent as a non-primary in the target client — a moved contact must
        // not silently become a second primary there (the target keeps its own).
        $updated = $this->personService->updatePerson($person, ['client_id' => $newClient->id, 'is_primary' => false]);

        $this->auditEntityExecution(
            'move_contact_to_client',
            'person',
            (int) $updated->id,
            (int) $updated->client_id,
            $actorLabel,
            $this->mutationContentHash('move_contact_to_client', (int) $updated->id, ['new_client_id' => $newClient->id], $reason),
            'Contact '.$this->contactDisplayName($updated).' moved from client #'.$oldClientId.' to #'.$newClient->id
                .($pivots['contracts'] + $pivots['assets'] > 0 ? ' (detached '.$pivots['contracts'].' contract, '.$pivots['assets'].' device link(s))' : '')
                .($reason ? ' — '.$reason : '').'.',
            TechnicianConfig::requiredAiActorUserId(),
        );

        return [
            'success' => true,
            'contact_id' => $updated->id,
            'client_id' => $updated->client_id,
            'contracts_detached' => $pivots['contracts'],
            'assets_detached' => $pivots['assets'],
            'message' => 'Contact moved.'.($pivots['contracts'] + $pivots['assets'] > 0
                ? ' Detached '.$pivots['contracts'].' contract and '.$pivots['assets'].' device link(s) that pointed at a different client.'
                : ''),
        ];
    }

    /**
     * delete_contact — contact-scoped, typed-confirm on the full name.
     * PersonService::deletePerson blocks on open tickets (surfaced as a clean
     * error) and soft-deletes.
     *
     * @return array<string, mixed>
     */
    private function deleteContact(array $arguments, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $person = $this->personForContact($arguments);
        if (is_array($person)) {
            return $person;
        }

        $unexpected = array_values(array_diff(array_keys($arguments), ['contact_id', 'confirm_contact_name', 'reason']));
        if ($unexpected !== []) {
            return ['error' => 'delete_contact accepts only contact_id, confirm_contact_name, and reason.'];
        }

        $confirm = $this->optionalString($arguments, 'confirm_contact_name');
        if (! $this->confirmContactMatches($person, $confirm)) {
            return ['error' => 'The typed confirm_contact_name does not match the target contact. Deletion cancelled.'];
        }

        $reason = $this->optionalString($arguments, 'reason');
        $clientId = (int) $person->client_id;
        $display = $this->contactDisplayName($person);

        try {
            $this->personService->deletePerson($person);
        } catch (\RuntimeException $e) {
            return ['error' => $e->getMessage()];
        }

        $this->auditEntityExecution(
            'delete_contact',
            'person',
            (int) $person->id,
            $clientId,
            $actorLabel,
            $this->mutationContentHash('delete_contact', (int) $person->id, ['name' => $person->full_name], $reason),
            'Contact soft-deleted: '.$display.($reason ? ' — '.$reason : '').'.',
            TechnicianConfig::requiredAiActorUserId(),
        );

        return [
            'success' => true,
            'contact_id' => $person->id,
            'client_id' => $clientId,
            'message' => 'Contact deleted.',
        ];
    }

    /** @return Person|array<string, string> */
    /**
     * Strict opt-in for referencing a DEACTIVATED contact on a write (psa-eu5la R2).
     * A safety opt-in must require a REAL boolean — "yes"/"1"/1 must not permit routing
     * to an offboarded contact — so only a literal boolean true opts in.
     *
     * @param  array<string, mixed>  $arguments
     */
    private static function allowsInactiveContact(array $arguments): bool
    {
        return ($arguments['allow_inactive_contact'] ?? false) === true;
    }

    /**
     * The uniform active-contact write contract (psa-eu5la R2 / psa-iahn6): refuse a
     * deactivated/offboarded contact on any contact-write UNLESS the caller passes an
     * explicit, audited allow_inactive_contact=true — offboarding/billing/audit
     * legitimately reference a historical contact. Returns an error array to short-
     * circuit, or null to proceed.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>|null
     */
    private function guardInactiveContact(Person $contact, array $arguments): ?array
    {
        if ($contact->is_active || self::allowsInactiveContact($arguments)) {
            return null;
        }

        return ['error' => 'Contact '.$contact->id.' is deactivated/offboarded; routing to a deactivated contact is refused by default. Pass allow_inactive_contact=true to deliberately reference this historical contact (e.g. offboarding, billing, or audit).'];
    }

    private function personForContact(array $arguments): Person|array
    {
        $contactId = $this->positiveInteger($arguments['contact_id'] ?? null);
        if ($contactId === null) {
            return ['error' => 'contact_id is required'];
        }

        $person = Person::find($contactId);
        if (! $person) {
            return ['error' => 'Contact not found'];
        }

        return $person;
    }

    private function confirmContactMatches(Person $person, ?string $typed): bool
    {
        if ($typed === null) {
            return false;
        }

        return strcasecmp(trim($typed), trim((string) $person->full_name)) === 0;
    }

    private function contactDisplayName(Person $person): string
    {
        $name = trim((string) $person->full_name);

        return $name !== '' ? $name : 'contact #'.$person->id;
    }

    /**
     * Allowlist + validate a contact create/update payload against the same rules
     * as PersonStore/UpdateRequest. The Person model leaves portal_enabled /
     * password / company_wide_access / cipp_* / mailbox_* mass-assignable, so
     * THIS allowlist is the security boundary — it also excludes department /
     * office_location (CIPP-sync-only, absent from the FormRequests).
     *
     * $person is the contact being updated, null on create. An address it already
     * has is accepted as stored.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed> Validated data, or ['error' => string].
     */
    private function validatePersonPayload(array $arguments, ?Person $person = null): array
    {
        $allowed = ['first_name', 'last_name', 'email', 'phone', 'mobile', 'job_title', 'notes', 'person_type', 'is_primary', 'is_active', 'additional_emails'];
        $unexpected = array_values(array_diff(array_keys($arguments), $allowed));
        if ($unexpected !== []) {
            return ['error' => 'This tool accepts only: '.implode(', ', $allowed).'.'];
        }

        if ($person !== null) {
            $arguments = PersonAddressRules::keepStored($arguments, $person);
        }
        $addressRules = PersonAddressRules::rules($person);

        $validator = Validator::make($arguments, [
            'first_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'email' => ['sometimes', ...$addressRules['email']],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'mobile' => ['sometimes', 'nullable', 'string', 'max:20'],
            'job_title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'person_type' => ['sometimes', 'required', 'string', Rule::in(array_column(\App\Enums\PersonType::cases(), 'value'))],
            'is_primary' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'additional_emails' => ['sometimes', 'nullable', 'array', 'max:10'],
            'additional_emails.*.email' => $addressRules['additional_emails.*.email'],
            'additional_emails.*.label' => ['sometimes', 'nullable', 'string', 'max:50'],
        ]);

        if ($validator->fails()) {
            return ['error' => $validator->errors()->first()];
        }

        $validated = $validator->validated();

        if ($person !== null && $validated === []) {
            return ['error' => 'update_contact requires at least one field to change.'];
        }

        return $validated;
    }

    /**
     * create_asset — parent-scoped. client_id is the required parent (supplied
     * by the controller). Wraps AssetService::createAsset.
     *
     * @return array<string, mixed>
     */
    private function createAsset(array $arguments, int $clientId, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $validated = $this->validateAssetPayload($arguments, isCreate: true);
        if (isset($validated['error'])) {
            return $validated;
        }

        $validated['client_id'] = $clientId;
        $asset = $this->assetService->createAsset($validated);

        $this->auditEntityExecution(
            'create_asset',
            'asset',
            (int) $asset->id,
            $asset->client_id,
            $actorLabel,
            $this->mutationContentHash('create_asset', (int) $asset->id, $validated),
            'Asset created: '.$asset->name.' (client #'.$asset->client_id.').',
            TechnicianConfig::requiredAiActorUserId(),
        );

        return [
            'success' => true,
            'asset_id' => $asset->id,
            'client_id' => $asset->client_id,
            'name' => $asset->name,
            'message' => 'Asset created.',
        ];
    }

    /**
     * update_asset — asset-scoped. The controller derives scope from asset_id
     * and forbids a stray client_id. Wraps AssetService::updateAsset. Only the
     * manual AssetUpdateRequest fields are accepted (never vendor/RMM fields).
     *
     * @return array<string, mixed>
     */
    private function rebindTacticalAsset(array $arguments, int $clientId, string $actorLabel): array
    {
        // Same kill-switch gate as every other immediate asset mutator here
        // (create/update/retire/restore/link_asset_user/merge_asset_now): this arm
        // commits FK moves and an audit row, so it must refuse when they refuse.
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $validator = Validator::make($arguments, [
            'asset_id' => ['required', 'integer', 'min:1'],
            'target_asset_id' => ['required', 'integer', 'min:1'],
            'client_id' => ['prohibited'],
        ]);
        if ($validator->fails()) {
            return ['error' => $validator->errors()->first()];
        }
        try {
            return app(\App\Services\Tactical\TacticalAssetRebindService::class)->rebind(
                (int) $arguments['asset_id'], (int) $arguments['target_asset_id'], $clientId, $actorLabel,
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            return ['error' => $e->validator->errors()->first()];
        }
    }

    /**
     * unlink_tactical_asset — asset-scoped like rebind: the controller derives
     * scope from asset_id and forbids a stray client_id. Local only; see
     * TacticalAssetUnlinkService.
     *
     * @return array<string, mixed>
     */
    private function unlinkTacticalAsset(array $arguments, int $clientId, string $actorLabel): array
    {
        // Same kill-switch gate as rebind and every other immediate asset mutator.
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $validator = Validator::make($arguments, [
            'asset_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:'.\App\Services\Tactical\TacticalAssetUnlinkService::REASON_MAX],
            'client_id' => ['prohibited'],
        ]);
        if ($validator->fails()) {
            return ['error' => $validator->errors()->first()];
        }
        try {
            return app(\App\Services\Tactical\TacticalAssetUnlinkService::class)->unlink(
                (int) $arguments['asset_id'], $clientId, $actorLabel, (string) $arguments['reason'],
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            return ['error' => $e->validator->errors()->first()];
        }
    }

    private function updateAsset(array $arguments, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $asset = $this->assetForId($arguments);
        if (is_array($asset)) {
            return $asset;
        }

        $fields = $arguments;
        unset($fields['asset_id']);
        $validated = $this->validateAssetPayload($fields, isCreate: false);
        if (isset($validated['error'])) {
            return $validated;
        }

        $updated = $this->assetService->updateAsset($asset, $validated);

        $this->auditEntityExecution(
            'update_asset',
            'asset',
            (int) $updated->id,
            $updated->client_id,
            $actorLabel,
            $this->mutationContentHash('update_asset', (int) $updated->id, $validated),
            'Asset updated ('.implode(', ', array_keys($validated)).').',
            TechnicianConfig::requiredAiActorUserId(),
        );

        return [
            'success' => true,
            'asset_id' => $updated->id,
            'client_id' => $updated->client_id,
            'name' => $updated->name,
            'message' => 'Asset updated.',
        ];
    }

    /**
     * retire_asset — asset-scoped, typed-confirm on the asset name.
     * AssetService::deleteAsset blocks on open tickets (surfaced as a clean
     * error) and is the only sanctioned soft-delete path.
     *
     * @return array<string, mixed>
     */
    private function retireAsset(array $arguments, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $asset = $this->assetForId($arguments);
        if (is_array($asset)) {
            return $asset;
        }

        $unexpected = array_values(array_diff(array_keys($arguments), ['asset_id', 'confirm_asset_name', 'reason']));
        if ($unexpected !== []) {
            return ['error' => 'retire_asset accepts only asset_id, confirm_asset_name, and reason.'];
        }

        $confirm = $this->optionalString($arguments, 'confirm_asset_name');
        if (! $this->confirmAssetMatches($asset, $confirm)) {
            return ['error' => 'The typed confirm_asset_name does not match the target asset. Retire cancelled.'];
        }

        $reason = $this->optionalString($arguments, 'reason');
        $clientId = $asset->client_id;
        $name = (string) $asset->name;

        try {
            $this->assetService->deleteAsset($asset);
        } catch (\RuntimeException $e) {
            return ['error' => $e->getMessage()];
        }

        $this->auditEntityExecution(
            'retire_asset',
            'asset',
            (int) $asset->id,
            $clientId,
            $actorLabel,
            $this->mutationContentHash('retire_asset', (int) $asset->id, ['name' => $name], $reason),
            'Asset retired: '.$name.($reason ? ' — '.$reason : '').'.',
            TechnicianConfig::requiredAiActorUserId(),
        );

        return [
            'success' => true,
            'asset_id' => $asset->id,
            'client_id' => $clientId,
            'message' => 'Asset retired.',
        ];
    }

    /**
     * restore_asset — asset-scoped (operates on a soft-deleted asset). Mirrors
     * AssetController::restore: withTrashed find, restore, reactivate.
     *
     * @return array<string, mixed>
     */
    private function restoreAsset(array $arguments, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $unexpected = array_values(array_diff(array_keys($arguments), ['asset_id']));
        if ($unexpected !== []) {
            return ['error' => 'restore_asset accepts only asset_id.'];
        }

        $assetId = $this->positiveInteger($arguments['asset_id'] ?? null);
        if ($assetId === null) {
            return ['error' => 'asset_id is required'];
        }

        $asset = Asset::withTrashed()->find($assetId);
        if (! $asset) {
            return ['error' => 'Asset not found'];
        }
        // Not retired, or a merge tombstone: Asset::restoreRefusal() is the one
        // rule, shared with the include_retired reads' `restorable` flag.
        if (($refusal = $asset->restoreRefusal()) !== null) {
            return ['error' => $refusal];
        }

        $asset->restore();
        $asset->is_active = true;
        $asset->endLitsrmmClaim();
        $asset->save();

        $this->auditEntityExecution(
            'restore_asset',
            'asset',
            (int) $asset->id,
            $asset->client_id,
            $actorLabel,
            $this->mutationContentHash('restore_asset', (int) $asset->id, ['restored' => true]),
            'Asset restored: '.$asset->name.'.',
            TechnicianConfig::requiredAiActorUserId(),
        );

        return [
            'success' => true,
            'asset_id' => $asset->id,
            'client_id' => $asset->client_id,
            'message' => 'Asset restored.',
        ];
    }

    /**
     * link_asset_user — asset-scoped. Mirrors AssetController::addUser: enforces
     * person.client_id === asset.client_id, dedups, attaches a manual pivot.
     *
     * @return array<string, mixed>
     */
    private function linkAssetUser(array $arguments, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $asset = $this->assetForId($arguments);
        if (is_array($asset)) {
            return $asset;
        }

        $unexpected = array_values(array_diff(array_keys($arguments), ['asset_id', 'person_id']));
        if ($unexpected !== []) {
            return ['error' => 'link_asset_user accepts only asset_id and person_id.'];
        }

        $personId = $this->positiveInteger($arguments['person_id'] ?? null);
        if ($personId === null) {
            return ['error' => 'person_id is required'];
        }

        // Cross-client guard: the person must belong to the asset's client.
        $person = Person::where('id', $personId)->where('client_id', $asset->client_id)->first();
        if (! $person) {
            return ['error' => 'Person not found or does not belong to the asset client.'];
        }

        // Idempotent if already linked.
        if ($asset->users()->where('person_id', $personId)->exists()) {
            return [
                'success' => true,
                'idempotent' => true,
                'asset_id' => $asset->id,
                'person_id' => $personId,
                'message' => 'Person already linked to this asset.',
            ];
        }

        $asset->users()->attach($personId, ['is_primary' => false, 'assignment_source' => 'manual', 'last_seen_at' => null]);

        $this->auditEntityExecution(
            'link_asset_user',
            'asset',
            (int) $asset->id,
            $asset->client_id,
            $actorLabel,
            $this->mutationContentHash('link_asset_user', (int) $asset->id, ['person_id' => $personId]),
            'Linked person #'.$personId.' to asset '.$asset->name.'.',
            TechnicianConfig::requiredAiActorUserId(),
        );

        return [
            'success' => true,
            'asset_id' => $asset->id,
            'person_id' => $personId,
            'message' => 'Person linked to asset.',
        ];
    }

    /**
     * unlink_asset_user — asset-scoped. Mirrors AssetController::removeUser
     * (pivot detach); idempotent when the person is not linked.
     *
     * @return array<string, mixed>
     */
    private function unlinkAssetUser(array $arguments, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $asset = $this->assetForId($arguments);
        if (is_array($asset)) {
            return $asset;
        }

        $unexpected = array_values(array_diff(array_keys($arguments), ['asset_id', 'person_id']));
        if ($unexpected !== []) {
            return ['error' => 'unlink_asset_user accepts only asset_id and person_id.'];
        }

        $personId = $this->positiveInteger($arguments['person_id'] ?? null);
        if ($personId === null) {
            return ['error' => 'person_id is required'];
        }

        if (! $asset->users()->where('person_id', $personId)->exists()) {
            return [
                'success' => true,
                'idempotent' => true,
                'asset_id' => $asset->id,
                'person_id' => $personId,
                'message' => 'Person was not linked to this asset.',
            ];
        }

        $asset->users()->detach($personId);

        $this->auditEntityExecution(
            'unlink_asset_user',
            'asset',
            (int) $asset->id,
            $asset->client_id,
            $actorLabel,
            $this->mutationContentHash('unlink_asset_user', (int) $asset->id, ['person_id' => $personId]),
            'Unlinked person #'.$personId.' from asset '.$asset->name.'.',
            TechnicianConfig::requiredAiActorUserId(),
        );

        return [
            'success' => true,
            'asset_id' => $asset->id,
            'person_id' => $personId,
            'message' => 'Person unlinked from asset.',
        ];
    }

    /**
     * set_primary_asset_user — asset-scoped. Mirrors AssetController::setPrimaryUser
     * (demote-then-promote), hardened to require the person be linked first
     * (the controller silently no-ops otherwise).
     *
     * @return array<string, mixed>
     */
    private function setPrimaryAssetUser(array $arguments, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $asset = $this->assetForId($arguments);
        if (is_array($asset)) {
            return $asset;
        }

        $unexpected = array_values(array_diff(array_keys($arguments), ['asset_id', 'person_id']));
        if ($unexpected !== []) {
            return ['error' => 'set_primary_asset_user accepts only asset_id and person_id.'];
        }

        $personId = $this->positiveInteger($arguments['person_id'] ?? null);
        if ($personId === null) {
            return ['error' => 'person_id is required'];
        }

        if (! $asset->users()->where('person_id', $personId)->exists()) {
            return ['error' => 'That person is not linked to this asset; link them first.'];
        }

        DB::table('asset_person')->where('asset_id', $asset->id)->where('is_primary', true)->update(['is_primary' => false]);
        DB::table('asset_person')->where('asset_id', $asset->id)->where('person_id', $personId)->update(['is_primary' => true]);

        $this->auditEntityExecution(
            'set_primary_asset_user',
            'asset',
            (int) $asset->id,
            $asset->client_id,
            $actorLabel,
            $this->mutationContentHash('set_primary_asset_user', (int) $asset->id, ['person_id' => $personId]),
            'Set person #'.$personId.' as primary user of asset '.$asset->name.'.',
            TechnicianConfig::requiredAiActorUserId(),
        );

        return [
            'success' => true,
            'asset_id' => $asset->id,
            'person_id' => $personId,
            'message' => 'Primary asset user set.',
        ];
    }

    /**
     * link_email_to_ticket — intake MANAGE verb. Thin reuse of
     * EmailService::linkEmailToTicket; no reimplementation. The audited
     * summary is built from ids + reason only — never $email->body_text.
     *
     * @return array<string, mixed>
     */
    private function linkEmailToTicket(array $arguments, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $reason = $this->requiredString($arguments, 'reason');
        if ($reason === null) {
            return ['error' => 'reason is required'];
        }

        $email = Email::find((int) ($arguments['email_id'] ?? 0));
        if (! $email) {
            return ['error' => 'Email item not found'];
        }

        $ticket = Ticket::automationVisible()->find((int) ($arguments['ticket_id'] ?? 0));
        if (! $ticket) {
            return $this->heldTicketRefusal((int) ($arguments['ticket_id'] ?? 0), null) ?? ['error' => 'Ticket not found'];
        }

        // Mutation + audit atomic (the ticket's client_id is nullable — pass it through
        // as ?int, never (int)-cast it to 0 which would violate the audit FK).
        DB::transaction(function () use ($email, $ticket, $actorLabel, $reason): void {
            $this->email->linkEmailToTicket($email, $ticket);
            $this->auditEntityExecution(
                'link_email_to_ticket',
                'email',
                (int) $email->id,
                $ticket->client_id,
                $actorLabel,
                $this->mutationContentHash('link_email_to_ticket', (int) $email->id, ['ticket_id' => $ticket->id], $reason),
                'Email #'.$email->id.' linked to ticket #'.$ticket->id.': '.$reason,
                TechnicianConfig::requiredAiActorUserId(),
            );
        });

        return [
            'success' => true,
            'email_id' => $email->id,
            'ticket_id' => $ticket->id,
            'message' => 'Email linked to ticket.',
        ];
    }

    /**
     * create_ticket_from_email — intake MANAGE verb. Thin reuse of
     * EmailService::autoCreateTicketFromEmail; no reimplementation. Guards
     * client_id !== null (the native method has no such guard — it assumes
     * the caller already resolved the sender). Audited summary is ids +
     * reason only — never $email->body_text.
     *
     * @return array<string, mixed>
     */
    private function createTicketFromEmail(array $arguments, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $reason = $this->requiredString($arguments, 'reason');
        if ($reason === null) {
            return ['error' => 'reason is required'];
        }

        // Card lA3Go3Sb: refused before any write. A new ticket is born new; an email linked
        // to an existing ticket (a vendor burst) takes the status as a move from that ticket's
        // status, checked inside the same transaction.
        $status = RequiredTicketStatus::parse($arguments[RequiredTicketStatus::PARAMETER] ?? null, 'create_ticket_from_email');
        if (is_array($status)) {
            return $status;
        }

        $email = Email::find((int) ($arguments['email_id'] ?? 0));
        if (! $email) {
            return ['error' => 'Email item not found'];
        }
        $contractId = $arguments['contract_id'] ?? null;

        try {
            $ticket = DB::transaction(function () use ($email, $actorLabel, $reason, $contractId, $status): Ticket|array {
                $ticket = $this->createTicketFromEmailLocked($email, $actorLabel, $reason, $contractId);
                if ($ticket instanceof Ticket) {
                    $this->ticketService->applyStatusWithinTransaction($ticket, $status, TechnicianConfig::requiredAiActorUserId(), RequiredTicketStatus::portalNoticeFor('create_ticket_from_email'), 'create_ticket_from_email');
                }

                return $ticket;
            });
        } catch (\App\Services\ContractNotAllowedException $e) {
            // Thrown by TicketService::contractForNewTicket before any write; nothing to keep.
            return $e->toolRefusal();
        } catch (TicketStatusMoveRefused $e) {
            return $this->statusMoveRefusal($e);
        }

        if (is_array($ticket)) {
            return $ticket;
        }

        return [
            'success' => true,
            'email_id' => $email->id,
            'ticket_id' => $ticket->id,
            'ticket_display_id' => $ticket->display_id,
            'linked_existing' => ! $ticket->wasRecentlyCreated,
            'status' => $ticket->status->value,
            'message' => 'Ticket created or linked from email.',
        ] + $this->createdContractBlock($ticket);
    }

    /** @return Ticket|array<string, mixed> */
    private function createTicketFromEmailLocked(Email $email, string $actorLabel, string $reason, mixed $contractId): Ticket|array
    {
        $email = Email::whereKey($email->id)->lockForUpdate()->firstOrFail();
        if ($email->ticket_id !== null) {
            return ['error' => 'Email already linked to ticket #'.$email->ticket_id.'.', 'ticket_id' => $email->ticket_id];
        }
        if ($email->client_id === null) {
            return ['error' => 'Email has no resolved client; resolve the sender before creating a ticket.'];
        }
        // Card I3EvQKUV PR 3: a supplied contract is checked against the email's client
        // up front, so a refusal never depends on which create path runs below.
        $this->ticketService->contractForNewTicket($email->client_id, $contractId);
        $ticket = $this->email->autoCreateTicketFromEmail($email, $contractId);
        $this->auditEntityExecution(
            'create_ticket_from_email',
            'email',
            (int) $email->id,
            $ticket->client_id,
            $actorLabel,
            $this->mutationContentHash('create_ticket_from_email', (int) $email->id, ['ticket_id' => $ticket->id], $reason),
            'Email #'.$email->id.' created/linked ticket #'.$ticket->id.': '.$reason,
            TechnicianConfig::requiredAiActorUserId(),
        );

        return $ticket;
    }

    /**
     * dismiss_email_item — intake MANAGE verb. Thin reuse of
     * EmailService::dismissEmail; no reimplementation. Audited summary is id
     * + reason only — never $email->body_text.
     *
     * @return array<string, mixed>
     */
    private function dismissEmailItem(array $arguments, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $reason = $this->requiredString($arguments, 'reason');
        if ($reason === null) {
            return ['error' => 'reason is required'];
        }

        $email = Email::find((int) ($arguments['email_id'] ?? 0));
        if (! $email) {
            return ['error' => 'Email item not found'];
        }

        $actorId = TechnicianConfig::requiredAiActorUserId();
        DB::transaction(function () use ($email, $actorLabel, $reason, $actorId): void {
            $this->email->dismissEmail($email, $actorId);
            $this->auditEntityExecution(
                'dismiss_email_item',
                'email',
                (int) $email->id,
                $email->client_id,
                $actorLabel,
                $this->mutationContentHash('dismiss_email_item', (int) $email->id, [], $reason),
                'Email #'.$email->id.' dismissed: '.$reason,
                $actorId,
            );
        });

        return [
            'success' => true,
            'email_id' => $email->id,
            'message' => 'Email dismissed.',
        ];
    }

    /**
     * link_call_to_ticket — intake MANAGE verb. Thin reuse of
     * PhoneCallService::linkCallToTicketWithNote; no reimplementation. The
     * audited summary is built from ids + reason only — never
     * $call->transcription.
     *
     * @return array<string, mixed>
     */
    private function linkCallToTicket(array $arguments, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        if ($error = $this->refuseMissingCallBillable($arguments)) {
            return $error;
        }
        $billable = (bool) $arguments['billable'];

        $reason = $this->requiredString($arguments, 'reason');
        if ($reason === null) {
            return ['error' => 'reason is required'];
        }
        if ($error = $this->refuseOverlongCallLinkReason($reason)) {
            return $error;
        }

        $call = PhoneCall::find((int) ($arguments['phone_call_id'] ?? 0));
        if (! $call) {
            return ['error' => 'Phone call not found'];
        }

        $ticket = Ticket::automationVisible()->find((int) ($arguments['ticket_id'] ?? 0));
        if (! $ticket) {
            return $this->heldTicketRefusal((int) ($arguments['ticket_id'] ?? 0), null) ?? ['error' => 'Ticket not found'];
        }

        // A call a technician already followed up on (in particular, marked spam)
        // is resolved — attaching it to a ticket silently undoes that decision.
        // Same override-invariant as create_ticket_from_call (psa-mgok).
        if ($call->isFollowedUp()) {
            return ['error' => 'Phone call was already followed up on by a technician (followed_up_at is set) — it may have been dismissed as spam. Refusing to link it to a ticket; clear the follow-up state first if this is a genuine request.'];
        }

        if ($error = $this->refuseUnconfiguredAiActor()) {
            return $error;
        }

        // The link, the billing decision and the audit row commit together or not
        // at all: a refused billability apply rolls the link back.
        $refusal = null;
        try {
            DB::transaction(function () use ($call, $ticket, $actorLabel, $reason, $billable, &$refusal): void {
                $this->holdBackLinkDebit($call, $billable);
                $this->phoneCallService->linkCallToTicketWithNote($call, $ticket->id, "Linked via MCP: {$reason}");
                $this->releaseHeldBackBillable($call, $billable);
                $refusal = $this->applyLinkedCallBillable($call, $billable, $reason, $actorLabel);
                if ($refusal !== null) {
                    throw new \RuntimeException($refusal);
                }
                $this->auditEntityExecution(
                    'link_call_to_ticket',
                    'phone_call',
                    (int) $call->id,
                    $ticket->client_id,
                    $actorLabel,
                    $this->mutationContentHash('link_call_to_ticket', (int) $call->id, ['ticket_id' => $ticket->id, 'billable' => $billable], $reason),
                    'Phone call #'.$call->id.' linked to ticket #'.$ticket->id.': '.$reason,
                    TechnicianConfig::requiredAiActorUserId(),
                );
            });
        } catch (\RuntimeException $e) {
            if ($refusal === null) {
                throw $e;
            }

            return ['error' => $refusal];
        }

        return [
            'success' => true,
            'phone_call_id' => $call->id,
            'ticket_id' => $ticket->id,
            'is_billable' => (bool) PhoneCall::whereKey($call->id)->value('is_billable'),
            'message' => 'Phone call linked to ticket.',
        ];
    }

    /**
     * create_ticket_from_call — intake MANAGE verb. Thin reuse of
     * PhoneCallService::createTicketFromCall (which itself calls
     * linkCallToTicketWithNote internally); no reimplementation. Guards
     * client_id !== null — the native method's docblock states this as a
     * precondition the caller must already satisfy, it does not check it
     * itself. Audited summary is ids + reason only — never
     * $call->transcription.
     *
     * @return array<string, mixed>
     */
    private function createTicketFromCall(array $arguments, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        if ($error = $this->refuseMissingCallBillable($arguments)) {
            return $error;
        }
        $billable = (bool) $arguments['billable'];

        $reason = $this->requiredString($arguments, 'reason');
        if ($reason === null) {
            return ['error' => 'reason is required'];
        }
        if ($error = $this->refuseOverlongCallLinkReason($reason)) {
            return $error;
        }

        // Card lA3Go3Sb: the ticket is born new; refused before any write.
        $status = $this->requiredStatusForNewTicket($arguments, 'create_ticket_from_call');
        if (is_array($status)) {
            return $status;
        }

        $call = PhoneCall::find((int) ($arguments['phone_call_id'] ?? 0));
        if (! $call) {
            return ['error' => 'Phone call not found'];
        }

        if ($call->client_id === null) {
            return ['error' => 'Phone call has no resolved client; resolve the caller to a client before creating a ticket.'];
        }

        // followed_up_at is a technician's resolution marker — set when a call
        // is handled and, in particular, when it is marked spam (which also
        // blocks the caller). Manufacturing a ticket from such a call silently
        // undoes that dismissal, so refuse rather than override a human's call.
        if ($call->isFollowedUp()) {
            return ['error' => 'Phone call was already followed up on by a technician (followed_up_at is set) — it may have been dismissed as spam. Refusing to create a ticket; clear the follow-up state first if this is a genuine new request.'];
        }

        // Card I3EvQKUV PR 3: refused before anything is written; the call takes the
        // picked contract too (PhoneCallService::createTicketFromCall stamps it).
        $contractId = $arguments['contract_id'] ?? null;
        try {
            $this->ticketService->contractForNewTicket($call->client_id, $contractId);
        } catch (\App\Services\ContractNotAllowedException $e) {
            return $e->toolRefusal();
        }

        if ($error = $this->refuseUnconfiguredAiActor()) {
            return $error;
        }

        $refusal = null;
        try {
            $ticket = DB::transaction(function () use ($call, $actorLabel, $reason, $contractId, $billable, $status, &$refusal): Ticket {
                $this->holdBackLinkDebit($call, $billable);
                $ticket = $this->phoneCallService->createTicketFromCall($call, $contractId);
                $this->ticketService->applyStatusWithinTransaction($ticket, $status, TechnicianConfig::requiredAiActorUserId(), RequiredTicketStatus::portalNoticeFor('create_ticket_from_call'), 'create_ticket_from_call');
                $this->releaseHeldBackBillable($call, $billable);
                $refusal = $this->applyLinkedCallBillable($call, $billable, $reason, $actorLabel);
                if ($refusal !== null) {
                    throw new \RuntimeException($refusal);
                }
                $this->auditEntityExecution(
                    'create_ticket_from_call',
                    'phone_call',
                    (int) $call->id,
                    $ticket->client_id,
                    $actorLabel,
                    $this->mutationContentHash('create_ticket_from_call', (int) $call->id, ['ticket_id' => $ticket->id, 'billable' => $billable], $reason),
                    'Phone call #'.$call->id.' created ticket #'.$ticket->id.': '.$reason,
                    TechnicianConfig::requiredAiActorUserId(),
                );

                return $ticket;
            });
        } catch (\App\Services\ContractNotAllowedException $e) {
            return $e->toolRefusal();
        } catch (TicketStatusMoveRefused $e) {
            return $this->statusMoveRefusal($e);
        } catch (\RuntimeException $e) {
            if ($refusal === null) {
                throw $e;
            }

            return ['error' => $refusal];
        }

        return [
            'success' => true,
            'phone_call_id' => $call->id,
            'ticket_id' => $ticket->id,
            'ticket_display_id' => $ticket->display_id,
            'is_billable' => (bool) PhoneCall::whereKey($call->id)->value('is_billable'),
            'call_contract_id' => PhoneCall::whereKey($call->id)->value('contract_id'),
            'status' => $ticket->status->value,
            'message' => 'Ticket created from phone call.',
        ] + $this->createdContractBlock($ticket);
    }

    /** @return Asset|array<string, string> */
    private function assetForId(array $arguments): Asset|array
    {
        $assetId = $this->positiveInteger($arguments['asset_id'] ?? null);
        if ($assetId === null) {
            return ['error' => 'asset_id is required'];
        }

        $asset = Asset::find($assetId);
        if (! $asset) {
            return ['error' => 'Asset not found'];
        }

        return $asset;
    }

    private function confirmAssetMatches(Asset $asset, ?string $typed): bool
    {
        if ($typed === null) {
            return false;
        }

        return strcasecmp(trim($typed), trim((string) $asset->name)) === 0;
    }

    /**
     * Allowlist + validate an asset create/update payload against the same rules
     * as AssetStore/UpdateRequest. The Asset model's $fillable carries ~60
     * vendor/sync fields (ninja/level/controld/zorus/m365/comet/servosity/
     * screenconnect/tactical, rmm_online, …), so THIS allowlist is the boundary.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed> Validated data, or ['error' => string].
     */
    private function validateAssetPayload(array $arguments, bool $isCreate): array
    {
        $allowed = ['name', 'notes', 'asset_type', 'serial_number', 'hostname', 'os', 'ip_address', 'is_active'];
        $unexpected = array_values(array_diff(array_keys($arguments), $allowed));
        if ($unexpected !== []) {
            return ['error' => 'This tool accepts only: '.implode(', ', $allowed).'.'];
        }

        $validator = Validator::make($arguments, [
            'name' => $isCreate ? ['required', 'string', 'max:255'] : ['sometimes', 'required', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'asset_type' => ['sometimes', 'nullable', 'string', 'max:100'],
            'serial_number' => ['sometimes', 'nullable', 'string', 'max:255'],
            'hostname' => ['sometimes', 'nullable', 'string', 'max:255'],
            'os' => ['sometimes', 'nullable', 'string', 'max:255'],
            'ip_address' => ['sometimes', 'nullable', 'ip'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if ($validator->fails()) {
            return ['error' => $validator->errors()->first()];
        }

        $validated = $validator->validated();

        if (! $isCreate && $validated === []) {
            return ['error' => 'update_asset requires at least one field to change.'];
        }

        return $validated;
    }

    /** @return array<string, mixed> */
    private function sendEmail(array $arguments, int $clientId, string $actorLabel, ?string $tokenLabel = null): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $reason = $this->requiredString($arguments, 'reason');
        if ($reason === null) {
            return ['error' => 'reason is required'];
        }

        $body = $this->requiredString($arguments, 'body');
        if ($body === null) {
            return ['error' => 'body is required'];
        }

        $ticket = $this->ticketForClient($arguments['ticket_id'] ?? null, $clientId);
        if (is_array($ticket)) {
            return $ticket;
        }

        // Refuse before the note, responded_at and audit writes (c1:v3:1): EmailService would
        // refuse the send anyway, and a swallowed refusal after those writes reads as success.
        if ($ticket->isUnverifiedContactIntake()) {
            return ['error' => 'send_email refused: this ticket is an unverified web-form intake; staff must verify it before any email is sent.'];
        }

        // Card lA3Go3Sb: required, refused before the note or the send. Applied only after
        // the send returns success (a ticket never reads pending_client for an email that
        // did not go).
        $status = RequiredTicketStatus::resolveFor($ticket, $arguments[RequiredTicketStatus::PARAMETER] ?? null, 'send_email');
        if (is_array($status)) {
            return $status;
        }

        try {
            $resolved = $this->recipients->resolve(
                $ticket,
                (array) ($arguments['to'] ?? []),
                (array) ($arguments['cc'] ?? []),
                RecipientContext::Direct,
                TechnicianConfig::allowArbitraryEmailRecipients(),
                TechnicianConfig::directEmailNewRecipients(),
            );
        } catch (RecipientValidationException $e) {
            return ['error' => $e->getMessage()];
        }

        // psa-kt82: recipients are now variable, so the idempotency key includes the
        // resolved To/CC set — the same body to a different audience is a new send.
        $contentHash = $this->contentHash('send_email', $ticket->id, $resolved->hashPayload($body));
        if ($this->alreadyExecuted('send_email', $ticket->id, $contentHash)) {
            // Card lA3Go3Sb (r1 diff:5, r2 diff:5): the email is never sent again to change a
            // status. The requested status alone is applied, and only when a send of THIS body
            // to THIS resolved audience is recorded as delivered (see deliveredToSameAudience);
            // the result reports it. Otherwise it says delivery could not be confirmed, which is
            // all this path can know.
            $delivered = $this->deliveredToSameAudience($ticket, $body, $resolved);

            return $this->idempotentResult('send_email', $ticket)
                + $this->statusOnReplay($ticket, $status, 'send_email', $delivered ? null : 'delivery of the earlier identical email to these recipients could not be confirmed, and a status rides only a confirmed send', [$resolved->to, ...$resolved->cc]);
        }

        if ($this->rateLimited('send_email', $ticket->id, $this->cooldownSeconds('mcp_direct_send_email_cooldown_seconds', 300))) {
            return ['error' => 'send_email rate limit: direct email already sent for this ticket recently. Nothing was written and the status was NOT changed (still '.$ticket->status->value.').'];
        }

        $note = DB::transaction(function () use ($ticket, $body, $actorLabel, $tokenLabel, $contentHash, $reason, $resolved): TicketNote {
            $note = $this->createAiNote($ticket, $this->disclosedBody($body, $tokenLabel), NoteType::Reply, $tokenLabel);
            $ticket->forceFill(['responded_at' => $ticket->responded_at ?? now()])->save();
            $summary = 'Direct MCP email sent: '.EmailRedactor::redact($reason).' ['.$resolved->auditDescriptor().']';
            $this->auditDirectExecution('send_email', $ticket, $actorLabel, $contentHash, $summary);

            return $note;
        });

        // Card lA3Go3Sb (r2 diff:6): "NOT sent" only where nothing went (the null return, or
        // the refusal before the Graph call); a throw from the send or from recording it may
        // follow a send that went. See ClientSendOutcome.
        [$outcome, $email] = ClientSendOutcome::attempt(
            fn (): ?Email => $this->email->sendTicketReplyNote($ticket, $note, $resolved->to, $resolved->cc),
            fn (Email $email) => $note->update(['email_id' => $email->id]),
            fn (\Throwable $e, ClientSendOutcome $o) => Log::warning('[MCP] Direct send_email delivery not confirmed after audited note write', [
                'ticket_id' => $ticket->id,
                'outcome' => $o->name,
                'error' => $e->getMessage(),
            ]),
        );

        return array_merge([
            'success' => true,
            'ticket_id' => $ticket->id,
            'ticket_display_id' => $ticket->display_id,
            'note_id' => $note->id,
            'email_id' => $email?->id,
            'message' => 'Email sent.',
        ], $this->statusAfterClientSend($ticket, $status, $outcome, 'send_email', [$resolved->to, ...$resolved->cc]));
    }

    /**
     * Card lA3Go3Sb, client sends (send_email): the required status is applied only after
     * the send returned success. A failed send leaves the status unchanged; a status write
     * that fails after a good send says the email went and the status did not. No retry.
     * $sentTo (the To and CC the email went to) decides the portal notice (portalNoticeFor()).
     *
     * @param  list<string>  $sentTo
     * @return array<string, mixed>
     */
    private function statusAfterClientSend(Ticket $ticket, TicketStatus $status, ClientSendOutcome $outcome, string $verb, array $sentTo): array
    {
        // The status the caller saw when it chose $status (the model is not refreshed by the send).
        $seen = $ticket->status;

        if ($outcome !== ClientSendOutcome::Sent) {
            $current = $ticket->fresh()?->status?->value ?? $seen->value;

            return [
                'email_sent' => $outcome->emailSent(),
                'send_outcome' => strtolower($outcome->name),
                'status_changed' => false,
                'status' => $current,
                'message' => $outcome->faultSentence($current, $status->value),
            ];
        }

        try {
            $applied = DB::transaction(fn (): StatusApplyOutcome => $this->ticketService->applyStatusWithinTransaction(
                $ticket, $status, TechnicianConfig::requiredAiActorUserId(), RequiredTicketStatus::portalNoticeFor($verb, $ticket, $sentTo), $verb, $seen,
            ));
        } catch (\Throwable $e) {
            Log::warning('[MCP] Status write failed after a successful client send', [
                'ticket_id' => $ticket->id,
                'verb' => $verb,
                'exception' => $e::class,
            ]);

            // r2 diff:7: the email, the reply note and the audit row are written; only the
            // status was refused, so this never says that nothing was written.
            return [
                'email_sent' => true,
                'status_changed' => false,
                'status' => $ticket->fresh()?->status?->value,
                'status_error' => ($e instanceof TicketStatusMoveRefused ? $e->getMessage() : 'The status write failed.')
                    .' The email was sent and the reply note was kept; only the status was not changed.',
                'message' => "The email was sent. The status was NOT changed to {$status->value}; set it with set_ticket_status. Nothing was retried.",
            ];
        }

        return [
            'email_sent' => true,
            'status_changed' => $applied->moved(),
            'status' => $ticket->status->value,
            'message' => match ($applied) {
                StatusApplyOutcome::Moved => "Email sent. Status set to {$status->value}.",
                StatusApplyOutcome::Unchanged => "Email sent. Status unchanged ({$status->value}).",
                StatusApplyOutcome::Yielded => RequiredTicketStatus::yieldedSentence('Email sent.', $status, $ticket->status),
            },
        ];
    }

    /** @return array<string, mixed> */
    private function writePublicNote(array $arguments, int $clientId, string $actorLabel, ?string $tokenLabel = null): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $reason = $this->requiredString($arguments, 'reason');
        if ($reason === null) {
            return ['error' => 'reason is required'];
        }

        $body = $this->requiredString($arguments, 'body');
        if ($body === null) {
            return ['error' => 'body is required'];
        }

        $ticket = $this->ticketForClient($arguments['ticket_id'] ?? null, $clientId);
        if (is_array($ticket)) {
            return $ticket;
        }

        // Card lA3Go3Sb: required, refused before any write; note and status commit together.
        $status = RequiredTicketStatus::resolveFor($ticket, $arguments[RequiredTicketStatus::PARAMETER] ?? null, 'write_public_note');
        if (is_array($status)) {
            return $status;
        }

        $contentHash = $this->contentHash('write_public_note', $ticket->id, $body);
        if ($this->alreadyExecuted('write_public_note', $ticket->id, $contentHash)) {
            // Card lA3Go3Sb (r1 diff:5): the note is never posted again to change a status;
            // the requested status alone is applied (same rules) and reported.
            return $this->idempotentResult('write_public_note', $ticket)
                + $this->statusOnReplay($ticket, $status, 'write_public_note');
        }

        if ($this->rateLimited('write_public_note', $ticket->id, $this->cooldownSeconds('mcp_direct_write_public_note_cooldown_seconds', 60))) {
            return ['error' => 'write_public_note rate limit: direct public note already written for this ticket recently. Nothing was written and the status was NOT changed (still '.$ticket->status->value.').'];
        }

        $seen = $ticket->status;
        $applied = null;
        try {
            $note = DB::transaction(function () use ($ticket, $body, $actorLabel, $tokenLabel, $contentHash, $reason, $status, $seen, &$applied): TicketNote {
                $note = $this->createAiNote($ticket, $this->disclosedBody($body, $tokenLabel), NoteType::Note, $tokenLabel);
                $applied = $this->ticketService->applyStatusWithinTransaction($ticket, $status, TechnicianConfig::requiredAiActorUserId(), RequiredTicketStatus::portalNoticeFor('write_public_note'), 'write_public_note', $seen);
                $this->auditDirectExecution('write_public_note', $ticket, $actorLabel, $contentHash, 'Direct MCP public note written: '.$reason);

                return $note;
            });
        } catch (TicketStatusMoveRefused $e) {
            return $this->statusMoveRefusal($e);
        }

        return [
            'success' => true,
            'ticket_id' => $ticket->id,
            'ticket_display_id' => $ticket->display_id,
            'note_id' => $note->id,
            'status' => $ticket->status->value,
            'message' => $applied === StatusApplyOutcome::Yielded
                ? RequiredTicketStatus::yieldedSentence('Public note written.', $status, $ticket->status)
                : 'Public note written.',
        ];
    }

    /** @return array<string, mixed> */
    private function stageTicketAction(string $actionType, array $arguments, int $clientId, string $actorLabel, bool $sendsEmail, ?string $tokenLabel = null): array
    {
        $reason = $this->requiredString($arguments, 'reason');
        if ($reason === null) {
            return ['error' => 'reason is required'];
        }

        $body = $this->requiredString($arguments, 'body');
        if ($body === null) {
            return ['error' => 'body is required'];
        }

        $ticket = $this->ticketForClient($arguments['ticket_id'] ?? null, $clientId);
        if (is_array($ticket)) {
            return $ticket;
        }

        // Card lA3Go3Sb: validated now against the current status and carried in
        // proposed_meta; re-checked against the ticket's status at approval.
        $status = RequiredTicketStatus::resolveFor($ticket, $arguments[RequiredTicketStatus::PARAMETER] ?? null, $actionType);
        if (is_array($status)) {
            return $status;
        }

        $contentHash = $this->contentHash($actionType, $ticket->id, $body);
        $meta = [
            RequiredTicketStatus::META_KEY => $status->value,
            // r4: the status this staging call read. At approval a carried status equal to it
            // is a restatement and yields to any move made since; one that differs is a move.
            RequiredTicketStatus::SEEN_META_KEY => $ticket->status->value,
            'reasons' => [$reason],
            'drafted_by' => $actorLabel,
            // The BARE label too: this run's disclosure is written at APPROVAL time, by
            // which point the token is long out of scope. 'drafted_by' cannot serve — it
            // is the prefixed audit form and resolves no persona. Absent on runs staged
            // before psa-u51h, which degrade to the global actor name (psa-u51h part 2).
            'drafted_by_token' => $tokenLabel,
            'contact_email' => $ticket->contact?->email,
            'contact_name' => $ticket->contact?->fullName,
        ];

        // Reason is agent free text and may name an address — redact, matching the
        // direct path's summary (the descriptor below stays counts-only by design).
        $summary = "MCP staged {$actionType} for ticket #{$ticket->id}: ".EmailRedactor::redact($reason);

        // psa-w4e0: the email-sending staged action accepts proposed To/CC (person_ids
        // or addresses). Resolving here fails fast for the agent (bad person ref, bad
        // syntax, custom address while the staged knob is off — it also subsumes the
        // old "Ticket has no contact email" guard) and records the resolved set for
        // the approval card. Approval re-resolves from the operator's form (gate 3);
        // this preview is prefill + audit, never what actually sends.
        if ($sendsEmail) {
            try {
                $proposed = $this->recipients->resolve(
                    $ticket,
                    (array) ($arguments['to'] ?? []),
                    (array) ($arguments['cc'] ?? []),
                    RecipientContext::Staged,
                    TechnicianConfig::stagedSendsAllowArbitraryRecipients(),
                    TechnicianConfig::directEmailNewRecipients(),
                );
            } catch (RecipientValidationException $e) {
                return ['error' => $e->getMessage()];
            }

            // Same body to a different audience is a new proposal, not a replay (mirrors
            // the direct send_email idempotency key, psa-kt82, and the approval-time
            // grant/audit hash — all three share ResolvedRecipients::hashPayload).
            $contentHash = $this->contentHash($actionType, $ticket->id, $proposed->hashPayload($body));
            $meta['to'] = $proposed->to;
            $meta['cc'] = $proposed->cc;
            $meta['custom_recipients'] = $proposed->custom;
            $summary .= ' ['.$proposed->auditDescriptor().']';
        }

        $run = TechnicianRun::firstOrCreate(
            [
                'ticket_id' => $ticket->id,
                'action_type' => $actionType,
                'content_hash' => $contentHash,
            ],
            [
                'client_id' => $ticket->client_id,
                'state' => TechnicianRunState::AwaitingApproval,
                'proposed_content' => $body,
                'proposed_meta' => $meta,
                'confidence' => null,
                'tokens_used' => 0,
            ],
        );

        if (! $run->wasRecentlyCreated) {
            if ($run->state === TechnicianRunState::AwaitingApproval) {
                // Same body restaged: the held run carries this call's status AND the status
                // the ticket has at this call (r4, bar 4), so a restatement is judged against
                // what this call read, not what the first staging read.
                $message = 'Already staged; awaiting approval.';
                if (RequiredTicketStatus::fromRunMeta($run->proposed_meta) !== $status) {
                    $message = "Already staged; awaiting approval. The status on approval is now {$status->value}.";
                }
                $run->update(['proposed_meta' => array_merge((array) $run->proposed_meta, [
                    RequiredTicketStatus::META_KEY => $status->value,
                    RequiredTicketStatus::SEEN_META_KEY => $ticket->status->value,
                ])]);
                $message .= " The ticket's status as of this call ({$ticket->status->value}) is recorded as the status this was staged against.";

                return [
                    'success' => true,
                    'ticket_id' => $ticket->id,
                    'ticket_display_id' => $ticket->display_id,
                    'run_id' => $run->id,
                    'status_on_approval' => $status->value,
                    'message' => $message,
                ];
            }

            $run->update([
                'state' => TechnicianRunState::AwaitingApproval->value,
                'proposed_content' => $body,
                'proposed_meta' => $meta,
                'confidence' => null,
                'tokens_used' => 0,
            ]);
        }

        // #6306: every sibling is tried; a false return does not stop the sweep.
        TechnicianRun::supersedeEach(TechnicianRun::where('ticket_id', $ticket->id)
            ->where('action_type', $actionType)
            ->where('state', TechnicianRunState::AwaitingApproval->value)
            ->where('id', '!=', $run->id)
            ->get());

        $this->gate->dispatch(
            actionType: $actionType,
            ticketId: $ticket->id,
            clientId: $ticket->client_id,
            contentHash: $contentHash,
            summary: $summary,
            runId: $run->id,
            executor: static function () use ($actionType): void {
                throw new \LogicException("Held-only MCP {$actionType} path must not execute directly.");
            },
            confidence: null,
        );

        return [
            'success' => true,
            'ticket_id' => $ticket->id,
            'ticket_display_id' => $ticket->display_id,
            'run_id' => $run->id,
            'status_on_approval' => $status->value,
            'message' => $status === $ticket->status
                ? "Staged for cockpit approval. {$status->value} restates the ticket's current status: on approval the status is left as it is then, including any move someone else makes meanwhile."
                : "Staged for cockpit approval. On approval the ticket status is set to {$status->value} (re-checked against the ticket's status then).",
        ];
    }

    /**
     * Immediate ticket merge — the staged=false lane of the merge_ticket
     * capability (propose_merge is its staged twin). Only reachable when the
     * token holds the immediate mode grant; the controller's mode gate
     * downgrades every other call to the staged proposal path.
     *
     * @return array<string, mixed>
     */
    private function mergeTicketNow(array $arguments, int $clientId, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $reason = $this->requiredString($arguments, 'reason');
        if ($reason === null) {
            return ['error' => 'reason is required'];
        }

        $primaryId = $this->positiveInteger($arguments['primary_ticket_id'] ?? null);
        $secondaryId = $this->positiveInteger($arguments['secondary_ticket_id'] ?? null);
        if ($primaryId === null || $secondaryId === null) {
            return ['error' => 'primary_ticket_id and secondary_ticket_id are required'];
        }

        $pair = $this->mergePairForClient($primaryId, $secondaryId, $clientId);
        if (isset($pair['error'])) {
            // An exact retry of a merge that already executed fails the pair guard
            // (the secondary now carries parent_ticket_id), so this is the ONLY
            // place an exact retry can be recognised — answer it idempotently here
            // instead of as an error.
            $merged = Ticket::automationVisible()->find($primaryId);
            if ($merged && (int) $merged->client_id === $clientId
                && $this->alreadyExecuted('merge_ticket', $merged->id, $this->contentHash('merge_ticket', $merged->id, "{$secondaryId}:{$reason}"))) {
                return $this->idempotentResult('merge_ticket', $merged);
            }

            return $pair;
        }

        /** @var Ticket $primary */
        $primary = $pair['primary'];
        /** @var Ticket $secondary */
        $secondary = $pair['secondary'];

        $contentHash = $this->contentHash('merge_ticket', $primary->id, "{$secondary->id}:{$reason}");
        // Deliberately NO dedup short-circuit here: reaching this line means the
        // pair guard passed, i.e. the secondary is not currently merged. A 24h
        // audit-hash hit can then only mean the merge was reverted (a technician
        // un-merged in the cockpit), so answering idempotently would report a merge
        // as done while nothing is merged and silently drop the requested action.
        // The still-in-effect retry is caught by the pair-guard branch above.

        if ($this->rateLimited('merge_ticket', $primary->id, $this->cooldownSeconds('mcp_direct_merge_ticket_cooldown_seconds', 300))) {
            return ['error' => 'merge_ticket rate limit: a ticket was already merged into this primary recently'];
        }

        try {
            DB::transaction(function () use ($primary, $secondary, $actorLabel, $contentHash, $reason): void {
                $this->ticketService->mergeTickets($primary, $secondary, TechnicianConfig::requiredAiActorUserId());
                $summary = "Direct MCP ticket merge: #{$secondary->id} into #{$primary->id} — ".EmailRedactor::redact($reason);
                $this->auditDirectExecution('merge_ticket', $primary, $actorLabel, $contentHash, $summary);
            });
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            // Same catch set as mergeAssetNow: TechnicianConfig::requiredAiActorUserId()
            // and the guards TicketService::mergeTickets re-enforces against locked
            // rows throw RuntimeException, which must surface as a tool-level error
            // rather than escaping as a JSON-RPC internal error.
            return ['error' => $e->getMessage()];
        }

        return [
            'success' => true,
            'ticket_id' => $primary->id,
            'ticket_display_id' => $primary->display_id,
            'merged_ticket_id' => $secondary->id,
            'message' => "Ticket #{$secondary->id} merged into #{$primary->id}.",
        ];
    }

    /**
     * Immediate asset merge — the staged=false lane of the merge_asset
     * capability (propose_asset_merge is its staged twin). Pre-checks mirror
     * the proposal path so refusals carry the same copy; mergeAssets
     * re-enforces every guard against locked rows inside its transaction.
     *
     * @return array<string, mixed>
     */
    private function mergeAssetNow(array $arguments, int $clientId, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $reason = $this->requiredString($arguments, 'reason');
        if ($reason === null) {
            return ['error' => 'reason is required'];
        }

        $survivorId = $this->positiveInteger($arguments['survivor_asset_id'] ?? null);
        $duplicateId = $this->positiveInteger($arguments['duplicate_asset_id'] ?? null);
        if ($survivorId === null || $duplicateId === null) {
            return ['error' => 'survivor_asset_id and duplicate_asset_id are required'];
        }
        if ($survivorId === $duplicateId) {
            return ['error' => 'survivor_asset_id and duplicate_asset_id must differ.'];
        }

        $ticketId = $this->positiveInteger($arguments['ticket_id'] ?? null);
        if ($ticketId === null) {
            return ['error' => 'ticket_id is required for asset merges'];
        }
        $ticket = Ticket::automationVisible()->find($ticketId);
        if (! $ticket || (int) $ticket->client_id !== $clientId) {
            return $this->heldTicketRefusal($ticketId, $clientId) ?? ['error' => 'Ticket not found or belongs to a different client'];
        }

        $survivor = Asset::find($survivorId);
        if (! $survivor || (int) $survivor->client_id !== $clientId) {
            return ['error' => 'Survivor asset not found or belongs to a different client'];
        }
        if ($survivor->merged_into_asset_id !== null) {
            return ['error' => "Survivor asset #{$survivor->id} was itself merged away."];
        }

        $duplicate = Asset::withTrashed()->find($duplicateId);
        if (! $duplicate || (int) $duplicate->client_id !== $clientId) {
            return ['error' => 'Duplicate asset not found or belongs to a different client'];
        }
        if ($duplicate->merged_into_asset_id !== null) {
            // An exact retry of a merge that already executed lands here (the
            // duplicate now carries the tombstone) — answer it idempotently.
            if ((int) $duplicate->merged_into_asset_id === $survivor->id
                && $this->alreadyExecuted('merge_asset', $ticket->id, $this->contentHash('merge_asset', $ticket->id, "{$survivor->id}:{$duplicate->id}:{$reason}"))) {
                return $this->idempotentResult('merge_asset', $ticket);
            }

            return ['error' => "Asset #{$duplicate->id} was already merged into asset #{$duplicate->merged_into_asset_id}."];
        }

        $conflicts = $this->assetService->assetMergeIdentityConflicts($survivor, $duplicate);
        if ($conflicts !== []) {
            return ['error' => 'Refusing to merge: both assets carry a differing live external identity ('.implode(', ', array_keys($conflicts)).') — two live agents is two devices, not a duplicate.'];
        }

        if ($this->assetService->assetMergeHasTacticalConflict($survivor, $duplicate)) {
            return ['error' => 'Refusing to merge: both assets have a linked Tactical agent record — two live agents is two devices, not a duplicate.'];
        }

        $survivorLabel = $survivor->hostname ?: $survivor->name;
        $duplicateLabel = $duplicate->hostname ?: $duplicate->name;

        $contentHash = $this->contentHash('merge_asset', $ticket->id, "{$survivor->id}:{$duplicate->id}:{$reason}");
        if ($this->alreadyExecuted('merge_asset', $ticket->id, $contentHash)) {
            return $this->idempotentResult('merge_asset', $ticket);
        }

        if ($this->rateLimited('merge_asset', $ticket->id, $this->cooldownSeconds('mcp_direct_merge_asset_cooldown_seconds', 300))) {
            return ['error' => 'merge_asset rate limit: an asset merge was already executed under this ticket recently'];
        }

        try {
            $mergeSummary = DB::transaction(function () use ($ticket, $survivor, $duplicate, $survivorLabel, $duplicateLabel, $actorLabel, $contentHash, $reason): array {
                $mergeSummary = $this->assetService->mergeAssets($survivor, $duplicate, TechnicianConfig::requiredAiActorUserId());
                $summary = "Direct MCP asset merge: #{$duplicate->id} ({$duplicateLabel}) into #{$survivor->id} ({$survivorLabel}) — ".EmailRedactor::redact($reason);
                $this->auditDirectExecution('merge_asset', $ticket, $actorLabel, $contentHash, $summary);

                return $mergeSummary;
            });
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return ['error' => $e->getMessage()];
        }

        return [
            'success' => true,
            'ticket_id' => $ticket->id,
            'ticket_display_id' => $ticket->display_id,
            'survivor_asset_id' => $survivor->id,
            'duplicate_asset_id' => $duplicate->id,
            'merge_summary' => $mergeSummary,
            'message' => "Asset #{$duplicate->id} ({$duplicateLabel}) merged into #{$survivor->id} ({$survivorLabel}).",
        ];
    }

    /** @return array<string, mixed> */
    private function proposeMerge(array $arguments, int $clientId, string $actorLabel, ?string $tokenLabel = null): array
    {
        $reason = $this->requiredString($arguments, 'reason');
        if ($reason === null) {
            return ['error' => 'reason is required'];
        }

        $primaryId = $this->positiveInteger($arguments['primary_ticket_id'] ?? null);
        $secondaryId = $this->positiveInteger($arguments['secondary_ticket_id'] ?? null);
        if ($primaryId === null || $secondaryId === null) {
            return ['error' => 'primary_ticket_id and secondary_ticket_id are required'];
        }

        $pair = $this->mergePairForClient($primaryId, $secondaryId, $clientId);
        if (isset($pair['error'])) {
            return $pair;
        }

        /** @var Ticket $primary */
        $primary = $pair['primary'];
        /** @var Ticket $secondary */
        $secondary = $pair['secondary'];
        $contentHash = hash('sha256', "propose_merge:{$primary->id}:{$secondary->id}:{$reason}");
        $meta = [
            'primary_ticket_id' => $primary->id,
            'secondary_ticket_id' => $secondary->id,
            'primary_display_id' => $primary->display_id,
            'secondary_display_id' => $secondary->display_id,
            'primary_subject' => $primary->subject,
            'secondary_subject' => $secondary->subject,
            ...DraftedByToken::meta($actorLabel, $tokenLabel),
        ];

        $run = TechnicianRun::firstOrCreate(
            [
                'ticket_id' => $primary->id,
                'action_type' => 'propose_merge',
                'content_hash' => $contentHash,
            ],
            [
                'client_id' => $primary->client_id,
                'state' => TechnicianRunState::AwaitingApproval,
                'proposed_content' => $reason,
                'proposed_meta' => $meta,
                'confidence' => null,
                'tokens_used' => 0,
            ],
        );

        if (! $run->wasRecentlyCreated) {
            if ($run->state === TechnicianRunState::AwaitingApproval) {
                return [
                    'success' => true,
                    'ticket_id' => $primary->id,
                    'ticket_display_id' => $primary->display_id,
                    'run_id' => $run->id,
                    'message' => 'Already proposed merge; awaiting approval.',
                ];
            }

            $run->update([
                'state' => TechnicianRunState::AwaitingApproval->value,
                'proposed_content' => $reason,
                'proposed_meta' => $meta,
                'confidence' => null,
                'tokens_used' => 0,
            ]);
        }

        $this->gate->dispatch(
            actionType: 'propose_merge',
            ticketId: $primary->id,
            clientId: $primary->client_id,
            contentHash: $contentHash,
            summary: "MCP proposed merging ticket #{$secondary->id} into #{$primary->id}: {$reason}",
            runId: $run->id,
            executor: static function (): void {
                throw new \LogicException('Held-only MCP propose_merge path must not execute directly.');
            },
            confidence: null,
        );

        return [
            'success' => true,
            'ticket_id' => $primary->id,
            'ticket_display_id' => $primary->display_id,
            'run_id' => $run->id,
            'message' => 'Merge proposed for cockpit approval.',
        ];
    }

    /**
     * Held asset-merge proposal (#584). Never merges here: approval revalidates
     * the pair and runs AssetService::mergeAssets. Every refusal mergeAssets
     * makes on the pair itself — differing live vendor ids, and a Tactical agent
     * record on BOTH sides — is mirrored at proposal time so an un-approvable
     * pair never reaches the cockpit. technician_runs.ticket_id
     * is NOT NULL, so the proposal anchors to a same-client ticket the work is
     * being done under.
     */
    private function proposeAssetMerge(array $arguments, int $clientId, string $actorLabel, ?string $tokenLabel = null): array
    {
        $reason = $this->requiredString($arguments, 'reason');
        if ($reason === null) {
            return ['error' => 'reason is required'];
        }

        $survivorId = $this->positiveInteger($arguments['survivor_asset_id'] ?? null);
        $duplicateId = $this->positiveInteger($arguments['duplicate_asset_id'] ?? null);
        if ($survivorId === null || $duplicateId === null) {
            return ['error' => 'survivor_asset_id and duplicate_asset_id are required'];
        }
        if ($survivorId === $duplicateId) {
            return ['error' => 'survivor_asset_id and duplicate_asset_id must differ.'];
        }

        $ticketId = $this->positiveInteger($arguments['ticket_id'] ?? null);
        if ($ticketId === null) {
            return ['error' => 'ticket_id is required for staged asset merges'];
        }
        $ticket = Ticket::automationVisible()->find($ticketId);
        if (! $ticket || (int) $ticket->client_id !== $clientId) {
            return $this->heldTicketRefusal($ticketId, $clientId) ?? ['error' => 'Ticket not found or belongs to a different client'];
        }

        $survivor = Asset::find($survivorId);
        if (! $survivor || (int) $survivor->client_id !== $clientId) {
            return ['error' => 'Survivor asset not found or belongs to a different client'];
        }
        if ($survivor->merged_into_asset_id !== null) {
            return ['error' => "Survivor asset #{$survivor->id} was itself merged away."];
        }

        $duplicate = Asset::withTrashed()->find($duplicateId);
        if (! $duplicate || (int) $duplicate->client_id !== $clientId) {
            return ['error' => 'Duplicate asset not found or belongs to a different client'];
        }
        if ($duplicate->merged_into_asset_id !== null) {
            return ['error' => "Asset #{$duplicate->id} was already merged into asset #{$duplicate->merged_into_asset_id}."];
        }

        $conflicts = $this->assetService->assetMergeIdentityConflicts($survivor, $duplicate);
        if ($conflicts !== []) {
            return ['error' => 'Refusing to propose: both assets carry a differing live external identity ('.implode(', ', array_keys($conflicts)).') — two live agents is two devices, not a duplicate.'];
        }

        // mergeAssets throws on this one too; refuse here so the pair never becomes
        // a cockpit card that can only 500 when an operator approves it.
        if ($this->assetService->assetMergeHasTacticalConflict($survivor, $duplicate)) {
            return ['error' => 'Refusing to propose: both assets have a linked Tactical agent record — two live agents is two devices, not a duplicate.'];
        }

        $survivorLabel = $survivor->hostname ?: $survivor->name;
        $duplicateLabel = $duplicate->hostname ?: $duplicate->name;
        $contentHash = hash('sha256', "propose_asset_merge:{$survivor->id}:{$duplicate->id}:{$reason}");
        $meta = [
            'survivor_asset_id' => $survivor->id,
            'duplicate_asset_id' => $duplicate->id,
            'survivor_label' => $survivorLabel,
            'duplicate_label' => $duplicateLabel,
            ...DraftedByToken::meta($actorLabel, $tokenLabel),
        ];

        $run = TechnicianRun::firstOrCreate(
            [
                'ticket_id' => $ticket->id,
                'action_type' => 'propose_asset_merge',
                'content_hash' => $contentHash,
            ],
            [
                'client_id' => $ticket->client_id,
                'state' => TechnicianRunState::AwaitingApproval,
                'proposed_content' => $reason,
                'proposed_meta' => $meta,
                'confidence' => null,
                'tokens_used' => 0,
            ],
        );

        if (! $run->wasRecentlyCreated) {
            if ($run->state === TechnicianRunState::AwaitingApproval) {
                return [
                    'success' => true,
                    'ticket_id' => $ticket->id,
                    'ticket_display_id' => $ticket->display_id,
                    'run_id' => $run->id,
                    'message' => 'Already proposed asset merge; awaiting approval.',
                ];
            }

            $run->update([
                'state' => TechnicianRunState::AwaitingApproval->value,
                'proposed_content' => $reason,
                'proposed_meta' => $meta,
                'confidence' => null,
                'tokens_used' => 0,
            ]);
        }

        $this->gate->dispatch(
            actionType: 'propose_asset_merge',
            ticketId: $ticket->id,
            clientId: $ticket->client_id,
            contentHash: $contentHash,
            summary: "MCP proposed merging asset #{$duplicate->id} ({$duplicateLabel}) into #{$survivor->id} ({$survivorLabel}): {$reason}",
            runId: $run->id,
            executor: static function (): void {
                throw new \LogicException('Held-only MCP propose_asset_merge path must not execute directly.');
            },
            confidence: null,
        );

        return [
            'success' => true,
            'ticket_id' => $ticket->id,
            'ticket_display_id' => $ticket->display_id,
            'run_id' => $run->id,
            'message' => 'Asset merge proposed for cockpit approval.',
        ];
    }

    /**
     * Allow-list for close_ticket / stage_close_ticket (card crRnwaQJ). Returns a refusal naming
     * every key the tool's schema does not declare, or null. Both callers run it before their
     * ticketForClient() lookup and before any write, so a refused call writes nothing. Because
     * ticketForClient() is what links the call to its ticket, the mcp_audit_logs row of a
     * refused call has a null ticket_id column; its arguments still carry ticket_id. Without
     * this check, a misnamed key such as `resolution` was only caught because
     * resolution_summary was then missing, and the refusal named the missing key, never the
     * misnamed one.
     *
     * The accepted set is the McpToolRegistry schema's properties for the same tool name,
     * not a second list here. `staged` is not among them: McpToolModes adds it to the
     * published schema, and McpStaffController::callTool() unsets it before dispatch on both
     * routes here (the stage_close_ticket alias and the stageable close_ticket), as it does
     * client_id and execute_at. The message lists `staged` because the MCP caller may send
     * it. A `staged` key that does reach this method came from a caller that bypassed that
     * boundary, so it is refused like any other key and is then left out of the accepted list.
     *
     * Only key NAMES are echoed, capped in count and length. Values are never read.
     *
     * @param  array<array-key, mixed>  $arguments
     * @return array{error: string}|null
     */
    private function refuseUndeclaredCloseArguments(string $tool, array $arguments): ?array
    {
        $definition = $tool === 'stage_close_ticket'
            ? \App\Support\McpToolRegistry::stageCloseTicketTool()
            : \App\Support\McpToolRegistry::closeTicketTool();
        $declared = array_values(array_filter(
            array_keys((array) ($definition['input_schema']['properties'] ?? [])),
            'is_string',
        ));

        $unknown = [];
        foreach (array_keys($arguments) as $key) {
            if (! in_array((string) $key, $declared, true)) {
                $unknown[] = (string) $key;
            }
        }
        if ($unknown === []) {
            return null;
        }
        sort($unknown);

        $maxNames = 10;
        $maxNameLength = 64;
        $named = array_map(
            static fn (string $key): string => mb_substr($key, 0, $maxNameLength),
            array_slice($unknown, 0, $maxNames),
        );
        $more = count($unknown) - count($named);

        $accepted = in_array('staged', $unknown, true) ? $declared : [...$declared, 'staged'];

        return ['error' => 'Unsupported argument(s): '.implode(', ', $named)
            .($more > 0 ? " (+{$more} more)" : '')
            .". {$tool} accepts only: ".implode(', ', $accepted).'.'];
    }

    /** @return array<string, string>|null */
    private function guardDirectAction(): ?array
    {
        if (TechnicianConfig::killSwitchEngaged()) {
            return ['error' => 'Technician kill-switch engaged; direct client-facing action refused'];
        }

        return null;
    }

    /**
     * link_call_to_ticket / create_ticket_from_call: billable is the caller's
     * explicit billing decision for the call. Checked right after the kill-switch
     * guard, before the reason, the call or the ticket is looked at; a string
     * "true", an integer 1 or null is not a decision.
     *
     * @param  array<array-key, mixed>  $arguments
     * @return array{error: string}|null
     */
    private function refuseMissingCallBillable(array $arguments): ?array
    {
        if (! array_key_exists('billable', $arguments) || ! is_bool($arguments['billable'])) {
            return ['error' => 'billable is required: an explicit boolean (true or false), the billing decision for this call. Nothing was linked.'];
        }

        return null;
    }

    /**
     * The set_call_billable apply (PhoneCallActionService::validatedPayload) refuses a
     * reason longer than 800 characters, measured with mb_strlen on the trimmed reason
     * these verbs pass it. Refused here first, on that same string, so the apply can
     * never refuse on length after the link has run.
     *
     * @return array{error: string}|null
     */
    private function refuseOverlongCallLinkReason(string $reason): ?array
    {
        if (mb_strlen($reason) > self::CALL_LINK_REASON_MAX) {
            return ['error' => 'reason must be at most '.self::CALL_LINK_REASON_MAX.' characters (the set_call_billable reason limit). Nothing was linked.'];
        }

        return null;
    }

    /**
     * Both audit rows written inside the link transaction (the set_call_billable
     * apply's and the verb's own) need the AI actor user. Checked before the link,
     * so an actor missing at the start is refused before anything is written; an
     * actor removed while the request runs can still fail the transaction after
     * prepay has moved, and the transaction then rolls back.
     *
     * @return array{error: string}|null
     */
    private function refuseUnconfiguredAiActor(): ?array
    {
        try {
            TechnicianConfig::requiredAiActorUserId();
        } catch (\RuntimeException $e) {
            return ['error' => $e->getMessage().' Nothing was linked.'];
        }

        return null;
    }

    /**
     * billable=false: the call is linked with is_billable=false, so the native link
     * neither applies its billability default nor takes a prepay debit (a debit
     * would run the low-balance alert and auto top-up for a call the caller has
     * declared non-billable).
     */
    private function holdBackLinkDebit(PhoneCall $call, bool $billable): void
    {
        if (! $billable) {
            $call->is_billable = false;
        }
    }

    /**
     * billable=false, after the link: is_billable is left unset for the
     * set_call_billable apply that follows, so the apply never reads the call as
     * already non-billable. It then always runs PhoneCallService::setBillable(false),
     * whatever is_billable was stored before the link, so the prepay re-evaluation
     * (PrepayService::debitFromPhoneCall) is never skipped as unchanged.
     */
    private function releaseHeldBackBillable(PhoneCall $call, bool $billable): void
    {
        if ($billable) {
            return;
        }

        PhoneCall::whereKey($call->id)->update(['is_billable' => null]);
    }

    /**
     * Apply the billing decision to a call that was just linked, through the same
     * PhoneCallActionService path set_call_billable uses, so prepay is
     * re-evaluated. Runs inside the caller's transaction; returns the refusal
     * text (the caller throws to roll the link back) or null on success.
     */
    private function applyLinkedCallBillable(PhoneCall $call, bool $billable, string $reason, string $actorLabel): ?string
    {
        $result = app(PhoneCallActionService::class)->execute(
            PhoneCallActionService::ACTION_BILLABLE,
            ['phone_call_id' => (int) $call->id, 'billable' => $billable, 'reason' => $reason],
            $actorLabel,
            false,
        );

        if (isset($result['error'])) {
            return rtrim((string) $result['error']).' Nothing was linked.';
        }

        return null;
    }

    private function requiredString(array $arguments, string $key): ?string
    {
        if (! array_key_exists($key, $arguments) || ! is_scalar($arguments[$key])) {
            return null;
        }

        $value = trim((string) $arguments[$key]);

        return $value !== '' ? $value : null;
    }

    private function positiveInteger(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value) && preg_match('/^[1-9][0-9]*$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /** @return Ticket|array<string, string> */
    private function ticketForClient(mixed $ticketIdValue, int|UnlinkedTicketScope $clientId): Ticket|array
    {
        $ticketId = $this->positiveInteger($ticketIdValue);
        if ($ticketId === null) {
            return ['error' => 'ticket_id is required'];
        }

        $ticket = Ticket::with(['contact', 'assets'])->find($ticketId);
        if (! $ticket || ($clientId instanceof UnlinkedTicketScope
            ? $ticket->client_id !== null
            : ($ticket->client_id === null || (int) $ticket->client_id !== $clientId))) {
            return ['error' => 'Ticket not found or belongs to a different client'];
        }
        // G-14: a held intake ticket in THIS scope exists; say so rather than "not found".
        // Checked only after the client scope, so it reveals nothing across clients. This is
        // also L1's containment (diff:6): no MCP tool reads or acts on it until staff verify it.
        if ($ticket->isUnverifiedContactIntake()) {
            return ['error' => 'This ticket is an unverified web-form intake held for staff verification; staff must verify it before any action on it.'];
        }

        TicketToolActivityContext::current()?->validated($ticket);

        return $ticket;
    }

    /**
     * G-14: an existing held intake ticket (in $clientId when one is given) is refused as
     * held, never as "not found". Callers reach this only after the automation-visible
     * lookup or its client scope failed, so an ordinary ticket never takes this path and
     * a held ticket under another client still reads not-found.
     *
     * @return array{error: string}|null
     */
    private function heldTicketRefusal(int $ticketId, ?int $clientId): ?array
    {
        $ticket = $ticketId > 0 ? Ticket::find($ticketId) : null;
        if (! $ticket?->isUnverifiedContactIntake()
            || ($clientId !== null && ($ticket->client_id === null || (int) $ticket->client_id !== $clientId))) {
            return null;
        }

        return ['error' => "Ticket #{$ticket->id} is an unverified web-form intake held for staff verification; staff must verify it before any action on it."];
    }

    /** @return array{primary: Ticket, secondary: Ticket}|array{error: string} */
    private function mergePairForClient(int $primaryId, int $secondaryId, int $clientId): array
    {
        if ($primaryId === $secondaryId) {
            return ['error' => 'Cannot merge a ticket into itself'];
        }

        $primary = Ticket::automationVisible()->find($primaryId);
        $secondary = Ticket::automationVisible()->find($secondaryId);
        if (! $primary || ! $secondary) {
            return $this->heldTicketRefusal($primaryId, $clientId) ?? $this->heldTicketRefusal($secondaryId, $clientId) ?? ['error' => 'Ticket not found'];
        }

        if ((int) $primary->client_id !== $clientId || (int) $secondary->client_id !== $clientId) {
            return ['error' => 'Ticket not found or belongs to a different client'];
        }

        if ($primary->client_id !== $secondary->client_id) {
            return ['error' => 'Cannot merge tickets from different clients'];
        }

        if ($primary->parent_ticket_id || $secondary->parent_ticket_id) {
            return ['error' => 'One of these tickets has already been merged'];
        }

        if ($secondary->childTickets()->exists()) {
            return ['error' => 'Cannot merge a ticket that has merged tickets. Merge those first.'];
        }

        return ['primary' => $primary, 'secondary' => $secondary];
    }

    /** @return array<string, mixed>|null */
    private function validateTicketUpdatePayload(array $arguments): ?array
    {
        $allowed = ['ticket_id', 'subject', 'description', 'priority', 'type', 'category_id', 'contract_id', 'reason'];
        $unexpected = array_values(array_diff(array_keys($arguments), $allowed));
        if ($unexpected !== []) {
            return ['error' => 'update_ticket accepts only subject, description, priority, type, category_id, and contract_id'];
        }

        $validator = Validator::make($arguments, [
            'subject' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'priority' => ['sometimes', 'required', Rule::enum(\App\Enums\TicketPriority::class)],
            'type' => ['sometimes', 'required', Rule::enum(\App\Enums\TicketType::class)],
            // ITIL taxonomy node (so-0ftg) — mirrors the web form's rule: an
            // ACTIVE node only (retired/unknown rejected at the write). Nullable
            // clears it. category_source is stamped by TicketObserver (System on
            // this no-auth-web-user surface), never from tool input.
            'category_id' => ['sometimes', 'nullable', Rule::exists('ticket_categories', 'id')->where('is_active', true)],
            'contract_id' => ['sometimes', 'nullable', 'integer'],
            'reason' => ['sometimes', 'nullable', 'string'],
        ]);

        if ($validator->fails()) {
            // A rejected category_id gets actionable recovery copy (the agent must
            // know it's active-node-only and how to enumerate valid ids), not the
            // opaque validator line. The active-node-only enforcement is unchanged.
            if ($validator->errors()->has('category_id')) {
                return ['error' => self::CATEGORY_ID_RECOVERY_COPY];
            }

            return ['error' => $validator->errors()->first()];
        }

        $validated = $validator->validated();
        unset($validated['reason']);

        return $validated;
    }

    /**
     * Validate an optional create_ticket category_id (so-0ftg, psa-begf3.2):
     * an ACTIVE taxonomy node, else the actionable recovery copy. Returns the
     * int node id, null when none was supplied (or an explicit null → the
     * ticket is created uncategorized), or an ['error' => ...] array to
     * short-circuit the tool call. category_source is stamped by TicketObserver
     * (System on this no-auth surface), never taken from tool input.
     *
     * @return int|array<string, mixed>|null
     */
    private function validateCreateCategoryId(array $arguments): int|array|null
    {
        if (! array_key_exists('category_id', $arguments) || $arguments['category_id'] === null) {
            return null;
        }

        $value = $arguments['category_id'];

        $isActiveNode = is_numeric($value) && TicketCategory::query()
            ->whereKey((int) $value)
            ->where('is_active', true)
            ->exists();

        if (! $isActiveNode) {
            return ['error' => self::CREATE_CATEGORY_ID_RECOVERY_COPY];
        }

        return (int) $value;
    }

    private function ticketStatusFrom(mixed $value): ?\App\Enums\TicketStatus
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return \App\Enums\TicketStatus::tryFrom(trim($value));
    }

    private function confirmClientMatches(Client $client, ?string $typed): bool
    {
        if ($typed === null) {
            return false;
        }

        return strcasecmp(trim($typed), (string) $client->name) === 0;
    }

    private function optionalString(array $arguments, string $key): ?string
    {
        if (! array_key_exists($key, $arguments) || ! is_scalar($arguments[$key])) {
            return null;
        }

        $value = trim((string) $arguments[$key]);

        return $value !== '' ? $value : null;
    }

    private function nullableUserId(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        return $this->positiveInteger($value);
    }

    /** @param array<string, mixed>|string|null $payload */
    private function mutationContentHash(string $actionType, int $ticketId, mixed $payload, ?string $reason = null): string
    {
        return hash('sha256', json_encode([
            'action' => $actionType,
            'ticket_id' => $ticketId,
            'payload' => $payload,
            'reason' => $reason,
        ]));
    }

    /** @param array<string, mixed> $before @param array<string, mixed> $after */
    private function fieldDiff(array $before, array $after): array
    {
        $diff = [];
        foreach ($after as $field => $value) {
            if (($before[$field] ?? null) !== $value) {
                $diff[$field] = ['before' => $before[$field] ?? null, 'after' => $value];
            }
        }

        return $diff;
    }

    /** @param array<string, array{before:mixed, after:mixed}> $diff */
    private function stringifyDiff(array $diff): string
    {
        $parts = [];
        foreach ($diff as $field => $change) {
            $parts[] = $field.': '.json_encode($change['before']).' -> '.json_encode($change['after']);
        }

        return implode('; ', $parts);
    }

    /**
     * $tokenLabel is the BARE McpToken.label of the AUTHENTICATED caller (never
     * anything from $input) — the persona is derived server-side from it, the same
     * trust boundary OperatorBridgeToolExecutor established. It is NOT $actorLabel,
     * which is the prefixed audit form and resolves no persona (psa-u51h).
     */
    private function disclosedBody(string $body, ?string $tokenLabel = null): string
    {
        $disclosed = $this->disclosure->withDisclosure($body, TechnicianConfig::actorNameForTokenLabel($tokenLabel));
        $this->disclosure->assertPresent($disclosed);

        return $disclosed;
    }

    private function createAiNote(Ticket $ticket, string $body, NoteType $type, ?string $tokenLabel = null): TicketNote
    {
        $note = TicketNote::create([
            'ticket_id' => $ticket->id,
            'author_id' => TechnicianConfig::requiredAiActorUserId(),
            'author_name' => TechnicianConfig::actorNameForTokenLabel($tokenLabel),
            'who_type' => WhoType::Agent,
            'ai_authored' => true,
            'body' => $body,
            'body_html' => MarkdownRenderer::render($body),
            'note_type' => $type,
            'is_private' => false,
            'noted_at' => now(),
        ]);

        $ticket->touch();

        return $note;
    }

    private function contentHash(string $actionType, int $ticketId, string $body): string
    {
        return hash('sha256', "{$actionType}:{$ticketId}:{$body}");
    }

    private function alreadyExecuted(string $actionType, int $ticketId, string $contentHash): bool
    {
        return TechnicianActionLog::query()
            ->where('action_type', $actionType)
            ->where('ticket_id', $ticketId)
            ->where('result_status', 'executed')
            ->where('content_hash', $contentHash)
            ->where('created_at', '>=', now()->subHours(self::DIRECT_DEDUP_HOURS))
            ->exists();
    }

    private function alreadyCreatedTicketLog(int $clientId, string $contentHash): ?TechnicianActionLog
    {
        return TechnicianActionLog::query()
            ->where('action_type', 'create_ticket')
            ->where('client_id', $clientId)
            ->where('result_status', 'executed')
            ->where('content_hash', $contentHash)
            ->where('created_at', '>=', now()->subHours(self::DIRECT_DEDUP_HOURS))
            ->latest('id')
            ->first();
    }

    /** @param  array<string, mixed>  $validated */
    private function createClientContentHash(array $validated): string
    {
        return hash('sha256', 'create_client:'.json_encode($validated, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private function duplicateCreateClientRecently(string $contentHash): bool
    {
        return TechnicianActionLog::query()
            ->where('action_type', 'create_client')
            ->where('result_status', 'executed')
            ->where('content_hash', $contentHash)
            ->where('created_at', '>=', now()->subHours(self::DIRECT_DEDUP_HOURS))
            ->exists();
    }

    private function rateLimited(string $actionType, int $ticketId, int $cooldownSeconds): bool
    {
        if ($cooldownSeconds <= 0) {
            return false;
        }

        return TechnicianActionLog::query()
            ->where('action_type', $actionType)
            ->where('ticket_id', $ticketId)
            ->where('result_status', 'executed')
            ->where('created_at', '>=', now()->subSeconds($cooldownSeconds))
            ->exists();
    }

    private function cooldownSeconds(string $settingKey, int $default): int
    {
        $value = Setting::getValue($settingKey, (string) $default);

        return max(0, (int) $value);
    }

    /** @return array<string, mixed> */
    private function idempotentCreateTicketResult(TechnicianActionLog $log, int $clientId, TicketStatus $status): array
    {
        $ticket = $log->ticket_id ? Ticket::withTrashed()->find($log->ticket_id) : null;

        if ($ticket !== null && (int) $ticket->client_id !== $clientId) {
            return [
                'error_code' => 'ticket_moved',
                'error' => 'The previously created ticket is no longer under the requested client.',
            ];
        }

        // Card lA3Go3Sb (r1 diff:5): no second ticket is created to carry a status. The
        // requested status is applied to the earlier ticket as a move from its CURRENT status
        // (same rules) and reported. A replay never reopens a resolved, closed or deleted ticket.
        $notApplied = match (true) {
            $ticket === null || $ticket->trashed() => 'the earlier ticket no longer exists',
            $ticket->status->isTerminal() && $status !== $ticket->status => "the earlier ticket is {$ticket->status->value}, and a create_ticket replay never reopens a ticket",
            default => null,
        };
        $statusBlock = $ticket !== null
            ? $this->statusOnReplay($ticket, $status, 'create_ticket', $notApplied)
            : ['status_changed' => false, 'status_message' => "The status {$status->value} was NOT applied: {$notApplied}."];

        return [
            'success' => true,
            'idempotent' => true,
            'ticket_id' => $ticket?->id ?? $log->ticket_id,
            'ticket_display_id' => $ticket?->display_id,
            'display_id' => $ticket?->display_id,
            'url' => $ticket !== null && ! $ticket->trashed() ? route('tickets.show', $ticket) : null,
            'message' => 'Already created identical create_ticket recently; no new ticket was created.',
        ] + $statusBlock + $this->existingTicketContractBlock($ticket);
    }

    /**
     * Card lA3Go3Sb (r1 diff:5): the required status on an idempotent replay. Nothing
     * client-facing is produced again; the status alone is applied under the same rules as
     * the first call (applyStatusWithinTransaction: locked re-read, permits(), the ticket's
     * own status = no change), unless $notApplied names why it must not be. The block always
     * reports the status in effect after the call, so a replay never drops a status silently.
     * For send_email, $sentTo is the To and CC of the earlier delivered send the replay matched;
     * it decides the portal notice as on the first call (portalNoticeFor()).
     *
     * @param  list<string>  $sentTo
     * @return array{status: ?string, status_changed: bool, status_message: string, status_error?: string}
     */
    private function statusOnReplay(Ticket $ticket, TicketStatus $status, string $verb, ?string $notApplied = null, array $sentTo = []): array
    {
        if ($notApplied !== null) {
            $current = $ticket->fresh()?->status?->value ?? $ticket->status->value;

            return [
                'status' => $current,
                'status_changed' => false,
                'status_message' => "The status {$status->value} was NOT applied: {$notApplied}. The status is still {$current}.",
            ];
        }

        try {
            $applied = DB::transaction(fn (): StatusApplyOutcome => $this->ticketService->applyStatusWithinTransaction(
                $ticket, $status, TechnicianConfig::requiredAiActorUserId(), RequiredTicketStatus::portalNoticeFor($verb, $ticket, $sentTo), $verb,
            ));
        } catch (TicketStatusMoveRefused $e) {
            $current = $ticket->fresh()?->status?->value;

            return [
                'status' => $current,
                'status_changed' => false,
                'status_error' => $e->getMessage(),
                'status_message' => "The status {$status->value} was NOT applied; the status is still {$current}.",
            ];
        }

        return [
            'status' => $ticket->status->value,
            'status_changed' => $applied->moved(),
            'status_message' => match ($applied) {
                StatusApplyOutcome::Moved => "Nothing was sent or written again; the status was set to {$status->value}.",
                StatusApplyOutcome::Unchanged => "Nothing was sent or written again; the status is unchanged ({$status->value}).",
                StatusApplyOutcome::Yielded => RequiredTicketStatus::yieldedSentence('Nothing was sent or written again.', $status, $ticket->status),
            },
        ];
    }

    /**
     * Card lA3Go3Sb (r2 diff:5): the delivery proof for a send_email replay, bound to the
     * send the replay matched: the same ticket, the same canonical body and the same resolved
     * To/CC (the three inputs of the idempotency hash), within the same dedup window.
     *
     * - Body: the note's body must be exactly what disclosedBody() wrote for $body under the
     *   note's OWN author_name (createAiNote stores the persona it disclosed with), so the
     *   replaying token's persona plays no part.
     * - Audience: the note's sent Email row must record exactly the resolved To and the
     *   ordered CC (EmailService::sendTicketReplyNote writes both from the same lists), so a
     *   delivered send of the same body to another audience never satisfies it.
     * - Delivered: only a note carrying the sent email (email_id) counts; a failed send's note
     *   has none and has no Email row to match.
     */
    private function deliveredToSameAudience(Ticket $ticket, string $body, ResolvedRecipients $resolved): bool
    {
        $notes = TicketNote::query()
            ->with('email')
            ->where('ticket_id', $ticket->id)
            ->where('note_type', NoteType::Reply->value)
            ->where('ai_authored', true)
            ->whereNotNull('email_id')
            ->where('created_at', '>=', now()->subHours(self::DIRECT_DEDUP_HOURS))
            ->get();

        foreach ($notes as $note) {
            $email = $note->email;
            if ($email === null || (int) $email->ticket_id !== (int) $ticket->id) {
                continue;
            }
            if ($note->body !== $this->disclosure->withDisclosure($body, (string) $note->author_name)) {
                continue;
            }
            if ($this->recordedAddresses($email->to_recipients) === [$resolved->to]
                && $this->recordedAddresses($email->cc_recipients) === array_values($resolved->cc)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the addresses of an Email recipients column, in order */
    private function recordedAddresses(mixed $recipients): array
    {
        $addresses = [];
        foreach ((array) ($recipients ?? []) as $recipient) {
            $addresses[] = is_array($recipient) ? strtolower(trim((string) ($recipient['address'] ?? ''))) : '';
        }

        return $addresses;
    }

    /** @return array<string, mixed> */
    /**
     * Card lA3Go3Sb: the required status on a verb that creates a ticket. The ticket is born
     * new, so the status is refused unless it is new or an allowed move from new.
     *
     * @return TicketStatus|array<string, mixed>
     */
    private function requiredStatusForNewTicket(array $arguments, string $verb): TicketStatus|array
    {
        $status = RequiredTicketStatus::parse($arguments[RequiredTicketStatus::PARAMETER] ?? null, $verb);
        if (is_array($status)) {
            return $status;
        }

        return RequiredTicketStatus::refuseMove(TicketStatus::New, $status, $verb) ?? $status;
    }

    /** @return array<string, mixed> */
    private function statusMoveRefusal(TicketStatusMoveRefused $e): array
    {
        // Every caller catches this outside its transaction, which rolled back: nothing was written.
        return ['error' => $e->getMessage().' '.RequiredTicketStatus::NOTHING_WRITTEN, 'error_code' => 'status_transition_not_allowed'];
    }

    private function idempotentResult(string $actionType, Ticket $ticket): array
    {
        return [
            'success' => true,
            'idempotent' => true,
            'ticket_id' => $ticket->id,
            'ticket_display_id' => $ticket->display_id,
            'message' => "Already executed identical {$actionType} recently; no new client-facing output was produced.",
        ];
    }

    private function auditDirectExecution(string $actionType, Ticket $ticket, string $actorLabel, string $contentHash, string $summary, ?int $actorId = null): void
    {
        $this->recordActionLog($actionType, $ticket->id, $ticket->client_id, $actorLabel, $contentHash, $summary, $actorId);
    }

    /**
     * Append-only audit for a non-ticket PSA entity mutation (client, person,
     * asset). Mirrors auditDirectExecution but leaves ticket_id null and encodes
     * the entity type/id in the summary, since technician_action_logs has no
     * entity_type/entity_id columns (v1 — see psa-wsje).
     */
    private function auditEntityExecution(string $actionType, string $entityType, ?int $entityId, ?int $clientId, string $actorLabel, string $contentHash, string $summary, ?int $actorId = null): void
    {
        $tag = '['.$entityType.($entityId !== null ? '#'.$entityId : '').'] ';
        $this->recordActionLog($actionType, null, $clientId, $actorLabel, $contentHash, $tag.$summary, $actorId);
    }

    private function recordActionLog(string $actionType, ?int $ticketId, ?int $clientId, string $actorLabel, string $contentHash, string $summary, ?int $actorId): void
    {
        TechnicianActionLog::create([
            'actor_id' => $actorId ?? TechnicianConfig::requiredAiActorUserId(),
            'approver_user_id' => null,
            'actor_label' => $actorLabel,
            'action_type' => $actionType,
            'tier' => TechnicianTier::Approve->value,
            'result_status' => 'executed',
            'ticket_id' => $ticketId,
            'client_id' => $clientId,
            'run_id' => null,
            'content_hash' => $contentHash,
            'summary' => mb_substr($summary, 0, 1000),
            'correlation_id' => (string) Str::uuid(),
        ]);
    }
}
