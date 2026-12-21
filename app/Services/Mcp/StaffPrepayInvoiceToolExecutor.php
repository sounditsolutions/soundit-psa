<?php

namespace App\Services\Mcp;

use App\Enums\ContractStatus;
use App\Enums\TechnicianRunState;
use App\Enums\TechnicianTier;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\McpToken;
use App\Models\Person;
use App\Models\Sku;
use App\Models\TechnicianActionLog;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\PrepayOrderService;
use App\Services\Technician\PromptFence;
use App\Services\Technician\RunClaimLostException;
use App\Services\Technician\TechnicianApprovalResult;
use App\Support\McpConfig;
use App\Support\McpStaffToken;
use App\Support\TechnicianConfig;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A staff verb that proposes ONE prepaid-block invoice for a client contact, held for
 * cockpit approval by an active Admin, then created and pushed to the client's billing
 * backend. The PSA sends no email to the contact; if the push throws or finds the client
 * unmapped, staff get the usual push-failure alert (a throw that leaves pushToBillingBackend,
 * such as the invoice or its client gone between the commit and the push, is alerted by push()
 * here; any other push that leaves the invoice with no backend id is reported as failed in the
 * approval result, with no alert). Same shape as StaffControlDOnboardingToolExecutor:
 *
 * HELD-ONLY. The canonical name has no immediate implementation (execute() refuses it,
 * McpToolModes lists it HELD_ONLY, and the `:immediate` grant is rejected at parse time).
 * Staging writes a TechnicianRun and an audit row only: no invoice, no billing push.
 *
 * TOKEN LANE ONLY. Staged only by an MCP token whose `ai_actor` flag is true (the agent
 * stages, one active Admin approves). The staging token's id is sealed into the encrypted
 * payload; approval re-reads that token and refuses unless it is still live, still an
 * ai_actor and still granted this verb.
 *
 * NO FREE PRICE. The SKU is the contract's own portal_prepay_sku_id, the unit price is
 * Sku::portalPrepayUnitPrice() read at the moment (the portal's own rule), and quantity is
 * a small integer (default 1). No price, amount or SKU argument is accepted.
 *
 * RE-DERIVED AT APPROVAL. Every invoice value on the card (contract, SKU, unit price, total,
 * prepaid minutes, contact email, billing backend, the client, contact, contract and SKU names,
 * and the SKU's taxable flag) is derived again at approval and compared with the value pinned
 * at staging; any difference refuses with nothing created.
 *
 * ONE LIVE PROPOSAL PER CONTRACT. Staging and approval both lock the contract row
 * (duplicateRuns() runs under that lock). Staging names, in a WARNING line on the new card, any
 * other run of this verb for the same client and contract, on any ticket, that is awaiting
 * approval or being approved. Approval, inside its invoice transaction, refuses with nothing
 * created while such a run exists, or while a run of this verb for the same client and contract
 * is Done and was not in done_run_ids, the ids of those runs already Done when this run was
 * staged (written into the payload at staging, read back at approval). A payload whose
 * done_run_ids is missing or not an array also refuses. Run ids are compared, not times.
 * Staging also names, in a separate RECENTLY APPROVED line, the Done runs among those whose
 * updated_at is within RECENT_DONE_WINDOW_MINUTES; that line says approval is not refused for
 * the runs it names, and approval does not read it.
 *
 * ONE APPROVAL, ONE INVOICE. claimForExecution() is the single-use latch; the invoice is
 * created by PrepayOrderService::createPrepayInvoice() in the SAME transaction that moves
 * the run to Done, so a lost claim rolls the invoice back and a Done run can never be
 * approved again. The billing push (PrepayOrderService::pushToBillingBackend, the portal's
 * own path) runs once after that commit and is never retried here.
 */
class StaffPrepayInvoiceToolExecutor
{
    public const TOOL = 'billing_create_prepay_invoice';

    public const STAGED_TOOL = 'billing_stage_prepay_invoice';

    /** Quantity is a count of the contract's prepaid blocks; anything above this is refused. */
    public const MAX_QUANTITY = 10;

    /** How far back, in minutes, staging looks for Done runs to name in the RECENTLY APPROVED line. */
    public const RECENT_DONE_WINDOW_MINUTES = 1440;

    /** ContractActivity action recorded on the invoice this verb creates. */
    public const ACTIVITY_ACTION = 'staff_prepay_invoice';

    private const REASON_MAX = 500;

    /** @var array<string, string> */
    private const STAGED_TO_DIRECT = [
        self::STAGED_TOOL => self::TOOL,
    ];

    /** The ONLY argument keys a call may carry; everything else refuses by name. */
    private const ALLOWED_ARGUMENT_KEYS = ['ticket_id', 'reason', 'contract_id', 'person_id', 'quantity', 'staged'];

    /** Named in the refusal so the caller learns the rule: these are never inputs. */
    private const KNOWN_REFUSED_KEYS = ['price', 'unit_price', 'amount', 'total', 'sku', 'sku_id', 'email', 'to', 'invoice_number', 'notes'];

    /**
     * What the client receives, stated on line 2 of every card, above the approve button. The
     * push this verb reuses (PrepayOrderService::pushToBillingBackend) calls
     * StripeSyncService::pushInvoiceToStripe with its default sendEmail=false, and
     * QboSyncService::pushInvoiceToQbo posts a payload (buildQboInvoice) that sets no email or
     * delivery field. So the PSA sends no email to the contact. If the push throws or finds the
     * client unmapped, staff get the usual push-failure alert (PrepayOrderService::alertPushFailed ->
     * NotificationService::notifyInvoicePushFailed, which queues an email to each active staff
     * user who has that alert on; a throw that leaves pushToBillingBackend is caught in push()
     * here, which calls notifyInvoicePushFailed itself). Any other push that leaves the invoice with no backend id (a
     * QBO response with no Invoice.Id) raises no alert; push() reports it as failed. Neither push
     * payload carries the contact: Stripe gets the client's stripe_customer_id, QBO its
     * qbo_customer_id. (The card itself, contact included, also reaches the operator's
     * awaiting-approval notice when configured, so the contact is not kept only in the invoice note.)
     */
    public const DELIVERY_STATEMENT = 'Whether the client is then emailed by that backend, or by a payment processor attached to it, depends on their own settings, not on this action. The pushed invoice is addressed to the backend\'s own customer record for the client, not to the contact.';

    /** Line 2 of every card: the backend it pushes to and, in the same sentence, that the PSA sends no email. */
    public static function deliverySentence(string $backend): string
    {
        return 'What the client receives: on approval this invoice is pushed to '.$backend.', and the PSA sends no email to the contact; if the push throws an error or finds the client unmapped, staff get the usual push-failure alert, and any other push that leaves the invoice with no billing id is reported as failed with no alert. '.self::DELIVERY_STATEMENT;
    }

    public function __construct(
        private readonly PromptFence $fence,
        private readonly PrepayOrderService $orders,
    ) {}

    /** @return array<int, array<string, mixed>> */
    public static function definitions(): array
    {
        return [self::canonicalTool(), self::stagedTool()];
    }

    /** @return array<int, string> */
    public static function toolNames(): array
    {
        return array_column(self::definitions(), 'name');
    }

    public static function handles(string $toolName): bool
    {
        return in_array($toolName, self::toolNames(), true);
    }

    public static function isStagedActionType(string $actionType): bool
    {
        return array_key_exists($actionType, self::STAGED_TO_DIRECT);
    }

    /** @return array<string, string> */
    public static function stagedToDirectMap(): array
    {
        return self::STAGED_TO_DIRECT;
    }

    /**
     * @param  McpStaffToken|null  $staffToken  The authenticated caller; staging needs an ai_actor token.
     * @return array<string, mixed>
     */
    public function execute(string $name, array $arguments, int $clientId, string $actorLabel, ?McpStaffToken $staffToken = null, ?string $tokenLabel = null): array
    {
        if ($name === self::STAGED_TOOL) {
            return $this->stage($arguments, $clientId, $actorLabel, $staffToken, $tokenLabel);
        }

        if ($name === self::TOOL) {
            $message = self::TOOL.' is held-only: an invoice is never created immediately, whatever mode was granted. Call it with staged=true and a ticket_id for cockpit approval by an active Admin. Nothing was created.';
            $this->audit(self::TOOL, 'rejected', $clientId, null, $this->contentHash($clientId, null, $arguments), $message, $actorLabel);

            return ['error' => $message];
        }

        return ['error' => "Unknown prepay invoice tool: {$name}"];
    }

    /** @return array<string, mixed> */
    private function stage(array $arguments, int $clientId, string $actorLabel, ?McpStaffToken $staffToken, ?string $tokenLabel): array
    {
        $tool = self::STAGED_TOOL;
        $hash = $this->contentHash($clientId, null, $arguments);

        if (! $staffToken instanceof McpStaffToken || $staffToken->id === null || ! $staffToken->aiActor) {
            $this->audit($tool, 'rejected', $clientId, null, $hash, 'staging refused: caller is not an ai_actor token.', $actorLabel);

            return ['error' => self::TOOL.' may be staged only by an MCP token marked ai_actor (the agent stages, one active Admin approves). Nothing was staged.'];
        }

        $unexpected = array_values(array_diff(array_map('strval', array_keys($arguments)), self::ALLOWED_ARGUMENT_KEYS));
        if ($unexpected !== []) {
            $known = array_intersect($unexpected, self::KNOWN_REFUSED_KEYS) !== [];
            $message = 'Unexpected parameter'.(count($unexpected) === 1 ? '' : 's').' refused: '.implode(', ', array_map(fn (string $k) => mb_substr($k, 0, 64), array_slice($unexpected, 0, 10))).'.'
                .($known ? ' The SKU, price and amount come from the contract and its SKU, and the contact is chosen only by person_id; none of these, and no email address, is a caller input.' : '')
                .' Pass contract_id, person_id, ticket_id, reason and optionally quantity. Nothing was staged.';
            $this->audit($tool, 'rejected', $clientId, null, $hash, $message, $actorLabel);

            return ['error' => $message];
        }

        $reason = is_scalar($arguments['reason'] ?? null) ? trim((string) $arguments['reason']) : '';
        if ($reason === '') {
            $this->audit($tool, 'rejected', $clientId, null, $hash, 'reason is required.', $actorLabel);

            return ['error' => 'reason is required. Nothing was staged.'];
        }
        $reason = mb_substr($reason, 0, self::REASON_MAX);

        if (TechnicianConfig::killSwitchEngaged()) {
            $this->audit($tool, 'blocked', $clientId, null, $hash, 'Technician kill-switch engaged; staging refused.', $actorLabel);

            return ['error' => 'Technician kill-switch engaged; nothing was staged.'];
        }

        $quantity = array_key_exists('quantity', $arguments) ? self::positiveInt($arguments['quantity']) : 1;
        if ($quantity === null || $quantity > self::MAX_QUANTITY) {
            $this->audit($tool, 'rejected', $clientId, null, $hash, 'quantity is not an integer from 1 to '.self::MAX_QUANTITY.'.', $actorLabel);

            return ['error' => 'quantity must be an integer from 1 to '.self::MAX_QUANTITY.' (a count of the contract\'s prepaid blocks; default 1). Nothing was staged.'];
        }

        $ticketId = self::positiveInt($arguments['ticket_id'] ?? null);
        $ticket = $ticketId !== null ? Ticket::automationVisible()->find($ticketId) : null;
        if (! $ticket || (int) $ticket->client_id !== $clientId) {
            $this->audit($tool, 'rejected', $clientId, null, $hash, 'ticket_id is required and must belong to this client.', $actorLabel);

            return ['error' => 'ticket_id is required and must belong to this client. Nothing was staged.'];
        }

        $derived = $this->derive($clientId, self::positiveInt($arguments['contract_id'] ?? null), self::positiveInt($arguments['person_id'] ?? null), $quantity);
        if (isset($derived['error'])) {
            $this->audit($tool, 'rejected', $clientId, $ticket, $hash, $derived['error'], $actorLabel);

            return ['error' => $derived['error'].' Nothing was staged.'];
        }
        $pins = $derived['pins'];
        $hash = $this->contentHash($clientId, $ticket->id, $pins);

        // Under the contract's row lock (duplicateRuns()), so two stagings for one contract run one
        // after the other and the second card names the first.
        return DB::transaction(fn (): array => $this->stageLocked($clientId, $ticket, $derived, $hash, $reason, $actorLabel, $staffToken, $tokenLabel));
    }

    /**
     * @param  array{pins: array<string, mixed>, client: Client, contract: Contract, sku: Sku, person: Person}  $derived
     * @return array<string, mixed>
     */
    private function stageLocked(int $clientId, Ticket $ticket, array $derived, string $hash, string $reason, string $actorLabel, McpStaffToken $staffToken, ?string $tokenLabel): array
    {
        $tool = self::STAGED_TOOL;
        $pins = $derived['pins'];
        $duplicates = $this->duplicateRuns($clientId, (int) $pins['contract_id']);
        // Runs for this contract already Done now: approval treats any other Done run as approved after staging.
        $doneRuns = $this->duplicateRuns($clientId, (int) $pins['contract_id'], states: [TechnicianRunState::Done]);
        $doneRunIds = array_map(fn (TechnicianRun $r): int => (int) $r->id, $doneRuns);
        // The Done runs the card names: updated_at is when advanceTo(Done) committed the approval.
        $since = now()->subMinutes(self::RECENT_DONE_WINDOW_MINUTES);
        $recentDone = array_values(array_filter($doneRuns, fn (TechnicianRun $r): bool => $r->updated_at !== null && $r->updated_at->gte($since)));

        $existing = TechnicianRun::query()->where('ticket_id', $ticket->id)->where('action_type', $tool)->where('content_hash', $hash)->first();
        if ($existing !== null) {
            $message = match ($existing->state) {
                TechnicianRunState::AwaitingApproval => 'Already staged; awaiting approval.',
                TechnicianRunState::Executing => 'An approval of this same invoice is in progress; nothing new was staged.',
                TechnicianRunState::Done => 'This same invoice was already approved from run #'.$existing->id.' on this ticket; a run is never approved twice, so nothing was staged.',
                default => null,
            };
            if ($message !== null) {
                return ['success' => $existing->state === TechnicianRunState::AwaitingApproval, 'idempotent' => true, 'run_id' => $existing->id, 'ticket_id' => $ticket->id, 'message' => $message];
            }
        }

        $others = array_values(array_filter($duplicates, fn (TechnicianRun $r): bool => $existing === null || (int) $r->id !== (int) $existing->id));
        $content = $this->card($derived, $others, (int) $ticket->id, $recentDone)."\n".$this->fence->fence('AGENT SUPPLIED REASON', $reason);
        $meta = [
            ...DraftedByToken::meta($actorLabel, $tokenLabel),
            'reasons' => [$reason],
            'direct_tool' => self::TOOL,
            'redacted_params' => ['contract_id' => $pins['contract_id'], 'person_id' => $pins['person_id'], 'quantity' => $pins['quantity']],
            'sensitive_inputs' => [],
            'staged_by_token_id' => (int) $staffToken->id,
            'encrypted_payload' => Crypt::encryptString(json_encode([
                'direct_tool' => self::TOOL, 'client_id' => $clientId, 'ticket_id' => $ticket->id,
                'staged_by_token_id' => (int) $staffToken->id, 'pins' => $pins, 'done_run_ids' => $doneRunIds,
            ], JSON_THROW_ON_ERROR)),
        ];
        $attributes = ['client_id' => $clientId, 'state' => TechnicianRunState::AwaitingApproval->value, 'proposed_content' => $content, 'proposed_meta' => $meta, 'confidence' => null, 'tokens_used' => 0];

        if ($existing !== null) {
            // Denied, withdrawn or superseded: nothing was created under it, so it may be re-armed.
            $existing->update($attributes);
            $run = $existing;
        } else {
            $run = TechnicianRun::create(['ticket_id' => $ticket->id, 'action_type' => $tool, 'content_hash' => $hash] + $attributes);
        }

        $this->audit($tool, 'awaiting_approval', $clientId, $ticket, $hash, "prepay:{$pins['contract_id']}: staged prepaid-block invoice, quantity {$pins['quantity']}, total {$pins['total']}: {$reason}", $actorLabel, $run->id);

        return ['success' => true, 'run_id' => $run->id, 'ticket_id' => $ticket->id, 'ticket_display_id' => $ticket->display_id, 'total' => $pins['total'],
            'message' => 'Staged for cockpit approval by an active Admin. No invoice was created and nothing was pushed to billing.'];
    }

    /**
     * Everything the card shows and the approval re-checks, read from the records now. The
     * pins are scalars only (ids, the SKU, the price, the total, the email, the backend, the
     * names the card shows and the SKU's taxable flag), so staging and approval can compare
     * them exactly.
     *
     * @return array{error: string}|array{pins: array<string, mixed>, client: Client, contract: Contract, sku: Sku, person: Person}
     */
    private function derive(int $clientId, ?int $contractId, ?int $personId, int $quantity): array
    {
        $client = Client::find($clientId);
        if (! $client) {
            return ['error' => 'Client not found.'];
        }
        $contract = $contractId !== null ? Contract::find($contractId) : null;
        if (! $contract || (int) $contract->client_id !== $clientId) {
            return ['error' => 'contract_id is required and must be a contract of this client.'];
        }
        if ($contract->status !== ContractStatus::Active) {
            return ['error' => 'The contract is not active.'];
        }
        if ($contract->portal_prepay_sku_id === null) {
            return ['error' => 'The contract has no prepay SKU (portal_prepay_sku_id is not set).'];
        }
        if ($contract->prepay_as_amount) {
            return ['error' => 'The contract keeps prepay as a dollar amount, not as prepaid blocks, so it has no block to invoice.'];
        }
        $sku = Sku::find($contract->portal_prepay_sku_id);
        if (! $sku || ! $sku->is_active) {
            return ['error' => 'The contract\'s prepay SKU is missing or inactive.'];
        }
        $person = $personId !== null ? Person::find($personId) : null;
        if (! $person || (int) $person->client_id !== $clientId) {
            return ['error' => 'person_id is required and must be a contact of this contract\'s client.'];
        }
        if (! $person->is_active) {
            return ['error' => 'The contact is not active.'];
        }
        $email = trim((string) $person->email);
        if ($email === '') {
            return ['error' => 'The contact has no email address.'];
        }

        // For a client mapped to neither backend, pushToBillingBackend() pushes nothing: it logs
        // and alerts staff, after the invoice exists. So such a client is refused here, at
        // staging and again at approval.
        if (self::backendFor($client) === 'none') {
            return ['error' => 'The client is not mapped to a billing backend (Stripe or QBO), so the invoice could not be pushed.'];
        }

        $unitPrice = round($sku->portalPrepayUnitPrice(now()), 2);

        return ['client' => $client, 'contract' => $contract, 'sku' => $sku, 'person' => $person, 'pins' => [
            'contract_id' => (int) $contract->id,
            'person_id' => (int) $person->id,
            'contact_email' => $email,
            'sku_id' => (int) $sku->id,
            'quantity' => $quantity,
            'unit_price' => number_format($unitPrice, 2, '.', ''),
            'total' => number_format(round($quantity * $unitPrice, 2), 2, '.', ''),
            'prepaid_minutes' => (int) ($quantity * (int) $sku->prepaid_time_minutes),
            'backend' => self::backendFor($client),
            'client_name' => (string) $client->name,
            'person_full_name' => (string) $person->full_name,
            'contract_name' => (string) $contract->name,
            'sku_name' => (string) $sku->name,
            // A bool survives the encrypted JSON payload as a bool, and (string) of it is '1' or ''.
            'sku_taxable' => (bool) $sku->is_taxable,
        ]];
    }

    /** The backend PrepayOrderService::pushToBillingBackend() would choose for this client (Stripe first, then QBO). */
    private static function backendFor(Client $client): string
    {
        return $client->stripe_customer_id ? 'Stripe' : ($client->qbo_customer_id ? 'QBO' : 'none');
    }

    /**
     * Other runs of this verb for this client and contract, on ANY ticket (this one included), in
     * the given states (by default awaiting approval or being approved). The same invoice can be
     * staged on two tickets, or on one ticket with another quantity or contact (the content hash
     * differs), so each would otherwise be a separate approvable card.
     *
     * Locks the contract row first. Call it inside a transaction: staging and approval then run
     * one at a time per contract, so the later one reads what the earlier one wrote.
     *
     * @param  list<TechnicianRunState>|null  $states
     * @param  list<int>  $excludeRunIds
     * @return list<TechnicianRun>
     */
    private function duplicateRuns(int $clientId, int $contractId, array $excludeRunIds = [], ?array $states = null): array
    {
        Contract::withTrashed()->whereKey($contractId)->lockForUpdate()->value('id');

        $states ??= [TechnicianRunState::AwaitingApproval, TechnicianRunState::Executing];

        return TechnicianRun::query()
            ->where('client_id', $clientId)->where('action_type', self::STAGED_TOOL)
            ->whereIn('state', array_map(fn (TechnicianRunState $s): string => $s->value, $states))
            ->when($excludeRunIds !== [], fn ($q) => $q->whereKeyNot($excludeRunIds))
            ->orderBy('id')->get()
            ->filter(fn (TechnicianRun $r): bool => (int) ($r->proposed_meta['redacted_params']['contract_id'] ?? 0) === $contractId)
            ->values()->all();
    }

    /** "run #12 on ticket T-34 (awaiting approval)": how a card or a refusal names another run. */
    private static function describeRun(TechnicianRun $run, ?int $thisTicketId = null): string
    {
        $ticket = (int) $run->ticket_id === $thisTicketId ? 'this ticket' : 'ticket '.(Ticket::find($run->ticket_id)?->display_id ?? '#'.$run->ticket_id);
        $state = match ($run->state) {
            TechnicianRunState::AwaitingApproval => 'awaiting approval',
            TechnicianRunState::Executing => 'claimed by an approval that has not finished',
            default => 'approved after this proposal was staged',
        };

        return 'run #'.$run->id.' on '.$ticket.' ('.$state.')';
    }

    /**
     * @param  list<TechnicianRun>  $runs
     * @return list<TechnicianRun> the runs claimed by an approval (Executing)
     */
    private static function claimedRuns(array $runs): array
    {
        return array_values(array_filter($runs, fn (TechnicianRun $r): bool => $r->state === TechnicianRunState::Executing));
    }

    /**
     * The advice when other runs named include a claimed (Executing) one. Deny is advised only
     * for runs awaiting approval: TechnicianRun::deny() moves only a run still AwaitingApproval
     * (app/Models/TechnicianRun.php:423-429), so a claimed run is named with what holds on every
     * path: it cannot be denied or approved from the queue, and this card cannot be approved
     * while it is claimed.
     *
     * @param  list<TechnicianRun>  $runs  the other runs named, none of them Done
     */
    private static function claimedAdvice(array $runs): string
    {
        $ids = fn (array $rs): string => implode(', ', array_map(fn (TechnicianRun $r): string => 'run #'.$r->id, $rs));
        $claimed = self::claimedRuns($runs);
        $awaiting = array_values(array_filter($runs, fn (TechnicianRun $r): bool => $r->state === TechnicianRunState::AwaitingApproval));
        $one = count($claimed) === 1;

        return ($awaiting === [] ? '' : 'Deny whichever of this card and '.$ids($awaiting).' (awaiting approval) is not wanted. ')
            .($one ? 'The claimed proposal ('.$ids($claimed).') cannot be denied or approved from the queue, and this card cannot be approved while '.$ids($claimed).' is claimed.'
                : 'The claimed proposals ('.$ids($claimed).') cannot be denied or approved from the queue, and this card cannot be approved while any of '.$ids($claimed).' is claimed.');
    }

    /**
     * The approval card: every field approved (bar 2), in plain words. Record text is neutralized.
     *
     * @param  list<TechnicianRun>  $others  other runs for the same contract awaiting approval or being approved (duplicateRuns())
     * @param  list<TechnicianRun>  $recentDone  Done runs for the same contract within RECENT_DONE_WINDOW_MINUTES
     */
    private function card(array $derived, array $others = [], ?int $ticketId = null, array $recentDone = []): string
    {
        $pins = $derived['pins'];
        $n = fn (?string $text): string => $this->fence->neutralizeUntrusted((string) $text);
        $hours = rtrim(rtrim(number_format($pins['prepaid_minutes'] / 60, 2, '.', ''), '0'), '.');
        $backend = $pins['backend'] === 'Stripe' ? 'Stripe (the client\'s Stripe customer)' : 'QuickBooks Online (the client\'s QBO customer)';

        return implode("\n", [
            'Create ONE prepaid-block invoice and push it to billing (one approval makes one invoice).',
            self::deliverySentence($backend),
            ...($others === [] ? [] : ['WARNING (as of staging): another prepaid-block invoice proposal for this contract exists: '.implode('; ', array_map(fn (TechnicianRun $r): string => self::describeRun($r, $ticketId), $others)).'. Approval of this card is refused while another proposal for this contract is awaiting approval or being approved, or once one is approved after this card was staged'.(self::claimedRuns($others) === []
                ? '; deny the one that is not wanted.'
                : '. '.self::claimedAdvice($others))]),
            ...($recentDone === [] ? [] : [self::recentDoneLine($recentDone, $ticketId)]),
            'Client: '.$n($derived['client']->name).' (#'.$derived['client']->id.')',
            'Contact: '.$n($derived['person']->full_name).' (#'.$pins['person_id'].')',
            'Contact email: '.$n($pins['contact_email']).' (on file and checked; not used for delivery: the PSA does not email it and does not push it to billing)',
            'Contract: '.$n($derived['contract']->name).' (#'.$pins['contract_id'].')',
            'SKU: '.$n($derived['sku']->name).' (#'.$pins['sku_id'].', the contract\'s prepay SKU)',
            'Quantity: '.$pins['quantity'].' ('.$hours.' prepaid hours)',
            'Unit price: $'.$pins['unit_price'].' (the portal price in force when staged)',
            'Total: $'.$pins['total'].' before any tax the billing backend adds',
            $pins['sku_taxable'] ? 'Taxable: yes, tax is added by the billing backend' : 'Taxable: no, the line is pushed to the billing backend marked non-taxable',
            'Billing backend: '.$backend,
            'Invoice line text: '.$n($derived['sku']->name).'. The invoice is posted, dated and due on the day it is approved.',
            'Approval reads every invoice value on this card again and refuses, with nothing created, if any changed (including the client, contact, contract and SKU names and the taxable flag). Deny and stage again then. Approval also refuses, with nothing created, while another proposal of this invoice type for this contract is awaiting approval or being approved, or if one was approved after this card was staged.',
        ]);
    }

    /**
     * The RECENTLY APPROVED line: each Done run named with its ticket and its updated_at (UTC).
     * Information only: approval does not read this line.
     *
     * @param  list<TechnicianRun>  $runs
     */
    private static function recentDoneLine(array $runs, ?int $ticketId): string
    {
        $minutes = self::RECENT_DONE_WINDOW_MINUTES;
        $window = $minutes % 60 === 0 ? ($minutes === 60 ? 'hour' : ($minutes / 60).' hours') : $minutes.' minutes';
        $named = implode('; ', array_map(function (TechnicianRun $r) use ($ticketId): string {
            $ticket = (int) $r->ticket_id === $ticketId ? 'this ticket' : 'ticket '.(Ticket::find($r->ticket_id)?->display_id ?? '#'.$r->ticket_id);

            return 'run #'.$r->id.' on '.$ticket.' at '.$r->updated_at->copy()->utc()->format('Y-m-d H:i:s').' UTC';
        }, $runs));
        $one = count($runs) === 1;

        return 'RECENTLY APPROVED (as of staging): '.($one ? 'a prepaid-block invoice for this contract was' : 'prepaid-block invoices for this contract were')
            .' approved in the last '.$window.', from '.$named.'. Approval of this card is not refused for that: if this card is approved, a further invoice is created. Deny this card if '
            .($one ? 'that invoice already covers' : 'those invoices already cover').' what was asked.';
    }

    /**
     * Cockpit approval, the ONLY path to an invoice. Every refusal before the invoice
     * transaction releases the claim and says nothing was created, which is true there.
     */
    public function approveStagedRun(TechnicianRun $run, int $approverId): TechnicianApprovalResult
    {
        // Single-use latch: a second approval, a retry or a concurrent double-approve of the
        // same run finds it no longer awaiting approval and gets already_handled.
        if (! self::isStagedActionType($run->action_type) || ! $run->claimForExecution()) {
            return new TechnicianApprovalResult('already_handled');
        }

        $payload = $this->decryptPayload($run);
        $pins = is_array($payload['pins'] ?? null) ? $payload['pins'] : null;
        $ticket = Ticket::automationVisible()->find((int) ($payload['ticket_id'] ?? 0));
        $clientId = (int) ($payload['client_id'] ?? 0);
        $mismatch = match (true) {
            $payload === null || $pins === null || ($payload['direct_tool'] ?? null) !== self::TOOL => 'its payload could not be read',
            $clientId !== (int) $run->client_id => 'the run is now on another client',
            ! $ticket || (int) $ticket->id !== (int) $run->ticket_id => 'its ticket is gone or is not the run\'s ticket',
            (int) $ticket->client_id !== $clientId => 'its ticket is now on another client',
            default => null,
        };
        if ($mismatch !== null) {
            $run->releaseClaim();

            return new TechnicianApprovalResult('gate_declined', message: "The held proposal could not be read or no longer matches its ticket and client ({$mismatch}). Deny it and stage again. Nothing was created.");
        }

        $hash = (string) $run->content_hash;
        $label = $this->approverLabel($approverId);
        $refuse = function (string $why, string $message) use ($run, $clientId, $ticket, $hash, $label, $approverId): TechnicianApprovalResult {
            $this->audit($run->action_type, 'blocked', $clientId, $ticket, $hash, "prepay: approval refused: {$why}", $label, $run->id, $approverId);
            $run->releaseClaim();

            return new TechnicianApprovalResult('gate_declined', message: $message.' Nothing was created.');
        };

        // done_run_ids: the runs for this contract already Done when this card was staged. Any other
        // Done run was approved after staging. A payload without it cannot tell the two apart.
        $doneAtStaging = is_array($payload['done_run_ids'] ?? null) ? array_map('intval', $payload['done_run_ids']) : null;
        if ($doneAtStaging === null) {
            return $refuse('payload has no done_run_ids.', 'This proposal was staged before approval checked for other proposals for the same contract, so it cannot be checked. Deny it and stage again.');
        }

        $approver = User::find($approverId);
        if (! $approver || ! $approver->is_active || ! $approver->isAdmin()) {
            return $refuse('approver is not an active Admin.', 'A prepaid-block invoice must be approved by an active Admin.');
        }

        $why = $this->tokenLaneRefusal($payload['staged_by_token_id'] ?? null);
        if ($why !== null) {
            return $refuse($why, "This proposal is approved only while its staging token is still a live, granted ai_actor token ({$why}). Deny it.");
        }

        if (TechnicianConfig::killSwitchEngaged()) {
            return $refuse('Technician kill-switch engaged.', 'The Technician kill-switch is engaged.');
        }

        $derived = $this->derive($clientId, self::positiveInt($pins['contract_id'] ?? null), self::positiveInt($pins['person_id'] ?? null), (int) ($pins['quantity'] ?? 0));
        if (isset($derived['error'])) {
            return $refuse($derived['error'], 'This proposal no longer holds: '.$derived['error'].' Deny it and stage again.');
        }
        $drift = [];
        foreach ($derived['pins'] as $key => $value) {
            if (! array_key_exists($key, $pins) || (string) $pins[$key] !== (string) $value) {
                $drift[] = $key;
            }
        }
        if ($drift !== [] || array_diff(array_keys($pins), array_keys($derived['pins'])) !== []) {
            $fields = implode(', ', $drift);

            return $refuse("values changed since staging ({$fields}).", "The values on this card changed since it was staged ({$fields}). Deny this proposal and stage again so the current values are shown and approved on a new card.");
        }

        $invoice = null;
        $duplicates = [];
        try {
            $invoice = $run->getConnection()->transaction(function () use ($run, $derived, $clientId, $ticket, $hash, $label, $approverId, $doneAtStaging, &$duplicates): ?Invoice {
                $pins = $derived['pins'];
                // Under the contract's row lock: a second approval for this contract waits here and
                // then sees this run as Executing or Done.
                $duplicates = $this->duplicateRuns($clientId, (int) $pins['contract_id'], [(int) $run->id, ...$doneAtStaging],
                    [TechnicianRunState::AwaitingApproval, TechnicianRunState::Executing, TechnicianRunState::Done]);
                if ($duplicates !== []) {
                    return null;
                }
                $invoice = $this->orders->createPrepayInvoice($derived['contract'], $derived['sku'], (int) $pins['quantity'], $derived['person'], (float) $pins['unit_price'], staffApproved: true);
                $this->audit($run->action_type, 'executed', $clientId, $ticket, $hash, "prepay:{$pins['contract_id']}: operator-approved prepaid-block invoice {$invoice->invoice_number} created, quantity {$pins['quantity']}, total {$pins['total']}.", $label, $run->id, $approverId);
                // The invoice and Done commit together: a lost claim rolls the invoice back.
                if (! $run->advanceTo(TechnicianRunState::Done)) {
                    throw new RunClaimLostException((int) $run->id);
                }

                return $invoice;
            });
        } catch (RunClaimLostException) {
            Log::warning('[PrepayInvoice] approval rolled back: this request no longer holds the run', ['run_id' => $run->id]);

            return new TechnicianApprovalResult('gate_declined', message: 'Nothing was created: this request no longer holds the run, so the invoice was rolled back. Check the run before acting on it again.');
        } catch (\Throwable $e) {
            Log::error('[PrepayInvoice] invoice creation failed and was rolled back', ['run_id' => $run->id, 'exception' => $e::class]);
            $run->releaseClaim();

            return new TechnicianApprovalResult('gate_declined', message: 'The invoice could not be created ('.class_basename($e).'); the change was rolled back, so nothing was created. The proposal is back in the queue.');
        }

        if ($invoice === null) {
            $named = implode('; ', array_map(fn (TechnicianRun $r): string => self::describeRun($r, (int) $ticket->id), $duplicates));

            $approved = array_filter($duplicates, fn (TechnicianRun $r): bool => $r->state === TechnicianRunState::Done) !== [];

            return $refuse("another proposal for this contract: {$named}.", "Another prepaid-block invoice proposal for this contract exists: {$named}. Approving this one as well could invoice the client twice. ".($approved
                ? 'One of them was approved after this card was staged, so this card is never approved: deny it, and stage again if a further invoice is wanted.'
                : (self::claimedRuns($duplicates) === []
                    ? 'Deny the proposal that is not wanted, then approve the one that is.'
                    : self::claimedAdvice($duplicates))));
        }

        return $this->push($invoice, $derived['pins']['backend'], $run, $clientId, $ticket, $hash, $label, $approverId);
    }

    /**
     * The portal's own push, once, after the invoice and Done committed. Never retried here.
     * pushToBillingBackend() swallows a backend failure (it logs it and alerts staff), so the
     * outcome is read back from the invoice row: a recorded backend id means it was pushed. A
     * throw that leaves pushToBillingBackend (it reads the client before its own try, and
     * fresh() is null once the invoice row is gone) is alerted here, once, the same way.
     */
    private function push(Invoice $invoice, string $backend, TechnicianRun $run, int $clientId, Ticket $ticket, string $hash, string $label, int $approverId): TechnicianApprovalResult
    {
        $number = $invoice->invoice_number;
        $created = "Invoice {$number} was created in the PSA (total \${$invoice->total}).";

        $error = null;
        try {
            $this->orders->pushToBillingBackend($invoice->fresh(), portalOrder: false);
        } catch (\Throwable $e) {
            $error = class_basename($e);
            Log::error('[PrepayInvoice] billing push threw', ['run_id' => $run->id, 'invoice_id' => $invoice->id, 'exception' => $e::class]);
            $this->alertPushThrew($invoice, $backend, $e);
        }
        $fresh = $invoice->fresh();
        $pushed = $backend === 'Stripe' ? $fresh?->stripe_invoice_id !== null : $fresh?->qbo_invoice_id !== null;
        if ($error === null && $pushed) {
            $this->safeAudit($run, 'executed', $clientId, $ticket, $hash, "prepay: invoice {$number} pushed to {$backend}.", $label, $approverId);

            return new TechnicianApprovalResult('executed', message: "{$created} It was pushed to {$backend}. The PSA did not email the contact; whether {$backend} or a payment processor emails the client depends on their own settings.");
        }

        $detail = $error ?? (string) ($backend === 'Stripe' ? $fresh?->stripe_sync_error : $fresh?->qbo_sync_error);
        $this->safeAudit($run, 'error', $clientId, $ticket, $hash, "prepay: invoice {$number} created; push to {$backend} failed".($detail !== '' ? ": {$detail}" : '').'.', $label, $approverId);

        return new TechnicianApprovalResult('executed_with_fault', message: "{$created} The push to {$backend} FAILED".($detail !== '' ? " ({$detail})" : '').". It was not retried. Push invoice {$number} from its invoice page; this proposal is closed and will not create or push another invoice.");
    }

    // ── helpers ─────────────────────────────────────────────────────────────────

    /** The usual push-failure alert (as PrepayOrderService::alertPushFailed sends it); a failure of the alert is logged, never thrown. */
    private function alertPushThrew(Invoice $invoice, string $backend, \Throwable $e): void
    {
        try {
            app(NotificationService::class)->notifyInvoicePushFailed($invoice, $backend, $e->getMessage(), false);
        } catch (\Throwable $alert) {
            Log::warning('[PrepayInvoice] push-failure alert threw', ['invoice_id' => $invoice->id, 'exception' => $alert::class]);
        }
    }

    /** Same rule as StaffControlDOnboardingToolExecutor::tokenLaneRefusal(): null when the staging token may still carry the lane. */
    private function tokenLaneRefusal(mixed $stagerTokenId): ?string
    {
        $tokenId = self::positiveInt($stagerTokenId);
        if ($tokenId === null) {
            return 'the payload names no staging token';
        }
        $token = McpToken::find($tokenId);
        if (! $token) {
            return "staging token #{$tokenId} no longer exists";
        }
        if (! $token->isActive()) {
            return "staging token #{$tokenId} is no longer active";
        }
        if (! $token->ai_actor) {
            return "staging token #{$tokenId} is not an ai_actor token";
        }
        if (! in_array(self::TOOL, McpConfig::grantedTools($token)['tools'] ?? [], true)) {
            return "staging token #{$tokenId} is no longer granted ".self::TOOL;
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function decryptPayload(TechnicianRun $run): ?array
    {
        $ciphertext = $run->proposed_meta['encrypted_payload'] ?? null;
        if (! is_string($ciphertext) || $ciphertext === '') {
            return null;
        }
        try {
            $payload = json_decode(Crypt::decryptString($ciphertext), true);
        } catch (DecryptException) {
            return null;
        }

        return is_array($payload) ? $payload : null;
    }

    private function contentHash(int $clientId, ?int $ticketId, array $params): string
    {
        unset($params['reason'], $params['staged']);
        ksort($params);

        return hash('sha256', json_encode(['tool' => self::STAGED_TOOL, 'client_id' => $clientId, 'ticket_id' => $ticketId, 'params' => $params]));
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && $value !== '' && ctype_digit($value)) {
            return (int) $value > 0 ? (int) $value : null;
        }

        return null;
    }

    private function approverLabel(int $approverId): string
    {
        $user = User::find($approverId);

        return $user?->email ?? $user?->name ?? "approver:{$approverId}";
    }

    /** A failed audit row after the invoice committed is logged (ids and class only) and never thrown. */
    private function safeAudit(TechnicianRun $run, string $status, int $clientId, Ticket $ticket, string $hash, string $summary, string $label, int $approverId): void
    {
        try {
            $this->audit($run->action_type, $status, $clientId, $ticket, $hash, $summary, $label, $run->id, $approverId);
        } catch (\Throwable $e) {
            Log::error('[PrepayInvoice] audit row failed', ['run_id' => $run->id, 'result_status' => $status, 'exception' => $e::class]);
        }
    }

    private function audit(string $actionType, string $status, ?int $clientId, ?Ticket $ticket, string $hash, string $summary, string $actorLabel, ?int $runId = null, ?int $approverId = null): void
    {
        if ($clientId !== null && ! Client::whereKey($clientId)->exists()) {
            $clientId = null;
        }

        TechnicianActionLog::create([
            'actor_id' => TechnicianConfig::aiActorUserId(),
            'approver_user_id' => $approverId,
            'actor_label' => $actorLabel,
            'action_type' => $actionType,
            'tier' => TechnicianTier::Approve->value,
            'result_status' => $status,
            'ticket_id' => $ticket?->id,
            'client_id' => $clientId,
            'run_id' => $runId,
            'content_hash' => $hash,
            'summary' => mb_substr($summary, 0, 1000),
            'correlation_id' => (string) Str::uuid(),
        ]);
    }

    // ── definitions ─────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private static function canonicalTool(): array
    {
        return [
            'name' => self::TOOL,
            'description' => 'Propose ONE prepaid-block invoice for a client contact, to be created and pushed to billing after cockpit approval by an active Admin. HELD-ONLY: never executes immediately, whatever mode was granted; every call needs a ticket_id, and a call without staged=true under a staged grant is staged, never executed. Only an MCP token marked ai_actor may stage it. The SKU is the contract\'s own prepay SKU and the unit price is the portal price in force (promo included); there is no price, amount or SKU argument. Quantity is a count of blocks, 1 to '.self::MAX_QUANTITY.' (default 1). Quantity is capped at '.self::MAX_QUANTITY.'. Refused for a client not mapped to a billing backend (Stripe or QBO), an inactive contract, a contract with no prepay SKU or with dollar-amount prepay, an inactive SKU, or a contact who is inactive, has no email or belongs to another client. On approval the PSA creates the invoice (the same code as a portal purchase) and pushes it once to the client\'s billing backend (Stripe or QBO), addressed to that backend\'s own customer record for the client, not to the contact. The PSA sends no email to the contact; if the push throws an error or finds the client unmapped, staff get the usual push-failure alert, and any other push that leaves the invoice with no billing id is reported as failed with no alert. Whether the backend emails the client depends on its own settings. Approval re-reads every invoice value and refuses if any changed. A card staged while another proposal for the same contract is awaiting approval or being approved names it in a warning; approval refuses, with nothing created, while another proposal for the same client and contract (on any ticket, this one included) is awaiting approval or being approved, or if one was approved after this card was staged. Requires an explicit token grant, reason, kill-switch, and audit.',
            'input_schema' => ['type' => 'object', 'properties' => self::properties(), 'required' => ['contract_id', 'person_id', 'ticket_id', 'reason']],
        ];
    }

    /** @return array<string, mixed> */
    private static function stagedTool(): array
    {
        return [
            'name' => self::STAGED_TOOL,
            'description' => 'Stage a prepaid-block invoice (create and push to billing) for cockpit approval (alias of '.self::TOOL.' with staged=true). Creates no invoice and pushes nothing until an active Admin approves.',
            'input_schema' => ['type' => 'object', 'properties' => self::properties(), 'required' => ['contract_id', 'person_id', 'ticket_id', 'reason']],
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private static function properties(): array
    {
        return [
            'contract_id' => ['type' => 'integer', 'description' => 'The contract to invoice a prepaid block on. Must belong to client_id, be active and have a prepay SKU.'],
            'person_id' => ['type' => 'integer', 'description' => 'The client contact recorded on the PSA invoice note and contract activity (not used for delivery; the billing backend addresses its own customer record for the client). Must belong to client_id, be active and have an email address.'],
            'quantity' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_QUANTITY, 'description' => 'Number of prepaid blocks. Default 1.'],
            'ticket_id' => ['type' => 'integer', 'description' => 'PSA ticket this belongs to. Must belong to client_id; the proposal is held on it for cockpit approval.'],
            'reason' => ['type' => 'string', 'description' => 'Why this invoice is being proposed. Shown to the approver and recorded in the audit log.'],
        ];
    }
}
