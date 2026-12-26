<?php

namespace App\Services\Assistant;

use App\Enums\CallDirection;
use App\Enums\ContractStatus;
use App\Enums\EmailDirection;
use App\Enums\InvoiceStatus;
use App\Enums\NoteType;
use App\Enums\TicketStatus;
use App\Enums\ToolEffect;
use App\Enums\TranscriptionStatus;
use App\Models\Asset;
use App\Models\Attachment;
use App\Models\Client;
use App\Models\Contract;
use App\Models\ContractDocument;
use App\Models\Email;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\License;
use App\Models\Person;
use App\Models\PhoneCall;
use App\Models\PrepayTransaction;
use App\Models\RecurringInvoiceProfile;
use App\Models\RecurringInvoiceProfileLine;
use App\Models\Sku;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\TicketCategory;
use App\Models\TicketNote;
use App\Services\Agent\ProposeCloseTool;
use App\Services\AttachmentService;
use App\Services\BillingService;
use App\Services\Cipp\CippMcpAuthException;
use App\Services\Cipp\CippMcpToolRelay;
use App\Services\Cipp\HandlesCippTools;
use App\Services\Level\LevelClient;
use App\Services\Mcp\DraftedByToken;
use App\Services\Mesh\MeshReadTools;
use App\Services\Ninja\NinjaClient;
use App\Services\Offboarding\DeviceAbsenceVerifier;
use App\Services\Technician\Cockpit\CockpitQuery;
use App\Services\TicketService;
use App\Services\Wiki\HandlesWikiTools;
use App\Services\Wiki\WikiAddFactTool;
use App\Services\Wiki\WikiPageAuthoringTool;
use App\Support\CippConfig;
use App\Support\ErrorSummary;
use App\Support\LevelConfig;
use App\Support\NinjaConfig;
use App\Support\PaginatesTicketLists;
use App\Support\RequiredTicketStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/**
 * Executes tool calls from the AI assistant.
 * All queries scoped to client_id.
 */
class AssistantToolExecutor
{
    use HandlesCippTools;
    use HandlesWikiTools;
    use PaginatesTicketLists;

    /** get_ticket_attachment inline ceiling: bytes returned base64 in a tool result. */
    public const MAX_ATTACHMENT_BYTES = 5 * 1024 * 1024;

    /** get_ticket_attachment decompression-bomb guard: max source pixels before GD decode. */
    public const MAX_IMAGE_PIXELS = 30_000_000;

    private ?Ticket $ticket;

    // Read by HandlesWikiTools; nullable here means global-only wiki scope (spec §6).
    protected ?int $clientId;

    private ?Client $client;

    private ?int $userId;

    // The staff MCP caller's drafter labels (card tY39CHiq): set only by McpStaffController, so a
    // held propose_close records proposed_meta.drafted_by_token; every other caller leaves them null.
    private ?string $actorLabel;

    private ?string $tokenLabel;

    /** The tool being run, for the sentence a failure gives the AI. */
    private string $tool = '';

    public function __construct(?Ticket $ticket = null, ?int $clientId = null, ?int $userId = null, ?string $actorLabel = null, ?string $tokenLabel = null)
    {
        $this->ticket = $ticket;
        $this->clientId = $ticket?->client_id ?? $clientId;
        $this->userId = $userId;
        $this->actorLabel = $actorLabel;
        $this->tokenLabel = $tokenLabel;

        if ($this->clientId) {
            $this->client = $ticket?->client ?? Client::find($this->clientId);
        } else {
            $this->client = null;
        }
    }

    public function execute(string $toolName, array $input): mixed
    {
        $this->tool = $toolName;

        if ($this->ticket?->isUnverifiedContactIntake()) {
            return ['error' => 'Unverified contact intake.'];
        }

        $logInput = $input;
        if ($toolName === 'wiki_add_fact' && array_key_exists('statement', $logInput)) {
            $logInput['statement'] = '[wiki fact statement withheld]';
        }
        if (in_array($toolName, ['wiki_create_page', 'wiki_update_page'], true) && array_key_exists('body_md', $logInput)) {
            $logInput['body_md'] = '[wiki page body withheld]';
        }

        Log::debug('[Assistant] Tool call', [
            'tool' => $toolName,
            'client_id' => $this->clientId,
            'input' => $logInput,
        ]);

        $table = self::dispatchTable();

        if (! array_key_exists($toolName, $table)) {
            return ['error' => "Unknown tool: {$toolName}"];
        }

        [, $handler] = self::entry($toolName, $table[$toolName]);

        $result = $handler($this, $input);
        \App\Services\Mcp\TicketToolActivityContext::current()?->finish($result, read: in_array($toolName, self::readTools(), true));

        return $result;
    }

    /**
     * EVERY tool this executor can dispatch, each registered as a
     * [ToolEffect, handler] PAIR. This table is both the dispatch table and the
     * mutability classification — deliberately one thing, not two.
     *
     * *** DO NOT SPLIT THE EFFECT OUT INTO A SEPARATE LIST. *** That split is
     * the defect this shape exists to prevent, and it recurred four times on
     * psa-uw2o. The last shape kept a WRITE_TOOLS constant beside a match
     * statement and asserted the two agreed; two reviewers independently added a
     * mutating arm next to wiki_create_page without touching the constant, and
     * the ReadOnly Teams bot persisted a real WikiPage row while the guard suite
     * stayed green. A list beside a dispatch table can disagree with it. A list
     * that IS the dispatch table cannot: a tool that is not registered here is
     * not dispatchable at all, and it cannot be registered here without stating
     * whether it reads or writes.
     *
     * What this does NOT enforce: that the stated effect is the TRUE one. A
     * handler that writes can still be registered as Read. That is a deliberate
     * mistyping rather than an omission, and it is only partly covered:
     * TeamsReadOnlyWriteGuardTest pins the six known writers by name (so
     * reclassifying one of THEM fails) and executes every Read-classified tool
     * to catch one that writes on trivial input. A new writer mistyped as Read
     * that needs valid arguments before it mutates would pass both — verified,
     * not assumed. Classify honestly; nothing below will do it for you.
     *
     * Handlers are static closures taking the executor explicitly, so the table
     * can be read for classification (readTools()/writeTools()) without an
     * instance, and so building it resolves no container services.
     *
     * @return array<string, array{0: ToolEffect, 1: callable(self, array<string, mixed>): mixed}>
     */
    private static function dispatchTable(): array
    {
        return [
            // General tools (no client scope required)
            'search_all_tickets' => [ToolEffect::Read, static fn (self $x, array $in) => $x->searchAllTickets($in)],
            'list_my_tickets' => [ToolEffect::Read, static fn (self $x, array $in) => $x->listMyTickets($in)],
            'list_open_tickets' => [ToolEffect::Read, static fn (self $x, array $in) => $x->listOpenTickets($in)],
            'get_ticket_detail' => [ToolEffect::Read, static fn (self $x, array $in) => $x->getTicketDetail($in)],
            // Writes: files a held close proposal against the ticket.
            'propose_close' => [ToolEffect::Write, static fn (self $x, array $in) => $x->proposeClose($in)],
            'get_ticket_calls' => [ToolEffect::Read, static fn (self $x, array $in) => $x->getTicketCalls($in)],
            'get_queue_stats' => [ToolEffect::Read, static fn (self $x, array $in) => $x->getQueueStats()],

            // PSA tools (client-scoped)
            'search_tickets' => [ToolEffect::Read, static fn (self $x, array $in) => $x->searchTickets($in)],
            'get_ticket_notes' => [ToolEffect::Read, static fn (self $x, array $in) => $x->getTicketNotes($in)],
            'get_ticket_attachment' => [ToolEffect::Read, static fn (self $x, array $in) => $x->getTicketAttachment($in)],
            'create_ticket' => [ToolEffect::Write, static fn (self $x, array $in) => $x->createTicket($in)],
            'add_ticket_note' => [ToolEffect::Write, static fn (self $x, array $in) => $x->addTicketNote($in)],
            'get_client' => [ToolEffect::Read, static fn (self $x, array $in) => $x->getClient()],
            'get_person' => [ToolEffect::Read, static fn (self $x, array $in) => $x->getPerson($in)],
            'get_asset' => [ToolEffect::Read, static fn (self $x, array $in) => $x->getAsset($in)],
            'find_clients' => [ToolEffect::Read, static fn (self $x, array $in) => $x->findClients($in)],
            'find_persons' => [ToolEffect::Read, static fn (self $x, array $in) => $x->findPersons($in)],
            'find_assets' => [ToolEffect::Read, static fn (self $x, array $in) => $x->findAssets($in)],
            'verify_device_absent' => [ToolEffect::Read, static fn (self $x, array $in) => $x->verifyDeviceAbsent($in)],
            'list_client_contracts' => [ToolEffect::Read, static fn (self $x, array $in) => $x->listClientContracts($in)],
            'get_contract' => [ToolEffect::Read, static fn (self $x, array $in) => $x->getContract($in)],
            'list_contract_documents' => [ToolEffect::Read, static fn (self $x, array $in) => $x->listContractDocuments($in)],
            'get_contract_document' => [ToolEffect::Read, static fn (self $x, array $in) => $x->getContractDocument($in)],
            'list_prepay_transactions' => [ToolEffect::Read, static fn (self $x, array $in) => $x->listPrepayTransactions($in)],
            'get_sku' => [ToolEffect::Read, static fn (self $x, array $in) => $x->getSku($in)],
            'list_client_licenses' => [ToolEffect::Read, static fn (self $x, array $in) => $x->listClientLicenses($in)],

            // Cross-client staff-class reads (client_id optional filter, never required)
            'list_email_items' => [ToolEffect::Read, static fn (self $x, array $in) => $x->listEmailItems($in)],
            'get_email_item' => [ToolEffect::Read, static fn (self $x, array $in) => $x->getEmailItem($in)],
            'list_phone_calls' => [ToolEffect::Read, static fn (self $x, array $in) => $x->listPhoneCalls($in)],
            'get_phone_call' => [ToolEffect::Read, static fn (self $x, array $in) => $x->getPhoneCall($in)],
            'list_invoices' => [ToolEffect::Read, static fn (self $x, array $in) => $x->listInvoices($in)],
            'get_invoice' => [ToolEffect::Read, static fn (self $x, array $in) => $x->getInvoice($in)],
            'list_recurring_profiles' => [ToolEffect::Read, static fn (self $x, array $in) => $x->listRecurringProfiles($in)],
            'get_recurring_profile' => [ToolEffect::Read, static fn (self $x, array $in) => $x->getRecurringProfile($in)],
            'preview_recurring_invoice' => [ToolEffect::Read, static fn (self $x, array $in) => $x->previewRecurringInvoice($in)],
            'get_staged_action_status' => [ToolEffect::Read, static fn (self $x, array $in) => $x->getStagedActionStatus($in)],
            'list_mislinked_assets' => [ToolEffect::Read, static fn (self $x, array $in) => $x->listMislinkedAssets($in)],

            // NinjaRMM tools
            'ninja_search_devices' => [ToolEffect::Read, static fn (self $x, array $in) => $x->ninjaSearchDevices($in)],
            'ninja_get_device' => [ToolEffect::Read, static fn (self $x, array $in) => $x->ninjaGetDevice($in)],
            'ninja_get_device_volumes' => [ToolEffect::Read, static fn (self $x, array $in) => $x->ninjaGetDeviceSub($in, 'volumes')],
            'ninja_get_device_alerts' => [ToolEffect::Read, static fn (self $x, array $in) => $x->ninjaGetDeviceSub($in, 'alerts')],
            'ninja_get_device_os_patches' => [ToolEffect::Read, static fn (self $x, array $in) => $x->ninjaGetDeviceSub($in, 'os-patches')],
            'ninja_get_device_software' => [ToolEffect::Read, static fn (self $x, array $in) => $x->ninjaGetDeviceSub($in, 'software')],
            'ninja_get_device_processors' => [ToolEffect::Read, static fn (self $x, array $in) => $x->ninjaGetDeviceSub($in, 'processors')],
            'ninja_get_device_disk_drives' => [ToolEffect::Read, static fn (self $x, array $in) => $x->ninjaGetDeviceSub($in, 'disks')],
            'ninja_get_device_network_interfaces' => [ToolEffect::Read, static fn (self $x, array $in) => $x->ninjaGetDeviceSub($in, 'network-interfaces')],
            'ninja_get_device_windows_services' => [ToolEffect::Read, static fn (self $x, array $in) => $x->ninjaGetDeviceSub($in, 'windows-services')],
            'ninja_get_device_last_user' => [ToolEffect::Read, static fn (self $x, array $in) => $x->ninjaGetDeviceSub($in, 'last-logged-on-user')],

            // Level RMM tools
            'level_get_device' => [ToolEffect::Read, static fn (self $x, array $in) => $x->levelGetDevice($in)],

            // Mesh tools
            'mesh_search_email_logs' => [ToolEffect::Read, static fn (self $x, array $in) => $x->meshSearchLogs($in)],
            'mesh_get_email_events' => [ToolEffect::Read, static fn (self $x, array $in) => $x->meshGetEvents($in)],

            // CIPP tools (dispatch + bodies shared via HandlesCippTools)
            'cipp_list_users' => [ToolEffect::Read, static fn (self $x, array $in) => $x->cippQuery('cipp_list_users', $in, 'api/ListUsers')],
            'cipp_list_mailboxes' => [ToolEffect::Read, static fn (self $x, array $in) => $x->cippQuery('cipp_list_mailboxes', $in, 'api/ListMailboxes')],
            'cipp_list_licenses' => [ToolEffect::Read, static fn (self $x, array $in) => $x->cippQuery('cipp_list_licenses', $in, 'api/ListLicenses')],
            'cipp_list_devices' => [ToolEffect::Read, static fn (self $x, array $in) => $x->cippQuery('cipp_list_devices', $in, 'api/ListDevices')],
            'cipp_list_sign_ins' => [ToolEffect::Read, static fn (self $x, array $in) => $x->cippListSignIns($in)],
            'cipp_list_groups' => [ToolEffect::Read, static fn (self $x, array $in) => $x->cippQuery('cipp_list_groups', $in, 'api/ListGroups')],
            'cipp_list_user_groups' => [ToolEffect::Read, static fn (self $x, array $in) => $x->cippQueryWithUser('cipp_list_user_groups', $in, 'api/ListUserGroups')],
            'cipp_list_mailbox_permissions' => [ToolEffect::Read, static fn (self $x, array $in) => $x->cippQueryWithUser('cipp_list_mailbox_permissions', $in, 'api/ListmailboxPermissions')],
            // ListUserMailboxRules, NOT ListMailboxRules: the latter takes no user
            // parameter and returns EVERY mailbox's rules in the tenant (psa-7lgo.1).
            'cipp_list_mailbox_rules' => [ToolEffect::Read, static fn (self $x, array $in) => $x->cippQueryWithUser('cipp_list_mailbox_rules', $in, 'api/ListUserMailboxRules', 'UserID')],
            // Tenant-wide sweep (psa-4k6m). See the twin arm in TriageToolExecutor — this
            // pair is what CippToolDispatchTest exists to keep from drifting apart.
            'cipp_list_tenant_mailbox_rules' => [ToolEffect::Read, static fn (self $x, array $in) => $x->cippQuery('cipp_list_tenant_mailbox_rules', $in, 'api/ListMailboxRules')],
            'cipp_list_defender_state' => [ToolEffect::Read, static fn (self $x, array $in) => $x->cippQuery('cipp_list_defender_state', $in, 'api/ListDefenderState')],
            'cipp_list_conditional_access_policies' => [ToolEffect::Read, static fn (self $x, array $in) => $x->cippQuery('cipp_list_conditional_access_policies', $in, 'api/ListConditionalAccessPolicies')],
            'cipp_list_user_conditional_access' => [ToolEffect::Read, static fn (self $x, array $in) => $x->cippQueryWithUser('cipp_list_user_conditional_access', $in, 'api/ListUserConditionalAccessPolicies')],
            'cipp_list_audit_logs' => [ToolEffect::Read, static fn (self $x, array $in) => $x->cippListAuditLogs($in)],
            'cipp_list_message_trace' => [ToolEffect::Read, static fn (self $x, array $in) => $x->cippListMessageTrace($in)],
            'cipp_list_mail_quarantine' => [ToolEffect::Read, static fn (self $x, array $in) => $x->cippListMailQuarantine($in)],
            'cipp_list_user_mfa_methods' => [ToolEffect::Read, static fn (self $x, array $in) => $x->cippListUserMfaMethods($in)],
            'cipp_list_oauth_apps' => [ToolEffect::Read, static fn (self $x, array $in) => $x->cippListOauthApps($in)],

            // DNS tools (always available, no client scope required)
            'dns_lookup' => [ToolEffect::Read, static fn (self $x, array $in) => \App\Services\Dns\DnsToolkit::lookup($in['hostname'] ?? '', $in['type'] ?? '')],
            'dns_email_health' => [ToolEffect::Read, static fn (self $x, array $in) => \App\Services\Dns\DnsToolkit::emailHealth($in['domain'] ?? '')],

            // Wiki retrieval tools (§6; null clientId → global-only, not an error)
            'wiki_list_pages' => [ToolEffect::Read, static fn (self $x, array $in) => $x->wikiListPages()],
            'wiki_search' => [ToolEffect::Read, static fn (self $x, array $in) => $x->wikiSearch($in)],
            'wiki_get_page' => [ToolEffect::Read, static fn (self $x, array $in) => $x->wikiGetPage($in)],

            // Wiki authoring. NO definition set offers these, so they never appear
            // in a published schema — but dispatch is BY NAME, which is exactly how
            // they stayed reachable from a surface that had filtered the schema.
            'wiki_add_fact' => [ToolEffect::Write, static fn (self $x, array $in) => app(WikiAddFactTool::class)->execute($in, $x->clientId, $x->userId)],
            'wiki_create_page' => [ToolEffect::Write, static fn (self $x, array $in) => app(WikiPageAuthoringTool::class)->create($in, $x->clientId, $x->userId)],
            'wiki_update_page' => [ToolEffect::Write, static fn (self $x, array $in) => app(WikiPageAuthoringTool::class)->update($in, $x->clientId, $x->userId)],
        ];
    }

    /**
     * Tool names this executor can dispatch that MUTATE state.
     *
     * Derived from the dispatch table, never declared alongside it. A guard that
     * filters this executor must source from here — it is the layer that
     * actually executes (psa-uw2o.10).
     *
     * @return list<string>
     */
    public static function writeTools(): array
    {
        return self::toolsWithEffect(ToolEffect::Write);
    }

    /**
     * Tool names this executor can dispatch that only READ.
     *
     * This is the ALLOWLIST a read-only surface should filter on. Allowlisting
     * reads rather than denylisting writes is what makes the boundary
     * fail-closed: an unrecognised or unclassified name is refused by default,
     * so no future tool can be reachable merely by going unnamed.
     *
     * @return list<string>
     */
    public static function readTools(): array
    {
        return self::toolsWithEffect(ToolEffect::Read);
    }

    /** @return list<string> */
    private static function toolsWithEffect(ToolEffect $effect): array
    {
        $names = [];

        foreach (self::dispatchTable() as $name => $entry) {
            if (self::entry($name, $entry)[0] === $effect) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Validate one dispatch-table registration. Both doors — execution and
     * classification — read entries through here, so a malformed registration
     * fails loudly at whichever it reaches first rather than being silently
     * treated as unclassified (which, on a read-only surface, would mean
     * "allowed").
     *
     * @return array{0: ToolEffect, 1: callable(self, array<string, mixed>): mixed}
     */
    private static function entry(string $name, mixed $entry): array
    {
        $effect = is_array($entry) ? ($entry[0] ?? null) : null;
        $handler = is_array($entry) ? ($entry[1] ?? null) : null;

        if (! $effect instanceof ToolEffect || ! is_callable($handler)) {
            throw new \LogicException(
                "Assistant tool '{$name}' is registered without a [ToolEffect, handler] pair. ".
                'Every dispatchable tool must declare whether it reads or writes.'
            );
        }

        return [$effect, $handler];
    }

    // ── General Tools (no client scope) ──

    private function ticketQuery()
    {
        // No active-client fence. The staff queue tools mirror the web ticket
        // list (TicketService::getTicketList) and honour their own published
        // descriptions ("all tickets in the PSA (not scoped to any client)").
        // A whereHas('client', active()) EXISTS clause silently dropped exactly
        // the rows the queue most needs to surface — client_id IS NULL (the
        // UNRESOLVED-INTAKE tickets), plus tickets at inactive or soft-deleted
        // clients — a rule-3 false-clear that made "what's unhandled?" answer
        // with a confident under-count (psa-6usr). Staff already see every
        // ticket on the web dashboard, so removing it widens no access boundary;
        // the real client-lock lives on the portal executor, which is untouched.
        // A held form ticket (diff:6) is AI context, so no queue tool lists it until verified.
        // By-id reads that miss go through heldTicketRefusal() below (G-14).
        return Ticket::query()->automationVisible();
    }

    /**
     * G-14: an existing held intake ticket is refused as held, never as "not found". Reached
     * only after the automation-visible lookup missed, so an ordinary ticket never takes
     * this path. When $scoped and this executor has a client context, a held ticket under
     * another client still reads exactly like an unknown id.
     *
     * @return array{error: string}|null
     */
    private function heldTicketRefusal(mixed $ticketId, bool $scoped = true): ?array
    {
        $id = is_int($ticketId) || (is_string($ticketId) && ctype_digit($ticketId)) ? (int) $ticketId : 0;
        $ticket = $id > 0 ? Ticket::find($id) : null;
        if (! $ticket?->isUnverifiedContactIntake()
            || ($scoped && $this->clientId && (int) $ticket->client_id !== (int) $this->clientId)) {
            return null;
        }

        return ['error' => 'Unverified contact intake.'];
    }

    private function priorityOrderSql(): string
    {
        return "CASE priority WHEN 'p1' THEN 1 WHEN 'p2' THEN 2 WHEN 'p3' THEN 3 WHEN 'p4' THEN 4 ELSE 5 END";
    }

    private function searchAllTickets(array $input): array
    {
        $query = $input['query'] ?? '';

        $builder = $this->ticketQuery()
            ->with(['client', 'assignee'])
            ->search($query)
            ->when($input['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('created_at');

        return $this->paginatedTicketList(
            $builder,
            $input,
            ['id', 'subject', 'status', 'priority', 'client_id', 'assignee_id', 'created_at'],
            fn (Ticket $t) => [
                'id' => $t->id,
                'display_id' => $t->display_id,
                'subject' => $t->subject,
                'status' => $t->status->value,
                'priority' => $t->priority->value,
                'client' => $t->client?->name,
                'assignee' => $t->assignee?->name,
                'created_at' => $t->created_at?->toDateTimeString(),
                'age' => $t->created_at?->diffForHumans(),
            ],
        );
    }

    private function listMyTickets(array $input): array
    {
        if (! $this->userId) {
            return ['error' => 'No user context'];
        }

        $openStatuses = ['new', 'in_progress', 'pending_client', 'pending_third_party'];

        $builder = $this->ticketQuery()
            ->with(['client'])
            ->where('assignee_id', $this->userId)
            ->when(
                $input['status'] ?? null,
                fn ($q, $s) => $q->where('status', $s),
                fn ($q) => $q->whereIn('status', $openStatuses)
            )
            ->orderByRaw($this->priorityOrderSql())
            ->orderBy('created_at');

        return $this->paginatedTicketList(
            $builder,
            $input,
            ['id', 'subject', 'status', 'priority', 'client_id', 'source', 'created_at'],
            fn (Ticket $t) => [
                'id' => $t->id,
                'display_id' => $t->display_id,
                'subject' => $t->subject,
                'status' => $t->status->value,
                'priority' => $t->priority->value,
                'client' => $t->client?->name,
                'source' => $t->source?->value,
                'created_at' => $t->created_at?->toDateTimeString(),
                'age' => $t->created_at?->diffForHumans(),
            ],
        );
    }

    private function listOpenTickets(array $input): array
    {
        $openStatuses = ['new', 'in_progress', 'pending_client', 'pending_third_party'];

        $query = $this->ticketQuery()->with(['client', 'assignee'])->whereIn('status', $openStatuses);

        if ($input['assignee'] ?? null) {
            $query->whereHas('assignee', fn ($q) => $q->where('name', 'like', '%'.$input['assignee'].'%'));
        }

        if ($input['priority'] ?? null) {
            $query->where('priority', $input['priority']);
        }

        if ($input['source'] ?? null) {
            $query->where('source', $input['source']);
        }

        if ($input['exclude_alerts'] ?? false) {
            $query->where('source', '!=', 'alert');
        }

        // updated_since turns this into a recently-modified feed — the scalable
        // way to catch new client replies landing on EXISTING open tickets
        // (psa-1f35 / triage req 148). When set, order by most-recent touch first
        // rather than the priority-then-age queue order.
        $recentlyModified = false;
        if (($updatedSince = trim((string) ($input['updated_since'] ?? ''))) !== '') {
            try {
                $query->where('updated_at', '>=', \Carbon\Carbon::parse($updatedSince));
            } catch (\Throwable) {
                return ['error' => 'updated_since must be a valid ISO-8601 timestamp'];
            }
            $recentlyModified = true;
        }

        if ($recentlyModified) {
            $query->orderByDesc('updated_at');
        } else {
            $query->orderByRaw($this->priorityOrderSql())->orderBy('created_at');
        }

        return $this->paginatedTicketList(
            $query,
            $input,
            ['id', 'subject', 'status', 'priority', 'client_id', 'assignee_id', 'source', 'created_at', 'updated_at'],
            fn (Ticket $t) => [
                'id' => $t->id,
                'display_id' => $t->display_id,
                'subject' => $t->subject,
                'status' => $t->status->value,
                'priority' => $t->priority->value,
                'client' => $t->client?->name,
                'assignee' => $t->assignee?->name,
                'source' => $t->source?->value,
                'created_at' => $t->created_at?->toDateTimeString(),
                'updated_at' => $t->updated_at?->toDateTimeString(),
                'age' => $t->created_at?->diffForHumans(),
            ],
        );
    }

    private function getTicketDetail(array $input): array
    {
        $ticketId = $input['ticket_id'] ?? null;
        if (! $ticketId) {
            return ['error' => 'ticket_id is required'];
        }

        $expand = self::requestedExpand($input, ['assets']);
        if (isset($expand['error'])) {
            return $expand;
        }

        // categoryNode.parent.parent: the taxonomy tree is depth <= 3, so this
        // loads the whole ancestor chain pathString() walks in one pass.
        $ticketQuery = Ticket::automationVisible()->with(['client:id,name,stage', 'assignee:id,name', 'contact', 'categoryNode.parent.parent', 'assets']);

        // Two branches, and NEITHER is getAsset/getPerson parity — those refuse
        // outright on a null client, which this read cannot do: the unscoped
        // executor is the staff board (generalTools, McpStaffController injects
        // no client_id), and it is the only place a client_id IS NULL
        // UNRESOLVED-INTAKE ticket is reachable at all (psa-6usr). So:
        //   scoped   — the ticket must belong to the client context, and an
        //              out-of-scope id is not-found, never a partial read.
        //   unscoped — the ticket text stays readable, but the psa-823 payload
        //              does NOT: the linked devices (hostname/type, plus
        //              serial/os/last_user under expand) and every client/
        //              contact name — the related stubs AND the top-level
        //              client/contact scalars, which carry those same two
        //              names — are withheld below, because a bare id here is the
        //              one path where a caller names a record it was never
        //              scoped to, and that payload would hand it another
        //              client's fleet. find_assets is the staff route to device
        //              data — it is client_id-optional by design and already
        //              publishes those columns cross-client.
        $scoped = (bool) $this->clientId;

        if ($scoped) {
            $ticketQuery->where('client_id', $this->clientId);
        }

        if (! $scoped && in_array('assets', $expand, true)) {
            return ['error' => 'expand: ["assets"] needs a client-scoped read of this ticket — linked-device detail (serial, os, last_user) is client-fenced. Read the ticket from its client context, or use find_assets (client_id optional) for device data.'];
        }

        $ticket = $ticketQuery->find($ticketId);
        if (! $ticket) {
            // Existence is never confirmed: out-of-scope reads exactly like unknown.
            return $this->heldTicketRefusal($ticketId) ?? ['error' => 'Ticket not found'];
        }

        \App\Services\Mcp\TicketToolActivityContext::current()?->validated($ticket);

        $notes = TicketNote::automationVisible()->where('ticket_id', $ticketId)
            ->with('attachments')
            ->orderByDesc('noted_at')
            ->limit(10)
            ->get();

        $calls = PhoneCall::where('ticket_id', $ticketId)
            ->orderBy('started_at')
            ->limit(20)
            ->get();

        // Last-activity: the most recent MEANINGFUL touch — last reply to the
        // client, last note, or last call. Deliberately NOT updated_at, which
        // an AI/system write bumps to "now" and would mask staleness (psa-m7re).
        // The close decision hinges on "when did anyone last actually touch this".
        // Calls use a direct max — the display collection is ASC-limited to 20,
        // so on a >20-call ticket its max would miss the latest call.
        $lastActivityAt = collect([
            $ticket->responded_at,
            $notes->max('noted_at'),
            PhoneCall::where('ticket_id', $ticketId)->max('started_at'),
        ])->filter()->map(fn ($t) => $t instanceof \Carbon\CarbonInterface ? $t : \Illuminate\Support\Carbon::parse($t))->max() ?? $ticket->created_at;

        $out = [
            'id' => $ticket->id,
            'display_id' => $ticket->display_id,
            'subject' => $ticket->subject,
            'description' => $ticket->description ? mb_substr(strip_tags($ticket->description), 0, 2000) : null,
            'status' => $ticket->status->value,
            'priority' => $ticket->priority->value,
            'client' => $ticket->client?->name,
            'contact' => $ticket->contact?->fullName,
            'assignee' => $ticket->assignee?->name,
            'source' => $ticket->source?->value,
            'type' => $ticket->type?->value,
            'created_at' => $ticket->created_at?->toDateTimeString(),
            'responded_at' => $ticket->responded_at?->toDateTimeString(),
            'last_activity_at' => $lastActivityAt?->toDateTimeString(),
            'resolved_at' => $ticket->resolved_at?->toDateTimeString(),
            'resolution' => $ticket->resolution,
            // psa-823 (T-22797): the ticket's linked assets, flat — a ticket
            // read must show the devices in play without a second call. EVERY
            // linked asset appears, deactivated ones included (the link itself
            // is the relevance signal; is_active flags them). Retired/
            // soft-deleted assets stay out via the model's SoftDeletes scope.
            'assets' => $ticket->assets->map(fn (Asset $a) => self::assetStubRow($a) + [
                'is_primary' => (bool) $a->pivot->is_primary,
            ])->values()->toArray(),
            // One shallow layer of id+name stubs so a read orients the caller
            // without guessing ids from names (psa-823 part 2). Stubs only —
            // full records are a follow-up get_* call or an expand opt-in.
            // Deliberately NO invoice/billing stubs on ticket reads.
            'related' => [
                'client' => $ticket->client ? ['id' => $ticket->client->id, 'name' => $ticket->client->name] : null,
                'contact' => $ticket->contact ? ['id' => $ticket->contact->id, 'name' => $ticket->contact->fullName] : null,
                'assignee' => $ticket->assignee ? ['id' => $ticket->assignee->id, 'name' => $ticket->assignee->name] : null,
            ],
            // xjROXtak: the ticket's contact (email/notes/is_active), so a reply
            // is not written blind to the contact's notes. Fenced to this
            // client, as get_person is: built only when the contact's client_id
            // equals the scoped client (integer compare; a null on either side
            // gives null), because a ticket's contact_id can name another
            // client's person. null (not an empty object) when the ticket has no
            // contact, the contact is soft-deleted, or it is not this client's.
            // Its own key because the top-level `contact` is the name scalar,
            // which stays. Withheld below on the unscoped staff read.
            'contact_detail' => ($c = $ticket->contact) && $c->client_id !== null && $this->clientId !== null
                && (int) $c->client_id === (int) $this->clientId ? [
                    'id' => $c->id,
                    'name' => $c->fullName,
                    'email' => $c->email,
                    'notes' => $c->notes,
                    'is_active' => (bool) $c->is_active,
                ] : null,
            'applicable_sop' => $this->applicableSopBlock($ticket),
            // Ticket-level attachments only; note-level ones ride on their note
            // below, preserving which message each file arrived with.
            'attachments' => $this->attachmentRefs($ticket->attachments),
            'recent_notes' => $notes->map(fn (TicketNote $n) => [
                'type' => $n->note_type?->value,
                'author' => $n->author?->name ?? $n->author_name ?? 'System',
                'body' => mb_substr(strip_tags($n->body ?? ''), 0, 2000),
                'date' => $n->noted_at?->toDateTimeString(),
                'attachments' => $this->attachmentRefs($n->attachments),
            ])->toArray(),
            // Compact call summary; full transcripts via get_ticket_calls.
            'calls' => $calls->map(fn (PhoneCall $c) => [
                'id' => $c->id,
                'direction' => $c->direction?->value,
                'status' => $c->status?->value,
                'date' => $c->started_at?->toDateTimeString(),
                'duration_seconds' => $c->duration,
                'billable_minutes' => $c->billable_minutes,
                'billed_minutes' => $c->billedSeconds() === null ? null : $c->billedSeconds() / 60,
                'is_billable' => $c->is_billable,
                'charge_classification' => $c->charge_classification?->value,
                'sentiment_score' => $c->sentiment_score,
                'summary' => $c->call_summary
                    ? mb_substr($c->call_summary, 0, 500)
                    : ($c->transcription_summary ? mb_substr($c->transcription_summary, 0, 500) : null),
                'has_transcript' => $c->isTranscribed() && ($c->cleaned_transcript || $c->transcription),
            ])->toArray(),
        ];

        // KKaM3bWS: every linked id, null = not mapped. CLIENT-SCOPED ONLY —
        // whether bare ids may cross the unscoped staff read is a boundary
        // question put to Jeeves on the card, not decided here.
        if ($scoped) {
            $out['linked_ids'] = LinkedIds::forTicket($ticket);
        }

        if (in_array('assets', $expand, true)) {
            $out['expanded']['assets'] = $ticket->assets->map(fn (Asset $a) => self::assetDetailRow($a) + [
                'is_primary' => (bool) $a->pivot->is_primary,
            ])->values()->toArray();
        }

        if (! $scoped) {
            // Withheld, and it says so: an empty assets array would read as
            // "this ticket has no devices" and a missing related block as "no
            // client on file" — the T-22797 false clear, on the fenced side.
            // The top-level client/contact scalars go with the stubs: they hold
            // the SAME two names, so dropping only the related block would keep
            // disclosing the foreign client while the marker claims otherwise.
            unset($out['assets'], $out['related'], $out['client'], $out['contact'], $out['contact_detail']);
            $out['client_scoped_detail'] = 'withheld — the client and contact names, the contact_detail object, the linked devices, the related-record stubs, and the linked_ids block are returned only on a client-scoped read of this ticket; use find_assets for device data on this surface';
        }

        // nQGaatw6 (Charlie 2026-10-13): the no_category gap inside
        // applicable_sop is easy to miss, so an uncategorized ticket also
        // carries it as a top-level warning. Present only when it applies.
        // An unlinked ticket (client_id IS NULL, reachable only on the unscoped
        // read) gets the bare marker: update_ticket refuses it until it is
        // linked to a client, so the remedy clause would be false there.
        if ($ticket->category_id === null) {
            $out['warnings'] = [$ticket->client_id === null ? self::NO_CATEGORY_WARNING_UNLINKED : self::NO_CATEGORY_WARNING];
        }

        return $out;
    }

    /**
     * Top-level get_ticket_detail warning for a ticket with no taxonomy category (nQGaatw6).
     * The remedy is conditional because this read is also served where update_ticket and
     * list_ticket_categories are not offered: the in-app assistant (AssistantToolDefinitions),
     * the Teams read-only surface, and MCP staff tokens without the grant. Served only for a
     * ticket linked to a client; an unlinked one gets NO_CATEGORY_WARNING_UNLINKED.
     */
    public const NO_CATEGORY_WARNING = 'no_category: no taxonomy category is assigned to this ticket; if update_ticket and list_ticket_categories are available to you, call list_ticket_categories without include_inactive and set category_id via update_ticket to one of the active node ids it returns';

    /**
     * The same warning for a ticket with no client (client_id IS NULL). The remedy clause is
     * dropped: update_ticket is not in UnlinkedTicketScope::admits(), so McpStaffController
     * refuses it on an unlinked ticket whatever grants the token holds.
     */
    public const NO_CATEGORY_WARNING_UNLINKED = 'no_category: no taxonomy category is assigned to this ticket';

    /**
     * The applicable_sop block (so-0ftg Part 3, psa-id3rt): the ticket's
     * resolved taxonomy path and that node's FULL SOP text, served on the
     * DETAIL fetch only — list tools never carry it. sop_status is an
     * authoring hint shown alongside; it NEVER withholds the text — serving
     * keys on hasSop() (text presence), so a draft or even a status of "none"
     * still delivers whatever is written. A missing category or empty SOP
     * degrades to a gap marker naming the fix (assign a category / author the
     * SOP) rather than silently omitting the block.
     *
     * @return array<string, mixed>
     */
    private function applicableSopBlock(Ticket $ticket): array
    {
        $node = $ticket->categoryNode;

        if (! $node instanceof TicketCategory) {
            return [
                'gap' => 'no_category',
                'note' => 'No taxonomy category is assigned to this ticket. Assign one so its SOP can be served here.',
                'category_id' => null,
                'category_path' => null,
                'sop_status' => null,
                'sop_text' => null,
                'updated_at' => null,
                'edit_url' => null,
            ];
        }

        $base = [
            'gap' => null,
            'category_id' => $node->id,
            'category_path' => $node->pathString(),
            // Authoring hint ONLY — it never gates sop_text below.
            'sop_status' => $node->sop_status?->value,
            'updated_at' => $node->updated_at?->toDateTimeString(),
            'edit_url' => $this->categoryEditUrl($node),
        ];

        if (! $node->hasSop()) {
            return array_merge($base, [
                'gap' => 'no_sop_text',
                'note' => 'This category has no SOP text yet — a coverage gap. Use edit_url to author one.',
                'sop_text' => null,
            ]);
        }

        // FULL text by design: the SOP is the payload this block exists to
        // deliver, so unlike description/notes it is never truncated.
        return array_merge($base, ['sop_text' => $node->sop_text]);
    }

    /**
     * Deep-link into the category editor. The taxonomy CRUD UI (psa-7uynn)
     * owns the route; until it lands this falls back to the conventional
     * resourceful path that UI mirrors (license-types.edit), so the link
     * resolves to the same place either way.
     */
    private function categoryEditUrl(TicketCategory $node): string
    {
        return Route::has('ticket-categories.edit')
            ? route('ticket-categories.edit', $node)
            : url("/ticket-categories/{$node->id}/edit");
    }

    private function proposeClose(array $input): array
    {
        $ticketId = $input['ticket_id'] ?? null;
        if (! is_numeric($ticketId) || (int) $ticketId <= 0) {
            return ['error' => 'ticket_id is required'];
        }

        $reason = trim((string) ($input['reason'] ?? $input['evidence'] ?? ''));
        if ($reason === '') {
            return ['error' => 'reason is required'];
        }

        $confidence = $input['confidence'] ?? null;
        if (! is_numeric($confidence)) {
            return ['error' => 'confidence must be a number between 0 and 1'];
        }
        $confidence = (float) $confidence;
        if ($confidence < 0.0 || $confidence > 1.0) {
            return ['error' => 'confidence must be a number between 0 and 1'];
        }

        // Held form ticket (c1:v2:1): the automation-visible lookup misses it, so no close is
        // proposed against it until staff verify it; it is refused as held (G-14), not as missing.
        // With a client context the lookup is scoped to that client, as get_ticket_calls is: another
        // client's ticket, held or ordinary, reads exactly like an unknown id (card 0WPZ4VA5).
        $ticketQuery = Ticket::automationVisible()->with('client');
        if ($this->clientId) {
            $ticketQuery->where('client_id', $this->clientId);
        }
        $ticket = $ticketQuery->find((int) $ticketId);
        if (! $ticket) {
            return $this->heldTicketRefusal((int) $ticketId) ?? ['error' => 'Ticket not found'];
        }

        if (! $ticket->client_id || ! $ticket->client) {
            return ['error' => 'Ticket has no valid client'];
        }

        $runId = null;
        $message = app(ProposeCloseTool::class)->executeHeld($ticket, [
            'reason' => $reason,
            'confidence' => $confidence,
        ], $this->actorLabel !== null ? DraftedByToken::meta($this->actorLabel, $this->tokenLabel) : [], $runId);

        // run_id is the handle withdraw_staged_action takes (as stage_close_ticket returns it).
        return [
            'success' => true,
            'ticket_id' => $ticket->id,
            'ticket_display_id' => $ticket->display_id,
            ...($runId !== null ? ['run_id' => $runId] : []),
            'message' => $message,
        ];
    }

    private function getTicketCalls(array $input): array
    {
        $ticketId = $input['ticket_id'] ?? null;
        if (! $ticketId) {
            return ['error' => 'ticket_id is required'];
        }

        // psa-838: the same fence get_ticket_detail carries, for the same
        // reason and by the same rule. get_ticket_detail's description routes
        // the caller here for transcripts, so an unfenced by-id read on this
        // verb hands a scoped executor the display_id (confirming the id
        // exists), the contact's full name, both phone numbers and up to
        // 10000 chars of transcript for a ticket its own fence just refused.
        //   scoped   — the ticket must belong to the client context; an
        //              out-of-scope id is not-found, never a partial read.
        //   unscoped — the staff board keeps its cross-client read, including
        //              the client_id IS NULL unresolved-intake tickets that
        //              are reachable nowhere else (psa-6usr).
        // A held form ticket (c1:v2:2) misses the automation-visible lookup and is refused as
        // held (G-14) when in scope; out of scope it reads exactly like an unknown id.
        $ticketQuery = Ticket::automationVisible()->with('client:id,stage');

        if ($this->clientId) {
            $ticketQuery->where('client_id', $this->clientId);
        }

        $ticket = $ticketQuery->find($ticketId);
        if (! $ticket) {
            return $this->heldTicketRefusal($ticketId) ?? ['error' => 'Ticket not found'];
        }

        \App\Services\Mcp\TicketToolActivityContext::current()?->validated($ticket);

        $calls = PhoneCall::where('ticket_id', $ticketId)
            ->with('person')
            ->orderBy('started_at')
            ->limit(20)
            ->get();

        return [
            'ticket_id' => (int) $ticketId,
            'display_id' => $ticket->display_id,
            'call_count' => $calls->count(),
            'calls' => $calls->map(fn (PhoneCall $c) => [
                'id' => $c->id,
                'direction' => $c->direction?->value,
                'status' => $c->status?->value,
                'from' => $c->from_number,
                'to' => $c->to_number,
                'contact' => $c->person?->fullName,
                'date' => $c->started_at?->toDateTimeString(),
                'duration_seconds' => $c->duration,
                'billable_minutes' => $c->billable_minutes,
                'billed_minutes' => $c->billedSeconds() === null ? null : $c->billedSeconds() / 60,
                'is_billable' => $c->is_billable,
                'charge_classification' => $c->charge_classification?->value,
                'sentiment_score' => $c->sentiment_score,
                'call_summary' => $c->call_summary,
                'next_steps' => $c->next_steps,
                'coaching_notes' => $c->coaching_notes,
                'transcript' => ($t = $c->cleaned_transcript ?: $c->transcription)
                    ? mb_substr($t, 0, 10000)
                    : null,
            ])->toArray(),
        ];
    }

    private function getQueueStats(): array
    {
        $openStatuses = ['new', 'in_progress', 'pending_client', 'pending_third_party'];

        $openTickets = $this->ticketQuery()->whereIn('status', $openStatuses);

        $byStatus = (clone $openTickets)->selectRaw('status, count(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status')
            ->toArray();

        $byPriority = (clone $openTickets)->selectRaw('priority, count(*) as count')
            ->groupBy('priority')
            ->pluck('count', 'priority')
            ->toArray();

        $unassigned = (clone $openTickets)->whereNull('assignee_id')->count();

        $oldest = (clone $openTickets)->orderBy('created_at')->first(['id', 'subject', 'created_at', 'priority']);

        $alertCount = (clone $openTickets)->where('source', 'alert')->count();
        $nonAlertCount = (clone $openTickets)->where('source', '!=', 'alert')->count();

        return [
            'total_open' => array_sum($byStatus),
            'by_status' => $byStatus,
            'by_priority' => $byPriority,
            'unassigned' => $unassigned,
            'alert_tickets' => $alertCount,
            'non_alert_tickets' => $nonAlertCount,
            'oldest_ticket' => $oldest ? [
                'id' => $oldest->id,
                'subject' => $oldest->subject,
                'priority' => $oldest->priority->value,
                'age' => $oldest->created_at?->diffForHumans(),
            ] : null,
        ];
    }

    // ── PSA Tools (client-scoped) ──

    private function searchTickets(array $input): array
    {
        if (! $this->clientId) {
            return ['error' => 'No client context — cannot search tickets'];
        }

        $query = $input['query'] ?? '';

        $builder = Ticket::automationVisible()->where('client_id', $this->clientId)
            ->search($query)
            ->orderByDesc('created_at');

        return $this->paginatedTicketList(
            $builder,
            $input,
            ['id', 'subject', 'status', 'priority', 'resolution', 'created_at', 'resolved_at'],
            fn (Ticket $t) => [
                'id' => $t->id,
                'display_id' => $t->display_id,
                'subject' => $t->subject,
                'status' => $t->status->value,
                'priority' => $t->priority->value,
                'resolution' => $t->resolution ? mb_substr($t->resolution, 0, 500) : null,
                'created_at' => $t->created_at?->toDateTimeString(),
                'resolved_at' => $t->resolved_at?->toDateTimeString(),
            ],
        );
    }

    private function getTicketNotes(array $input): array
    {
        if (! $this->clientId) {
            return ['error' => 'No client context — cannot access ticket notes'];
        }

        $ticketId = $input['ticket_id'] ?? null;
        if (! $ticketId || (! is_int($ticketId) && ! is_string($ticketId))) {
            return ['error' => 'ticket_id is required'];
        }

        // CLIENT-SCOPED: verify the ticket belongs to this client. Resolve
        // display ids too ("#8351" / bare synced number) — MCP callers echo
        // back the number they see, which diverges from the internal id on
        // externally-synced tickets (psa-gq0f).
        $ticket = Ticket::resolveReference($ticketId, $this->clientId);

        if (! $ticket) {
            return ['error' => 'Ticket not found or belongs to a different client'];
        }

        // G-14: a held form ticket (diff:6) that resolved in this scope is refused as held, never
        // as missing; its notes stay unread. Out of scope it never resolves, so it reads exactly
        // like an unknown id.
        if ($ticket->isUnverifiedContactIntake()) {
            return ['error' => 'Unverified contact intake.'];
        }

        \App\Services\Mcp\TicketToolActivityContext::current()?->validated($ticket);

        // Latest notes, not oldest: fetch the newest 20 then present them
        // chronologically. The old ASC+limit dropped the tail on busy tickets,
        // so "what did the client say last" could be absent entirely (psa-m7re).
        $query = TicketNote::automationVisible()->where('ticket_id', $ticket->id);
        try {
            $page = \App\Support\HistoryPage::read($query, 'noted_at', 'note',
                'notes:'.$ticket->id.':'.$this->clientId, $input, 20);
        } catch (\InvalidArgumentException $e) {
            return ['error' => $e->getMessage()];
        }
        $byId = $query->with('attachments', 'author', 'email')->whereIn('id', $page['ids'])->get()->keyBy('id');
        $notes = collect($page['ids'])->map(fn ($id) => $byId->get($id))->filter()->reverse()->values();

        $items = $notes->map(fn (TicketNote $n) => [
            // Email-mirrored notes carry the message's recipients, so a reader can
            // tell To from Cc-only (Tk3X8x1p). Absent on non-email notes.
            ...($n->email ? ['email_id' => $n->email->id,
                'to' => $n->email->recipientList('to_recipients', false),
                'cc' => $n->email->recipientList('cc_recipients', false)] : []),
            'type' => $n->note_type?->value,
            'author' => $n->author?->name ?? $n->author_name ?? 'System',
            // Generous cap: a full final client message must not be clipped
            // mid-sentence when a close decision hinges on it.
            'body' => mb_substr(strip_tags($n->body ?? ''), 0, 4000),
            'date' => $n->noted_at?->toDateTimeString(),
            'is_private' => $n->is_private,
            'time_minutes' => $n->time_minutes,
            'billable_minutes' => $n->billable_minutes,
            'billed_minutes' => $n->billedMinutes(),
            'attachments' => $this->attachmentRefs($n->attachments),
        ])->toArray();

        // The shared cursor metadata describes the newest-first page SELECTION, but
        // the notes array above is reversed to oldest-first for reading. Restate the
        // two order fields so the envelope cannot misdescribe its own payload.
        $metadata = $page['metadata'];
        $metadata['order'] = 'pages selected newest first; notes within this page are oldest first (at ASC)';
        $metadata['pagination'] = 'before means older; after means newer (nearest page first). Pages are selected newest first, but the notes array within a page is ordered oldest first. Timestamps UTC. Cursors bind scope and filters; inserts do not shift pages. Edits to event timestamps can reposition entries.';

        // Preserve the legacy list shape unless the caller explicitly requests paging.
        return ! empty($input['paginate']) || isset($input['before']) || isset($input['after'])
            ? ['notes' => $items, 'count' => count($items)] + $metadata + ['notes_order' => 'oldest first within this page']
            : $items;
    }

    /**
     * Metadata-only refs for attachments on a served note/ticket, so an agent
     * caller can discover attachment_ids to pass to get_ticket_attachment.
     * strip_tags on served bodies removes the /attachments/{id}/... links the
     * cockpit renders, and inline email images never had a body link at all —
     * so without these refs, real attachments were undiscoverable over MCP
     * (T-22774, T-22777). Refs only, never bytes: fetching stays behind
     * get_ticket_attachment's ceilings and same-shaped refusals.
     *
     * @param  \Illuminate\Support\Collection<int, Attachment>  $attachments
     */
    private function attachmentRefs($attachments): array
    {
        return $attachments->map(fn (Attachment $a) => [
            'attachment_id' => $a->id,
            'filename' => $a->original_filename,
            'mime_type' => $a->mime_type,
            'size_bytes' => $a->size_bytes,
            'is_inline' => (bool) $a->is_inline,
        ])->values()->toArray();
    }

    /**
     * Fetch one attachment's bytes for a ticket this client owns (psa-#331).
     *
     * The surface gap this closes: attachment URLs appear in note bodies but
     * the /attachments/... web route 302s an MCP bearer to the login page, so
     * client error screenshots — the normal way non-technical people report
     * problems — were silently invisible to the agent. This is a pure surface
     * verb over the already-shipped attachment store: it opens no new route and
     * re-uses the SAME client scope get_ticket_notes proves. It is on the STAFF
     * assistant/MCP surface (staff-authorized), which already returns private
     * ticket notes — so it exposes no data class a staff caller can't already
     * read; it does NOT publish on the client portal.
     *
     * CLIENT-SCOPED, identically to get_ticket_notes: resolveReference refuses a
     * cross-client ticket_id by construction, and the attachment is additionally
     * pinned to that ticket (its own attachable, or a note on it — email inline
     * images are re-linked to the note/ticket that references them, so they land
     * on those arms too) so a valid attachment_id from another ticket cannot be
     * pulled through an unrelated ticket_id.
     */
    private function getTicketAttachment(array $input): array
    {
        if (! $this->clientId) {
            return ['error' => 'No client context — cannot access ticket attachments'];
        }

        $ticketId = $input['ticket_id'] ?? null;
        if (! $ticketId || (! is_int($ticketId) && ! is_string($ticketId))) {
            return ['error' => 'ticket_id is required'];
        }

        // Strict integer id: a non-integer like "12.9" must not silently coerce
        // to a DIFFERENT attachment (12), and a float/garbage id is rejected
        // rather than cast.
        $attachmentIdRaw = $input['attachment_id'] ?? null;
        $attachmentId = match (true) {
            is_int($attachmentIdRaw) => $attachmentIdRaw,
            is_string($attachmentIdRaw) && ctype_digit($attachmentIdRaw) => (int) $attachmentIdRaw,
            default => 0,
        };
        if ($attachmentId <= 0) {
            return ['error' => 'attachment_id is required (positive integer)'];
        }

        // CLIENT-SCOPED: cross-client ticket_id resolves to null → refused. A held form
        // ticket (diff:6) in scope is refused as held (G-14), and no attachment is read.
        $ticket = Ticket::resolveReference($ticketId, $this->clientId);
        if (! $ticket) {
            return ['error' => 'Ticket not found or belongs to a different client'];
        }
        if ($ticket->isUnverifiedContactIntake()) {
            return ['error' => 'Unverified contact intake.'];
        }

        \App\Services\Mcp\TicketToolActivityContext::current()?->validated($ticket);

        $attachment = Attachment::find($attachmentId);

        // SAME-SHAPED refusal: a non-existent id and an id that exists but hangs
        // off another ticket return the IDENTICAL message, so the verb is not an
        // existence oracle over the global attachment-id space.
        if (! $attachment || ! $this->attachmentBelongsToTicket($attachment, $ticket->id)) {
            return ['error' => 'Attachment not found on this ticket'];
        }

        $service = app(AttachmentService::class);

        $content = $service->getContent($attachment);
        if ($content === null) {
            return ['error' => 'Attachment could not be read from storage'];
        }

        // Byte ceiling on BOTH paths, BEFORE any GD decode: a hostile or
        // accidental multi-MB file must not be decoded through GD (memory
        // blow-up) or returned as an unusably large base64 tool result.
        if (strlen($content) > self::MAX_ATTACHMENT_BYTES) {
            return ['error' => 'Attachment is too large to return inline ('.strlen($content).' bytes, limit '.self::MAX_ATTACHMENT_BYTES.'); open it in the PSA UI.'];
        }

        if ($attachment->isImage()) {
            // Pixel ceiling before GD decode: a small "decompression-bomb" file
            // can declare enormous dimensions that imagecreatefromstring would
            // allocate in full. getimagesizefromstring reads only the header.
            $info = @getimagesizefromstring($content);
            if ($info !== false && ($info[0] * $info[1]) > self::MAX_IMAGE_PIXELS) {
                return ['error' => 'Image dimensions too large to process ('.$info[0].'x'.$info[1].').'];
            }

            // Downscale + re-encode to vision-ready base64 (GIF→PNG for model
            // compatibility, matching resizeImageForAi's output contract).
            $data = $service->resizeImageForAi($attachment);
            if ($data === null || $data === '') {
                return ['error' => 'Attachment could not be decoded as an image'];
            }

            return [
                'attachment_id' => $attachment->id,
                'filename' => $attachment->original_filename,
                'media_type' => $this->servedImageMediaType($attachment->mime_type),
                'is_image' => true,
                'data_base64' => $data,
            ];
        }

        return [
            'attachment_id' => $attachment->id,
            'filename' => $attachment->original_filename,
            'media_type' => $attachment->mime_type,
            'is_image' => false,
            // The bytes actually returned, not the stored DB column.
            'size_bytes' => strlen($content),
            'data_base64' => base64_encode($content),
        ];
    }

    /**
     * True when the attachment hangs off this ticket directly or off a note on
     * it. attachable_type is matched exactly (never a LIKE) and the note's
     * ticket_id is re-checked, so the client scope proven on the ticket carries
     * to the attachment. Email inline images are not their own arm: they are
     * re-linked to the note/ticket that references them (AttachmentService::
     * linkAttachmentsFromBody), so an Email-attachable arm would be dead code.
     */
    private function attachmentBelongsToTicket(Attachment $attachment, int $ticketId): bool
    {
        return match ($attachment->attachable_type) {
            Ticket::class => (int) $attachment->attachable_id === $ticketId,
            TicketNote::class => TicketNote::automationVisible()->where('id', $attachment->attachable_id)
                ->where('ticket_id', $ticketId)->exists(),
            default => false,
        };
    }

    /**
     * The media type resizeImageForAi actually emits: GIF is transcoded to PNG
     * for model compatibility; png/webp/jpeg round-trip to themselves; anything
     * else falls through its imagejpeg default.
     */
    private function servedImageMediaType(string $sourceMime): string
    {
        return match ($sourceMime) {
            'image/png' => 'image/png',
            'image/webp' => 'image/webp',
            'image/gif' => 'image/png',
            default => 'image/jpeg',
        };
    }

    private function createTicket(array $input): array
    {
        // Card lA3Go3Sb: the status is required and refused before anything is written.
        // The ticket is born new; any other status is a new -> X move in the same transaction.
        $status = RequiredTicketStatus::parse($input[RequiredTicketStatus::PARAMETER] ?? null, 'create_ticket');
        if (is_array($status)) {
            return $status;
        }
        if ($refusal = RequiredTicketStatus::refuseMove(TicketStatus::New, $status, 'create_ticket')) {
            return $refusal;
        }

        try {
            $ticket = DB::transaction(function () use ($input, $status): Ticket {
                $ticket = app(AssistantTicketCreator::class)->create($this->clientId, $input, $this->userId);
                app(TicketService::class)->applyStatusWithinTransaction($ticket, $status, $this->userId, verb: 'create_ticket');

                return $ticket;
            });

            Log::info('[Assistant] AI created ticket', [
                'ticket_id' => $ticket->id,
                'client_id' => $this->clientId,
                'subject' => $ticket->subject,
            ]);

            return [
                'success' => true,
                'ticket_id' => $ticket->id,
                'display_id' => $ticket->display_id,
                'status' => $ticket->status->value,
                'url' => route('tickets.show', $ticket),
            ] + (\App\Services\TicketService::contractOutcomeOf($ticket)?->toArray() ?? []);
        } catch (\App\Services\ContractNotAllowedException $e) {
            // Card I3EvQKUV PR 3: TicketService refused the contract before writing anything.
            return $e->toolRefusal();
        } catch (\App\Support\TicketStatusMoveRefused $e) {
            // The transaction rolled back: no ticket was created.
            return ['error' => $e->getMessage().' '.RequiredTicketStatus::NOTHING_WRITTEN, 'error_code' => 'status_transition_not_allowed'];
        } catch (\InvalidArgumentException $e) {
            return ['error' => $e->getMessage()];
        } catch (\Throwable $e) {
            Log::warning('[Assistant] Ticket creation failed', ['error' => $e->getMessage()]);

            return ['error' => ErrorSummary::forModel('create_ticket', $e)];
        }
    }

    private function addTicketNote(array $input): array
    {
        if (! $this->clientId) {
            return ['error' => 'No client context — cannot add note'];
        }

        $ticketId = $input['ticket_id'] ?? null;
        $body = $input['body'] ?? null;
        if (! $ticketId || ! $body) {
            return ['error' => 'ticket_id and body are required'];
        }

        // CLIENT-SCOPED: verify the ticket belongs to this client (a held form ticket, diff:6,
        // misses this lookup and is refused as held, G-14)
        $ticket = Ticket::automationVisible()->where('id', $ticketId)
            ->where('client_id', $this->clientId)
            ->first();

        if (! $ticket) {
            return $this->heldTicketRefusal($ticketId) ?? ['error' => 'Ticket not found or belongs to a different client'];
        }

        if (! $this->userId) {
            return ['error' => 'No user context — cannot attribute note'];
        }

        // Card lA3Go3Sb: refused before anything is written; never defaulted to the current status.
        $status = RequiredTicketStatus::resolveFor($ticket, $input[RequiredTicketStatus::PARAMETER] ?? null, 'add_ticket_note');
        if (is_array($status)) {
            return $status;
        }

        try {
            // aiAuthored keeps Technician human-touch signals from treating
            // assistant-originated notes as human engagement. The note and the status
            // commit together or not at all.
            $seen = $ticket->status;
            $applied = null;
            $note = DB::transaction(function () use ($ticket, $body, $status, $seen, &$applied): TicketNote {
                $note = app(TicketService::class)->addNote(
                    $ticket, $body, NoteType::Note, true, $this->userId, aiAuthored: true
                );
                $applied = app(TicketService::class)->applyStatusWithinTransaction($ticket, $status, $this->userId, verb: 'add_ticket_note', seen: $seen);

                return $note;
            });

            Log::info('[Assistant] AI added note to ticket', [
                'ticket_id' => $ticket->id,
                'note_id' => $note->id,
            ]);

            return array_filter([
                'success' => true,
                'note_id' => $note->id,
                'ticket_display_id' => $ticket->display_id,
                'status' => $ticket->status->value,
                'message' => $applied === \App\Support\StatusApplyOutcome::Yielded
                    ? RequiredTicketStatus::yieldedSentence('Note added.', $status, $ticket->status)
                    : null,
            ], static fn (mixed $v): bool => $v !== null);
        } catch (\App\Support\TicketStatusMoveRefused $e) {
            // The transaction rolled back: the note was not kept.
            return ['error' => $e->getMessage().' '.RequiredTicketStatus::NOTHING_WRITTEN, 'error_code' => 'status_transition_not_allowed'];
        } catch (\Throwable $e) {
            Log::warning('[Assistant] Note creation failed', ['exception' => $e::class]);

            return ['error' => 'Failed to add note.'];
        }
    }

    /** get_client asset-fleet block cap — assets_count carries the real total. */
    private const CLIENT_ASSETS_CAP = 50;

    /** list_prepay_transactions: rows per call (default 25). */
    private const PREPAY_LEDGER_LIMIT_MAX = 100;

    /**
     * get_contract_document: the most characters of extracted_text (and of
     * ai_summary) returned in one read. Longer text is cut here and labelled as
     * truncated with its total length, so a cut copy never reads as the whole.
     */
    public const CONTRACT_DOCUMENT_TEXT_CAP = 60000;

    private function getClient(): array
    {
        if (! $this->client) {
            return ['error' => 'No client context'];
        }

        // psa-823 (T-22797): the client's in-service device fleet, flat, on the
        // profile read. ACTIVE assets only — this block answers "what devices
        // does this client have"; decommissioned units are a deliberate
        // find_assets include_inactive lookup, not routine profile data.
        // assets_count is the UNCAPPED active total, so a capped list can never
        // read as complete when it is not.
        // Same total order as find_assets over the same active-only set
        // (hostname, then id). The descriptions tell callers to continue this
        // capped block at find_assets offset=50; with NULL or duplicate
        // hostnames an untied sort makes that walk skip rows and still finish
        // has_more=false — a partial fleet reading as the whole fleet.
        $fleet = Asset::where('client_id', $this->client->id)
            ->active()
            ->orderBy('hostname')
            ->orderBy('id')
            ->limit(self::CLIENT_ASSETS_CAP)
            ->get(['id', 'name', 'hostname', 'asset_type', 'is_active']);
        $fleetTotal = Asset::where('client_id', $this->client->id)->active()->count();

        return [
            'id' => $this->client->id,
            'name' => $this->client->name,
            'email' => $this->client->email,
            'phone' => $this->client->phone,
            'website' => $this->client->website,
            'address' => trim(implode(', ', array_filter([
                $this->client->address_line1,
                $this->client->address_line2,
                $this->client->city,
                $this->client->state,
                $this->client->postcode,
            ]))) ?: null,
            'notes' => $this->client->notes,
            'is_active' => $this->client->is_active,
            'assets_count' => $fleetTotal,
            'assets' => $fleet->map(fn (Asset $a) => self::assetStubRow($a))->values()->toArray(),
            'linked_ids' => LinkedIds::forClient($this->client),
        ];
    }

    private function getPerson(array $input): array
    {
        if (! $this->clientId) {
            return ['error' => 'No client context — cannot look up person'];
        }

        $includeInactive = self::wantsInactive($input);

        $expand = self::requestedExpand($input, ['assets']);
        if (isset($expand['error'])) {
            return $expand;
        }

        $query = Person::where('client_id', $this->clientId);

        // Active-by-default on EVERY lookup path (id/email/name). get_person is the
        // two-call bypass around find_persons' fence: without this an agent could
        // resolve an OFFBOARDED contact by id or partial name here — email and all —
        // and route a ticket to a terminated employee (security lane repro, psa-eu5la).
        // include_inactive (validated boolean) is the deliberate historical override.
        if (! $includeInactive) {
            $query->active();
        }

        if (! empty($input['person_id'])) {
            $query->where('id', (int) $input['person_id']);
        } elseif (! empty($input['email'])) {
            $query->where('email', $input['email']);
        } elseif (! empty($input['name'])) {
            $name = $input['name'];
            $query->where(fn ($q) => $q
                ->where('first_name', 'like', "%{$name}%")
                ->orWhere('last_name', 'like', "%{$name}%"));
        } else {
            return ['error' => 'Provide one of: person_id, email, or name'];
        }

        $person = $query->first();
        if (! $person) {
            // Do not confirm existence — the same message whether the id is unknown or
            // merely inactive keeps get_person from leaking an offboarded record.
            $hint = $includeInactive ? '' : ' (deactivated/offboarded contacts are excluded — set include_inactive to include them)';

            return ['error' => 'Person not found at this client'.$hint];
        }

        // One definition of the related-assets fence, used by the stub list, the
        // count and the expansion, so the three can never drift apart — a count
        // computed over a different fence than the list it explains is worse than
        // no count at all.
        $relatedAssetsQuery = fn () => $includeInactive
            ? $person->assets()
            : $person->assets()->active();

        $out = [
            'id' => $person->id,
            'name' => $person->full_name,
            'email' => $person->email,
            'phone' => $person->phone,
            'mobile' => $person->mobile,
            'job_title' => $person->job_title,
            'department' => $person->department,
            'office_location' => $person->office_location,
            'person_type' => $person->person_type?->value,
            'is_primary' => $person->is_primary,
            'is_active' => $person->is_active,
            'mfa_enabled' => $person->mfa_enabled,
            'm365_user_type' => $person->m365_user_type,
            'notes' => $person->notes,
            // psa-823 part 2: one shallow orientation layer. Assets fenced
            // active-only by default, same as every routine read on this surface —
            // but NOT silently (psa-826). The active-only fence is deliberate and
            // stays; what was wrong was that a person whose only device had been
            // deactivated in a swap returned `assets: []`, byte-identical to a
            // person who has never been assigned hardware, and the assistant read
            // it as "no hardware" (the T-22797 pattern on a different path).
            // So the block now carries its own completeness signal — an uncapped
            // assets_count over the SAME fence as the list, plus an explicit
            // excluded tally — and include_inactive is threaded through here
            // instead of resolving the subject and stopping.
            'related' => [
                'client' => $this->client ? ['id' => $this->client->id, 'name' => $this->client->name] : null,
                'assets_count' => $relatedAssetsQuery()->count(),
                'assets_inactive_excluded' => $includeInactive ? 0 : $person->assets()->where('assets.is_active', false)->count(),
                'assets' => $relatedAssetsQuery()
                    ->get(['assets.id', 'assets.name', 'assets.hostname', 'assets.asset_type', 'assets.is_active'])
                    ->map(fn (Asset $a) => self::assetStubRow($a))->values()->toArray(),
            ],
        ];

        if (in_array('assets', $expand, true)) {
            $out['expanded']['assets'] = $relatedAssetsQuery()->get()
                ->map(fn (Asset $a) => self::assetDetailRow($a))->values()->toArray();
        }

        return $out;
    }

    private function getAsset(array $input): array
    {
        if (! $this->clientId) {
            return ['error' => 'No client context — cannot look up asset'];
        }

        $includeInactive = self::wantsInactive($input);

        $includeRetired = self::wantsRetired($input);
        if (is_array($includeRetired)) {
            return $includeRetired;
        }

        $expand = self::requestedExpand($input, ['tickets']);
        if (isset($expand['error'])) {
            return $expand;
        }

        // The client fence is the first predicate on BOTH branches: include_retired
        // only lifts the SoftDeletes scope, never the tenant boundary (card NSh7FP8I).
        $query = $includeRetired
            ? Asset::withTrashed()->where('client_id', $this->clientId)
            : Asset::where('client_id', $this->clientId);

        // Active-by-default on both lookup paths (id/hostname) — the get_asset analogue
        // of the get_person bypass. include_inactive surfaces DEACTIVATED assets
        // deliberately; RETIRED (soft-deleted) assets stay out via SoftDeletes
        // unless include_retired is a literal true (psa-eu5la review; card NSh7FP8I).
        $byHostname = empty($input['asset_id']) && ! empty($input['hostname']);

        // include_retired + hostname: the active fence is applied AFTER the pick
        // (below), so a deactivated live row still takes part in it and a
        // retired row can never win over it (card NSh7FP8I r2, context:2).
        if (! ($includeRetired && $byHostname)) {
            self::applyActiveFence($query, $includeInactive, $includeRetired);
        }

        if (! empty($input['asset_id'])) {
            $query->where('id', (int) $input['asset_id']);
        } elseif (! empty($input['hostname'])) {
            $query->whereRaw('LOWER(hostname) = ?', [strtolower($input['hostname'])]);
        } else {
            return ['error' => 'Provide one of: asset_id or hostname'];
        }

        if ($includeRetired) {
            // A hostname can be carried by a live row and a retired one (an old
            // device and its re-enrolment). Deterministic pick: any non-retired
            // row first, active or not; among live rows an active one first when
            // include_inactive is unset; then id. Only on the opt-in path, so the
            // default query is unchanged.
            $query->orderByRaw('CASE WHEN '.$query->getModel()->getQualifiedDeletedAtColumn().' IS NULL THEN 0 ELSE 1 END');
            if (! $includeInactive) {
                $query->orderByDesc('is_active');
            }
            $query->orderBy('id');
        }

        $asset = $query->first();

        if ($asset && ! $asset->trashed() && ! $asset->is_active && ! $includeInactive) {
            // Only reachable on include_retired + hostname: the winning row is a
            // live deactivated device. It outranks any retired row carrying the
            // hostname, and live rows still obey include_inactive, so report it
            // the way the default path reports a deactivated device.
            return ['error' => 'Asset not found at this client (a deactivated, non-retired asset carries this hostname and takes precedence over any retired row with it — set include_inactive to include it)'];
        }

        if (! $asset) {
            // include_retired + hostname skipped the active fence, so rows of every
            // state were searched: no deactivated row was excluded, and the hint
            // must not say one was (card NSh7FP8I r3, diff:1).
            $searchedInactive = $includeInactive || ($includeRetired && $byHostname);

            return ['error' => 'Asset not found at this client'.self::assetNotFoundHint($searchedInactive, $includeRetired)];
        }

        $out = [
            'id' => $asset->id,
            'name' => $asset->name,
            'hostname' => $asset->hostname,
            'asset_type' => $asset->asset_type,
            'serial_number' => $asset->serial_number,
            'os' => $asset->os,
            'cpu' => $asset->cpu,
            'ram_gb' => $asset->ram_gb,
            'ip_address' => $asset->ip_address,
            'last_user' => $asset->last_user,
            'warranty_start' => $asset->warranty_start?->toDateString(),
            'warranty_end' => $asset->warranty_end?->toDateString(),
            'last_boot_at' => $asset->last_boot_at?->toDateTimeString(),
            ...\App\Services\Tactical\TacticalFieldMap::storedUptime($asset),
            'needs_reboot' => $asset->needs_reboot,
            'is_active' => $asset->is_active,
            'ninja_id' => $asset->ninja_id,
            'level_id' => $asset->level_id,
            'tactical_asset_id' => $asset->tactical_asset_id,
            'notes' => $asset->notes,
            ...($includeRetired ? self::retiredFields($asset) : []),
            'linked_ids' => LinkedIds::forAsset($asset),
            // psa-823 part 2: one shallow orientation layer — owning client,
            // assigned users (active only, house fence), and the most recent
            // linked tickets as stubs. tickets_count is uncapped so the stub
            // list can never read as the whole history.
            'related' => [
                'client' => $asset->client ? ['id' => $asset->client->id, 'name' => $asset->client->name] : null,
                'users' => $asset->users()->active()
                    ->get(['people.id', 'people.first_name', 'people.last_name'])
                    ->map(fn (Person $p) => ['id' => $p->id, 'name' => trim("{$p->first_name} {$p->last_name}")])
                    ->values()->toArray(),
                // Held contact-intake tickets are not automation-visible (contract:7, Jeeves 22:27Z).
                'tickets_count' => $asset->tickets()->automationVisible()->count(),
                // halo_id rides along because display_id is an ACCESSOR over it
                // ("#{halo_id}", else "T-{id}"): a column-restricted select that
                // omits it silently renders every migrated ticket as T-{id}.
                'recent_tickets' => $asset->tickets()->automationVisible()
                    ->orderByDesc('tickets.created_at')
                    ->limit(5)
                    ->get(['tickets.id', 'tickets.halo_id', 'tickets.subject', 'tickets.status'])
                    ->map(fn (Ticket $t) => [
                        'id' => $t->id,
                        'display_id' => $t->display_id,
                        'subject' => $t->subject,
                        'status' => $t->status->value,
                    ])->values()->toArray(),
            ],
        ];

        if (in_array('tickets', $expand, true)) {
            $out['expanded']['tickets'] = $asset->tickets()->automationVisible()
                ->orderByDesc('tickets.created_at')
                ->limit(20)
                // halo_id: display_id is an accessor over it, same as above.
                ->get(['tickets.id', 'tickets.halo_id', 'tickets.subject', 'tickets.status', 'tickets.priority', 'tickets.created_at', 'tickets.resolved_at'])
                ->map(fn (Ticket $t) => [
                    'id' => $t->id,
                    'display_id' => $t->display_id,
                    'subject' => $t->subject,
                    'status' => $t->status->value,
                    'priority' => $t->priority->value,
                    'created_at' => $t->created_at?->toDateTimeString(),
                    'resolved_at' => $t->resolved_at?->toDateTimeString(),
                ])->values()->toArray();
        }

        return $out;
    }

    /**
     * psa-842a: the offboarding read — "is this device really gone from every portal?"
     *
     * Deliberately resolves DEACTIVATED assets by default, unlike every sibling read on
     * this surface. The subject of a teardown check has almost always been deactivated
     * in the PSA already; an active-only fence here would refuse exactly the devices the
     * tool exists for. Retired/soft-deleted assets stay out (SoftDeletes), same as
     * everywhere else. include_inactive is still accepted, so a caller can narrow to
     * active-only on purpose.
     */
    private function verifyDeviceAbsent(array $input): array
    {
        if (! $this->clientId) {
            return ['error' => 'No client context — cannot verify device absence'];
        }

        $query = Asset::where('client_id', $this->clientId);

        // Inverted default, so the opt-out is read strictly rather than via
        // wantsInactive(): ONLY a literal boolean false narrows to active-only.
        // Anything else — absent, null, a stray string — leaves the deactivated
        // devices in scope, which is this tool's whole subject population.
        if (($input['include_inactive'] ?? null) === false) {
            $query->active();
        }

        if (! empty($input['asset_id'])) {
            $asset = $query->where('id', (int) $input['asset_id'])->first();
        } elseif (! empty($input['hostname'])) {
            // Ambiguity is an ERROR here, never a silent pick. The inverted
            // include_inactive default deliberately keeps deactivated rows in scope,
            // and that is exactly where duplicate hostnames accumulate (reimage,
            // replacement, re-enrolment): first() would answer with full confidence
            // about an arbitrary one of them, and a teardown verdict for the wrong
            // machine is worse than no verdict at all.
            $matches = $query
                ->whereRaw('LOWER(hostname) = ?', [strtolower($input['hostname'])])
                ->orderBy('id')
                ->limit(11)
                // FULL rows, deliberately no column list: a single match is handed
                // straight to DeviceAbsenceVerifier, which reads zorus_endpoint_id,
                // screenconnect_session_id, name and the client / tacticalAsset relations
                // (so their foreign keys too). A partially-hydrated model answers null for
                // every one of them, and each arm then reports "the PSA holds no link"
                // about a row that carries one — a confident, wrong cannot_determine on
                // every hostname-addressed device the asset_id path answers correctly.
                ->get();

            if ($matches->count() > 1) {
                return [
                    'error' => 'Ambiguous hostname — more than one asset at this client carries it (an offboarded row and its replacement look exactly like this). Re-issue with asset_id: choosing which device the verdict is about is the caller\'s call, not this tool\'s.',
                    'candidates' => $matches->map(fn (Asset $a) => [
                        'id' => $a->id,
                        'hostname' => $a->hostname,
                        'is_active' => $a->is_active,
                    ])->values()->toArray(),
                ];
            }

            $asset = $matches->first();
        } else {
            return ['error' => 'Provide one of: asset_id or hostname'];
        }

        if (! $asset) {
            return ['error' => 'Asset not found at this client (retired/soft-deleted assets are never returned)'];
        }

        return app(DeviceAbsenceVerifier::class)->verify($asset);
    }

    private function findClients(array $input): array
    {
        $query = trim((string) ($input['query'] ?? ''));
        if ($query === '') {
            return ['error' => 'query is required'];
        }

        $limit = min((int) ($input['limit'] ?? 10), 25);

        $clients = Client::active()
            ->where('name', 'like', "%{$query}%")
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->limit($limit)
            ->get(['id', 'name', 'is_active', 'phone', 'website']);

        return [
            'count' => $clients->count(),
            'clients' => $clients->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'is_active' => $c->is_active,
                'phone' => $c->phone,
                'website' => $c->website,
            ])->toArray(),
        ];
    }

    /**
     * Resolve the include_inactive opt-in — a REAL boolean, strictly.
     *
     * These read tools are dispatched straight from raw tool input (neither
     * McpStaffController nor AiClient runs the published argument schema), so client
     * input is unvalidated. include_inactive gates whether OFFBOARDED/deactivated
     * records surface, so it is a safety opt-in and must FAIL CLOSED: only a literal
     * boolean true opts in. Every other value — absent, null, "true"/"yes"/"1"/1/"on",
     * "false", garbage — resolves to active-only. (filter_var(FILTER_VALIDATE_BOOLEAN)
     * was too loose: it coerced "yes"/"1"/1 into an opt-in — psa-eu5la R2 .4/.5.)
     *
     * @param  array<string, mixed>  $input
     */
    private static function wantsInactive(array $input): bool
    {
        return ($input['include_inactive'] ?? false) === true;
    }

    /**
     * Resolve the include_retired opt-in on find_assets/get_asset (card NSh7FP8I).
     *
     * A VALIDATED boolean, unlike include_inactive's silent fail-closed read: an
     * absent key (or null) is the default false, a literal boolean is honoured, and
     * anything else is refused with an error. A caller who sent "true" and silently
     * got the live-only answer would read "no retired row" as a fact.
     *
     * @param  array<string, mixed>  $input
     * @return bool|array{error: string}
     */
    private static function wantsRetired(array $input): bool|array
    {
        $raw = $input['include_retired'] ?? null;
        if ($raw === null) {
            return false;
        }
        if (! is_bool($raw)) {
            return ['error' => 'include_retired must be a boolean (true or false); got '.get_debug_type($raw).'.'];
        }

        return $raw;
    }

    /**
     * The is_active fence shared by find_assets and get_asset. Without
     * include_retired it is exactly the old active() scope. With it, a retired
     * (soft-deleted) row is returned whatever its is_active value — the two flags
     * are independent — while live rows still obey include_inactive.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Asset>  $query
     */
    private static function applyActiveFence($query, bool $includeInactive, bool $includeRetired): void
    {
        if ($includeInactive) {
            return;
        }

        if (! $includeRetired) {
            $query->active();

            return;
        }

        $deletedAt = $query->getModel()->getQualifiedDeletedAtColumn();
        $query->where(fn ($w) => $w->where('is_active', true)->orWhereNotNull($deletedAt));
    }

    /**
     * is_retired / retired_at / restorable, carried on every row an
     * include_retired read returns. restorable is derived from
     * Asset::restoreRefusal(), the rule restore_asset itself applies: false on a
     * live row and on a merge tombstone (card NSh7FP8I r2, contract:2).
     *
     * @return array{is_retired: bool, retired_at: string|null, restorable: bool}
     */
    private static function retiredFields(Asset $asset): array
    {
        return [
            'is_retired' => $asset->trashed(),
            'retired_at' => $asset->deleted_at?->toIso8601String(),
            'restorable' => $asset->restoreRefusal() === null,
        ];
    }

    /**
     * get_asset's not-found hint: names exactly the populations this call did
     * NOT search, and the flag that reaches each (card NSh7FP8I r2, context:3).
     */
    private static function assetNotFoundHint(bool $includeInactive, bool $includeRetired): string
    {
        $excluded = [];
        if (! $includeInactive) {
            $excluded[] = $includeRetired
                ? 'deactivated non-retired assets are excluded — set include_inactive to include them'
                : 'deactivated assets are excluded — set include_inactive to include them';
        }
        if (! $includeRetired) {
            $excluded[] = 'retired (soft-deleted) assets are excluded — set include_retired to include them';
        }

        return $excluded === [] ? '' : ' ('.implode('; ', $excluded).')';
    }

    /**
     * find_assets' scope clause for the is_active / retired fences. Unchanged
     * when include_retired is unset; with it set, says that retired rows come
     * back whatever their is_active (card NSh7FP8I r2, contract:4).
     */
    private static function assetScopeClause(bool $includeInactive, bool $includeRetired): string
    {
        if (! $includeRetired) {
            return $includeInactive ? '; including inactive' : '; active only';
        }

        return $includeInactive
            ? '; including inactive; including retired'
            : '; non-retired rows active only; including retired (active or deactivated)';
    }

    /**
     * Parse the expand opt-in on entity gets (psa-823 part 2). Same fail-closed
     * posture as wantsInactive — these tools dispatch raw, unvalidated input, so
     * anything that is not an array of KNOWN strings is refused with the
     * supported values named. A typo'd expansion must never silently degrade to
     * the shallow default: the caller asked for more and would read the shallow
     * answer as complete.
     *
     * @param  array<string, mixed>  $input
     * @param  list<string>  $supported
     * @return list<string>|array{error: string}
     */
    private static function requestedExpand(array $input, array $supported): array
    {
        $raw = $input['expand'] ?? [];
        if (! is_array($raw)) {
            return ['error' => 'expand must be an array of strings; supported: '.implode(', ', $supported)];
        }

        foreach ($raw as $value) {
            if (! is_string($value) || ! in_array($value, $supported, true)) {
                return ['error' => 'Unsupported expand value; supported: '.implode(', ', $supported)];
            }
        }

        return array_values(array_unique($raw));
    }

    /**
     * The flat asset stub served on ticket/client/person reads (psa-823 part 1):
     * just enough to see the device exists and follow up with get_asset.
     *
     * @return array<string, mixed>
     */
    private static function assetStubRow(Asset $a): array
    {
        return [
            'id' => $a->id,
            'name' => $a->name,
            'hostname' => $a->hostname,
            'type' => $a->asset_type,
            'is_active' => $a->is_active,
        ];
    }

    /**
     * The fuller asset row served under an expand opt-in — a working subset of
     * get_asset's own shape (RMM ids and notes stay on get_asset).
     *
     * @return array<string, mixed>
     */
    private static function assetDetailRow(Asset $a): array
    {
        return [
            'id' => $a->id,
            'name' => $a->name,
            'hostname' => $a->hostname,
            'type' => $a->asset_type,
            'serial_number' => $a->serial_number,
            'os' => $a->os,
            'last_user' => $a->last_user,
            'warranty_end' => $a->warranty_end?->toDateString(),
            'is_active' => $a->is_active,
        ];
    }

    private function findPersons(array $input): array
    {
        $query = trim((string) ($input['query'] ?? ''));
        if ($query === '') {
            return ['error' => 'query is required'];
        }

        $limit = min((int) ($input['limit'] ?? 10), 25);
        $includeInactive = self::wantsInactive($input);

        $q = Person::query()
            ->with('client:id,name')
            ->where(fn ($w) => $w
                ->where('first_name', 'like', "%{$query}%")
                ->orWhere('last_name', 'like', "%{$query}%")
                ->orWhere('email', 'like', "%{$query}%"));

        // Fence on the RECORD's own is_active via Person::scopeActive (matching
        // Web\PersonController's Person::active()), NOT the client's. The former
        // whereHas('client', active()) returned OFFBOARDED contacts — exactly the ones
        // CippContactSyncService deactivates when accountEnabled flips false — while
        // HIDING active contacts at deactivated clients and contradicting this tool's
        // "across ALL clients" contract. Staff already see every client on the web, so
        // dropping the client fence widens no tenant boundary (psa-eu5la; mirrors psa-6usr).
        if (! $includeInactive) {
            $q->active();
        }

        if ($this->clientId) {
            $q->where('client_id', $this->clientId);
        }

        $persons = $q->orderByDesc('is_active')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->limit($limit)
            ->get(['id', 'client_id', 'first_name', 'last_name', 'email', 'job_title', 'is_active']);

        return [
            'count' => $persons->count(),
            'scope' => ($this->clientId ? "client_id={$this->clientId}" : 'cross-client (no client_id provided)')
                .($includeInactive ? '; including inactive' : '; active only'),
            'persons' => $persons->map(fn ($p) => [
                'id' => $p->id,
                'client_id' => $p->client_id,
                'client_name' => $p->client?->name,
                'name' => trim("{$p->first_name} {$p->last_name}"),
                'email' => $p->email,
                'job_title' => $p->job_title,
                'is_active' => $p->is_active,
            ])->toArray(),
        ];
    }

    private function findAssets(array $input): array
    {
        // psa-823 part 3 (T-22797): query is OPTIONAL — omitting it lists the
        // scoped asset set outright. The old hard requirement forced probe
        // queries like "-", whose clean zero was byte-identical to a truly
        // asset-less client, and a real device got written up as absent.
        // total/has_more below are the other half of the same fix: a
        // truncated or empty answer must say what it is.
        $query = trim((string) ($input['query'] ?? ''));
        $listAll = $query === '';

        // max(1, …): Laravel's limit() treats a negative as "no limit". A
        // list-all defaults to the cap — an orientation listing wants the
        // fleet, not the first 10 by hostname.
        $limit = max(1, min((int) ($input['limit'] ?? ($listAll ? 25 : 10)), 25));

        // offset is the ONLY way past the cap on this surface. get_client's fleet
        // block truncates at CLIENT_ASSETS_CAP and points here for the remainder,
        // so without a cursor every asset past the limit was unreachable through
        // the whole tool surface — the same "a partial answer reads as complete"
        // failure total/has_more exist to prevent (T-22797).
        $offset = max(0, (int) ($input['offset'] ?? 0));
        $includeInactive = self::wantsInactive($input);

        $includeRetired = self::wantsRetired($input);
        if (is_array($includeRetired)) {
            return $includeRetired;
        }

        // include_retired lifts ONLY the SoftDeletes scope (card NSh7FP8I); the
        // client_id fence below applies to this builder on both branches.
        $q = ($includeRetired ? Asset::withTrashed() : Asset::query())->with('client:id,name');

        if (! $listAll) {
            $q->where(fn ($w) => $w
                ->where('name', 'like', "%{$query}%")
                ->orWhere('hostname', 'like', "%{$query}%")
                ->orWhere('serial_number', 'like', "%{$query}%"));
        }

        // Fence on the RECORD's own is_active via Asset::scopeActive (mirroring
        // AssetService::getAssetList's is_active default), NOT the client's — same
        // both-directions drift as find_persons: the old whereHas('client', active())
        // returned DEACTIVATED assets and hid active assets at deactivated clients,
        // against the "across ALL clients" contract. No tenant boundary here
        // (psa-eu5la; mirrors psa-6usr). Note: include_inactive flips is_active only —
        // RETIRED (soft-deleted) assets stay excluded by Asset's SoftDeletes scope
        // unless include_retired is a literal true, which returns them whatever
        // their is_active value (card NSh7FP8I).
        self::applyActiveFence($q, $includeInactive, $includeRetired);

        if ($this->clientId) {
            $q->where('client_id', $this->clientId);
        }

        // Counted before ordering/limit: total is the full matching set, so a
        // capped page can never silently read as the whole answer (T-22797).
        $total = (clone $q)->count();

        // orderBy('id') last: hostname ties need a total order, or a paged walk
        // can repeat one row and skip another. get_client's fleet block sorts
        // its active rows the same way (hostname, then id) so that a caller can
        // continue that capped block here at offset=50 without losing rows.
        $assets = $q->orderByDesc('is_active')
            ->orderBy('hostname')
            ->orderBy('id')
            ->offset($offset)
            ->limit($limit)
            ->get(array_merge(
                ['id', 'client_id', 'name', 'hostname', 'asset_type', 'serial_number', 'os', 'last_user', 'is_active'],
                $includeRetired ? ['deleted_at', 'merged_into_asset_id'] : [],
            ));

        return [
            'count' => $assets->count(),
            'total' => $total,
            'offset' => $offset,
            // Measured from where this page STARTED — rows remaining beyond
            // offset+count must still read as more, or paging stops a page early.
            'has_more' => $total > $offset + $assets->count(),
            'scope' => ($this->clientId ? "client_id={$this->clientId}" : 'cross-client (no client_id provided)')
                .self::assetScopeClause($includeInactive, $includeRetired)
                .($listAll ? '; list-all (no query)' : ''),
            'assets' => $assets->map(fn ($a) => [
                'id' => $a->id,
                'client_id' => $a->client_id,
                'client_name' => $a->client?->name,
                'name' => $a->name,
                'hostname' => $a->hostname,
                'asset_type' => $a->asset_type,
                'serial_number' => $a->serial_number,
                'os' => $a->os,
                'last_user' => $a->last_user,
                'is_active' => $a->is_active,
                ...($includeRetired ? self::retiredFields($a) : []),
            ])->toArray(),
        ];
    }

    /**
     * list_client_contracts — hard client-scoped read (mirrors get_person/search_tickets).
     * Coverage/SLA summary rows only; pricing/financial fields are never exposed.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function listClientContracts(array $input): array
    {
        if (! $this->clientId) {
            return ['error' => 'No client context — cannot list contracts'];
        }

        // max(1, …) guards the lower bound: Laravel's limit() treats a negative
        // value as "no limit", which would return the whole (client-scoped) set.
        $limit = max(1, min((int) ($input['limit'] ?? 25), 50));

        $query = Contract::where('client_id', $this->clientId)
            ->withCount(['assets', 'people', 'licenses']);

        $status = trim((string) ($input['status'] ?? ''));
        if ($status !== '' && ($case = ContractStatus::tryFrom($status)) !== null) {
            $query->where('status', $case);
        }

        $contracts = $query->orderByDesc('start_date')
            ->limit($limit)
            ->get();

        // Card I3EvQKUV PR 3: flag the client default an agent would get by omitting
        // contract_id. Only when it is still an active contract of this client, the same
        // check ContractResolver applies; a stale column marks nothing.
        $default = app(\App\Services\ContractResolver::class)->forClient((int) $this->clientId);
        $defaultId = $default->isResolved() && $default->rule === \App\Services\ContractResolver::RULE_CLIENT_DEFAULT
            ? $default->contract->id : null;

        return [
            'count' => $contracts->count(),
            'client_id' => $this->clientId,
            'contracts' => $contracts->map(fn (Contract $c) => [
                'id' => $c->id,
                'is_default' => $defaultId !== null && $c->id === $defaultId,
                'name' => $c->name,
                'type' => $c->type?->value,
                'type_label' => $c->type?->label(),
                'status' => $c->status?->value,
                'start_date' => $c->start_date?->toDateString(),
                'end_date' => $c->end_date?->toDateString(),
                'auto_renew' => (bool) $c->auto_renew,
                'has_sla' => $c->hasSla(),
                'assets_count' => $c->assets_count,
                'people_count' => $c->people_count,
                'licenses_count' => $c->licenses_count,
            ])->toArray(),
        ];
    }

    /**
     * get_contract — one contract's coverage detail, scoped to the client. Billing
     * terms and pricing stay held (see the PR design notes for the held list). The
     * one exception is the prepay block (card 3vhEBCDG, Charlie 2026-10-01): the
     * contract's prepay columns, read as stored, or null when the contract carries
     * no prepay (prepay_balance null — Contract::has_prepay).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function getContract(array $input): array
    {
        if (! $this->clientId) {
            return ['error' => 'No client context — cannot look up contract'];
        }

        $contractId = (int) ($input['contract_id'] ?? 0);
        if ($contractId <= 0) {
            return ['error' => 'contract_id is required'];
        }

        $contract = Contract::where('client_id', $this->clientId)
            ->withCount(['assets', 'people', 'licenses', 'profiles', 'documents'])
            ->find($contractId);

        if (! $contract) {
            return ['error' => 'Contract not found at this client'];
        }

        return [
            'id' => $contract->id,
            'client_id' => $contract->client_id,
            'name' => $contract->name,
            'type' => $contract->type?->value,
            'type_label' => $contract->type?->label(),
            'status' => $contract->status?->value,
            'status_label' => $contract->status?->label(),
            'start_date' => $contract->start_date?->toDateString(),
            'end_date' => $contract->end_date?->toDateString(),
            'term_length_months' => $contract->term_length_months,
            'auto_renew' => (bool) $contract->auto_renew,
            'is_expired' => $contract->is_expired,
            'cancelled_at' => $contract->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $contract->cancellation_reason,
            'has_sla' => $contract->hasSla(),
            'sla_terms' => $contract->sla_terms,
            'notes' => $contract->notes !== null ? mb_substr((string) $contract->notes, 0, 2000) : null,
            'assets_count' => $contract->assets_count,
            'people_count' => $contract->people_count,
            'licenses_count' => $contract->licenses_count,
            'profiles_count' => $contract->profiles_count,
            'documents_count' => $contract->documents_count,
            'prepay' => $this->contractPrepayBlock($contract),
            // #8526: the one pricing-adjacent exception — the SKU id only, no price.
            'portal_prepay_sku_id' => $contract->portal_prepay_sku_id !== null ? (int) $contract->portal_prepay_sku_id : null,
        ];
    }

    /**
     * list_contract_documents: the documents stored on one contract, scoped to
     * the client the same way get_contract is. A contract another client owns
     * gets get_contract's own refusal, so no count or filename leaks. Metadata
     * only: never disk_path, a URL or the file. Soft-deleted rows stay out
     * (the model's default scope).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function listContractDocuments(array $input): array
    {
        if (! $this->clientId) {
            return ['error' => 'No client context — cannot look up contract'];
        }

        $contractId = (int) ($input['contract_id'] ?? 0);
        if ($contractId <= 0) {
            return ['error' => 'contract_id is required'];
        }

        $contract = Contract::where('client_id', $this->clientId)->find($contractId);

        if (! $contract) {
            return ['error' => 'Contract not found at this client'];
        }

        $documents = ContractDocument::where('contract_id', $contract->id)
            ->orderBy('id')
            ->get(['id', 'original_filename', 'mime_type', 'file_size', 'summary_status']);

        return [
            'contract_id' => $contract->id,
            'count' => $documents->count(),
            'documents' => $documents->map(fn (ContractDocument $d) => [
                'id' => $d->id,
                'filename' => $d->original_filename,
                'mime' => $d->mime_type,
                'size' => $d->file_size,
                'summary_status' => $d->summary_status?->value,
            ])->values()->toArray(),
        ];
    }

    /**
     * get_contract_document: one document's stored extracted_text and
     * ai_summary, read as stored, except that a field that is missing, or holds
     * only the characters PHP's trim() strips (space, tab, newline, carriage
     * return, NUL, vertical tab), is returned as null with a note. A field
     * holding other whitespace, such as a form feed or a Unicode space, is
     * returned as text. The document's contract must belong to this
     * client; a missing document and another client's document get the same
     * refusal, so existence never leaks. No file bytes, no disk_path, no URL,
     * and no summarising: a missing summary is reported, never generated.
     * Both texts are capped at CONTRACT_DOCUMENT_TEXT_CAP characters and a cut
     * is labelled with the totals.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function getContractDocument(array $input): array
    {
        if (! $this->clientId) {
            return ['error' => 'No client context — cannot look up contract document'];
        }

        $documentId = (int) ($input['document_id'] ?? 0);
        if ($documentId <= 0) {
            return ['error' => 'document_id is required'];
        }

        $clientId = $this->clientId;
        $document = ContractDocument::whereHas('contract', fn ($q) => $q->where('client_id', $clientId))
            ->find($documentId);

        if (! $document) {
            return ['error' => 'Document not found at this client'];
        }

        $result = [
            'id' => $document->id,
            'contract_id' => $document->contract_id,
            'filename' => $document->original_filename,
            'mime' => $document->mime_type,
            'summary_status' => $document->summary_status?->value,
            'text_cap_chars' => self::CONTRACT_DOCUMENT_TEXT_CAP,
        ];

        $notes = [];
        foreach (['extracted_text' => 'document', 'ai_summary' => 'summary'] as $field => $whole) {
            $value = $document->{$field};
            if ($value === null || trim((string) $value) === '') {
                $result[$field] = null;
                $result[$field.'_truncated'] = false;
                $notes[] = $field === 'ai_summary'
                    ? 'This document has no AI summary: the stored field is missing or blank.'
                    : 'This document has no extracted text: the stored field is missing or blank.';

                continue;
            }

            $value = (string) $value;
            $total = mb_strlen($value);
            if ($total > self::CONTRACT_DOCUMENT_TEXT_CAP) {
                $cut = mb_substr($value, 0, self::CONTRACT_DOCUMENT_TEXT_CAP);
                $returned = mb_strlen($cut);
                $result[$field] = $cut;
                $result[$field.'_truncated'] = true;
                $result[$field.'_total_chars'] = $total;
                $result[$field.'_returned_chars'] = $returned;
                $notes[] = "{$field} is cut at {$returned} of {$total} characters; this is not the whole {$whole}.";
            } else {
                $result[$field] = $value;
                $result[$field.'_truncated'] = false;
            }
        }

        $result['notes'] = $notes;

        return $result;
    }

    /**
     * list_client_licenses — hard client-scoped read (mirrors list_client_contracts),
     * #8544. A closed list of keys per row: cost, minimum, vendor_ref and notes
     * columns are never read out. sync_stale is License::getSyncStaleAttribute(),
     * the same rule the licence view shows.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function listClientLicenses(array $input): array
    {
        if (! $this->clientId) {
            return ['error' => 'No client context — cannot list licenses'];
        }

        $licenses = License::where('client_id', $this->clientId)
            ->with(['licenseType', 'client', 'contracts'])
            ->orderBy('id')
            ->get();

        return [
            'count' => $licenses->count(),
            'client_id' => $this->clientId,
            'licenses' => $licenses->map(fn (License $l) => [
                'id' => $l->id,
                'quantity' => $l->quantity,
                'assigned_quantity' => $l->assigned_quantity,
                'scheduled_quantity' => $l->scheduled_quantity,
                'status' => $l->status,
                'vendor_status' => $l->vendor_status,
                'license_type_id' => $l->license_type_id,
                'license_type_name' => $l->licenseType?->name,
                'vendor' => $l->licenseType?->vendor,
                'vendor_sku_id' => $l->licenseType?->vendor_sku_id,
                'sku_id' => $l->licenseType?->sku_id !== null ? (int) $l->licenseType->sku_id : null,
                'synced_at' => $l->synced_at?->copy()->utc()->toIso8601ZuluString(),
                'is_manual' => $l->is_manual,
                'sync_stale' => $l->sync_stale,
                'contracts' => $l->contracts->map(fn (Contract $c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'assignment_source' => $c->pivot?->assignment_source,
                ])->values()->toArray(),
            ])->toArray(),
        ];
    }

    /**
     * get_sku — one SKU's selling price, prepaid minutes and portal promo fields
     * (#8526). SKUs are global: no client context is needed or applied. The
     * returned keys are a closed list; cost, vendor, accounting and sync columns
     * are never read out. Promo times are the stored UTC instants, as stored.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function getSku(array $input): array
    {
        $raw = $input['sku_id'] ?? null;
        $skuId = is_int($raw) || (is_string($raw) && ctype_digit($raw)) ? (int) $raw : 0;
        if ($skuId <= 0) {
            return ['error' => 'sku_id is required and must be a positive integer'];
        }

        $sku = Sku::find($skuId);
        if (! $sku) {
            return ['error' => 'SKU not found'];
        }

        $utc = static fn ($at): ?string => $at === null ? null : $at->copy()->utc()->toIso8601ZuluString();

        return [
            'id' => $sku->id,
            'name' => $sku->name,
            'unit_price' => (float) $sku->unit_price,
            'prepaid_time_minutes' => $sku->prepaid_time_minutes,
            'portal_promo_price' => $sku->portal_promo_price === null ? null : (float) $sku->portal_promo_price,
            'portal_promo_starts_at' => $utc($sku->portal_promo_starts_at),
            'portal_promo_ends_at' => $utc($sku->portal_promo_ends_at),
        ];
    }

    /**
     * The stored prepay columns of one contract, or null when it has no prepay.
     * Read as stored: nothing is recomputed from the ledger here. The unit is
     * named because the same columns hold hours or dollars (prepay_as_amount).
     *
     * @return array<string, mixed>|null
     */
    private function contractPrepayBlock(Contract $contract): ?array
    {
        if (! $contract->has_prepay) {
            return null;
        }

        $decimal = static fn ($v): ?float => $v === null ? null : (float) $v;
        $syncedAt = $contract->getAttribute('halo_prepay_synced_at');

        return [
            'unit' => $contract->prepay_as_amount ? 'dollars' : 'hours',
            'as_amount' => (bool) $contract->prepay_as_amount,
            'total' => $decimal($contract->prepay_total),
            'used' => $decimal($contract->prepay_used),
            'expired' => $decimal($contract->prepay_expired),
            'balance' => $decimal($contract->prepay_balance),
            'expiry_months' => $contract->prepay_expiry_months,
            'halo_prepay_synced_at' => $syncedAt !== null ? \Carbon\Carbon::parse($syncedAt)->toIso8601String() : null,
            'alert_threshold' => $decimal($contract->prepay_alert_threshold),
            'alert_notified_at' => $contract->prepay_alert_notified_at?->toIso8601String(),
            'auto_topup_enabled' => (bool) $contract->prepay_auto_topup_enabled,
            'auto_topup_qty' => $contract->prepay_auto_topup_qty,
        ];
    }

    /**
     * list_prepay_transactions — one contract's prepay ledger, newest first.
     * Staff-class: client_id is an optional fence threaded from the MCP boundary
     * ($this->clientId); when present it must own the contract or the read is
     * refused. Read-only: nothing is written, recalculated or reconciled.
     *
     * balance_after is the ledger's own running net (credits minus debits in the
     * contract's unit, the sum PrepayService::recalculateBalanceLocked() uses) in
     * date-then-id order. It is reported only when that net over the WHOLE ledger
     * equals the stored contracts.prepay_balance at its stored precision; when it
     * does not, every balance_after is null and the reply says so, rather than
     * printing a running balance that disagrees with the contract.
     *
     * The free-text description and note columns are not returned: the structured
     * ids carry what they summarise, and note is operator prose.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function listPrepayTransactions(array $input): array
    {
        $contractId = (int) ($input['contract_id'] ?? 0);
        if ($contractId <= 0) {
            return ['error' => 'contract_id is required'];
        }

        $contract = Contract::find($contractId);
        if (! $contract) {
            return ['error' => "Contract {$contractId} not found"];
        }

        if ($this->clientId !== null && (int) $contract->client_id !== (int) $this->clientId) {
            return ['error' => "Contract {$contractId} does not belong to client {$this->clientId}; refused"];
        }

        $limit = max(1, min((int) ($input['limit'] ?? 25), self::PREPAY_LEDGER_LIMIT_MAX));
        $asAmount = (bool) $contract->prepay_as_amount;
        $field = $asAmount ? 'amount' : 'hours';

        $base = PrepayTransaction::where('contract_id', $contract->id);
        $total = (clone $base)->count();

        $rows = (clone $base)
            ->with([
                'ticketNote' => fn ($q) => $q->withTrashed()->select(['id', 'ticket_id']),
                'phoneCall' => fn ($q) => $q->select(['id', 'ticket_id']),
            ])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        // Balance after: anchored on the ledger's own net, published only when
        // that net reproduces the stored balance (see the docblock).
        $ledgerNet = round((float) (clone $base)->sum($field), 4);
        $storedBalance = $contract->prepay_balance === null ? null : (float) $contract->prepay_balance;
        $reproduces = $storedBalance !== null
            && abs(round($ledgerNet, 2) - round($storedBalance, 2)) < 0.000001;

        $runningAfter = $ledgerNet;
        $out = [];
        foreach ($rows as $txn) {
            $value = $txn->{$field} === null ? 0.0 : (float) $txn->{$field};
            $out[] = [
                'id' => $txn->id,
                'date' => $txn->date?->toIso8601String(),
                'type' => $txn->source?->value,
                'type_label' => $txn->source?->label(),
                'is_credit' => $txn->source?->isCredit(),
                'hours' => $txn->hours === null ? null : (float) $txn->hours,
                'amount' => $txn->amount === null ? null : (float) $txn->amount,
                'balance_after' => $reproduces ? round($runningAfter, 4) : null,
                'invoice_id' => $txn->invoice_id,
                'invoice_number' => $txn->invoice_number,
                'ticket_note_id' => $txn->ticket_note_id,
                'phone_call_id' => $txn->phone_call_id,
                'ticket_id' => $txn->ticketNote?->ticket_id ?? $txn->phoneCall?->ticket_id,
                'user_id' => $txn->user_id,
                'expiry_date' => $txn->expiry_date?->toIso8601String(),
                'expired_transaction_id' => $txn->expired_transaction_id,
                'has_note' => $txn->note !== null && trim((string) $txn->note) !== '',
            ];
            $runningAfter -= $value;
        }

        return [
            'contract_id' => $contract->id,
            'client_id' => $contract->client_id,
            'has_prepay' => $contract->has_prepay,
            'unit' => $asAmount ? 'dollars' : 'hours',
            'stored_balance' => $storedBalance,
            'ledger_net' => $ledgerNet,
            'balance_after_available' => $reproduces,
            'balance_after_note' => $reproduces
                ? 'balance_after is the running ledger net in date order; the whole-ledger net equals the stored contract balance.'
                : 'balance_after is null: the whole-ledger net does not equal the stored contract balance (or the contract has no prepay), so no running balance is reported.',
            'count' => count($out),
            'total' => $total,
            'has_more' => $total > count($out),
            'limit' => $limit,
            'transactions' => $out,
        ];
    }

    /**
     * list_email_items — cross-client staff-class read (mirrors find_persons/
     * find_assets: client_id is an OPTIONAL filter resolved from $this->clientId,
     * never required). Metadata + body_preview only; full body_text is only
     * available via get_email_item. A woken Chet must be able to list
     * unlinked/unresolved items that have no client yet, so this deliberately
     * does not gate on $this->clientId the way the client-scoped tools above do.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function listEmailItems(array $input): array
    {
        $limit = max(1, min((int) ($input['limit'] ?? 25), 50));

        $query = Email::query()->orderByDesc('received_at');

        if (($d = trim((string) ($input['direction'] ?? ''))) !== '' && ($case = EmailDirection::tryFrom($d)) !== null) {
            $query->where('direction', $case);
        }

        if (! empty($input['unlinked'])) {
            $query->whereNull('ticket_id');
        }

        // client_id comes from the constructor-derived scope, not $input — the
        // MCP boundary strips client_id out of the raw arguments before dispatch
        // (see McpStaffController::callTool), so this must mirror findPersons()/
        // findAssets() rather than read $input['client_id'] directly.
        if ($this->clientId) {
            $query->where('client_id', $this->clientId);
        }

        if (($since = trim((string) ($input['since'] ?? ''))) !== '') {
            try {
                $query->where('received_at', '>=', \Carbon\Carbon::parse($since));
            } catch (\Throwable) {
                return ['error' => 'since must be a valid ISO-8601 timestamp'];
            }
        }

        $scope = 'emails:'.($this->clientId ?? 'staff').':'.hash('sha256', json_encode([
            $input['direction'] ?? null, ! empty($input['unlinked']), $input['since'] ?? null,
        ]));
        try {
            $page = \App\Support\HistoryPage::read($query, 'received_at', 'email', $scope, $input, $limit);
        } catch (\InvalidArgumentException $e) {
            return ['error' => $e->getMessage()];
        }
        $byId = $query->reorder()->whereIn('id', $page['ids'])->get()->keyBy('id');
        $items = collect($page['ids'])->map(fn ($id) => $byId->get($id))->filter()->values();

        return $page['metadata'] + [
            'count' => $items->count(),
            'email_items' => $items->map(fn (Email $e) => [
                'id' => $e->id,
                'direction' => $e->direction->value,
                'from_address' => $e->from_address,
                // Compact address lists: a caller must be able to tell an email
                // addressed to us from one where we are only a Cc (Tk3X8x1p).
                'to' => $e->recipientList('to_recipients', false),
                'cc' => $e->recipientList('cc_recipients', false),
                'subject' => $e->subject,
                'received_at' => $e->received_at?->toIso8601String(),
                'client_id' => $e->client_id,
                'ticket_id' => $e->ticket_id,
                'dismissed_at' => $e->dismissed_at?->toIso8601String(),
                'body_preview' => $e->body_preview,
            ])->toArray(),
        ];
    }

    /**
     * get_email_item — full email detail by id. Includes the
     * full body_text; only the by-id read exposes it, never the list.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function getEmailItem(array $input): array
    {
        $id = (int) ($input['email_id'] ?? 0);
        $emailQuery = Email::query();
        if ($this->clientId) {
            $emailQuery->where('client_id', $this->clientId);
        }
        $email = $id > 0 ? $emailQuery->find($id) : null;
        if (! $email) {
            return ['error' => 'Email item not found'];
        }

        return ['email_item' => [
            'id' => $email->id,
            'direction' => $email->direction->value,
            'from_address' => $email->from_address,
            'from_name' => $email->from_name,
            'to_recipients' => $email->recipientList('to_recipients'),
            'cc_recipients' => $email->recipientList('cc_recipients'),
            'subject' => $email->subject,
            'received_at' => $email->received_at?->toIso8601String(),
            'client_id' => $email->client_id,
            'person_id' => $email->person_id,
            'ticket_id' => $email->ticket_id,
            'dismissed_at' => $email->dismissed_at?->toIso8601String(),
            'body_text' => $email->body_text,
        ]];
    }

    /**
     * list_phone_calls — cross-client staff-class read, same shape as
     * listEmailItems(). Metadata only; the transcript is only available via
     * get_phone_call.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function listPhoneCalls(array $input): array
    {
        $limit = max(1, min((int) ($input['limit'] ?? 25), 50));

        $query = PhoneCall::query()->orderByDesc('started_at');

        if (($d = trim((string) ($input['direction'] ?? ''))) !== '' && ($case = CallDirection::tryFrom($d)) !== null) {
            $query->where('direction', $case);
        }

        if (! empty($input['unlinked'])) {
            // "Unlinked" means "an unhandled intake item", not merely
            // "ticket_id is null". A call a technician followed up on — in
            // particular one marked spam, which stamps followed_up_at AND
            // blocks the caller — is resolved, so it must not surface here as
            // a ticket candidate. This borrows the followed_up_at half of
            // PhoneCall::scopeUnfollowedUp() but deliberately NOT its
            // status IN (Missed, Voicemail) predicate: a completed unknown
            // call with no ticket is still an intake candidate here.
            $query->whereNull('ticket_id')->whereNull('followed_up_at');
        }

        // See listEmailItems() — client_id is the constructor-derived scope,
        // not a raw $input argument.
        if ($this->clientId) {
            $query->where('client_id', $this->clientId);
        }

        if (($ts = trim((string) ($input['transcription_status'] ?? ''))) !== '' && ($case = TranscriptionStatus::tryFrom($ts)) !== null) {
            $query->where('transcription_status', $case);
        }

        if (($since = trim((string) ($input['since'] ?? ''))) !== '') {
            try {
                $query->where('started_at', '>=', \Carbon\Carbon::parse($since));
            } catch (\Throwable) {
                return ['error' => 'since must be a valid ISO-8601 timestamp'];
            }
        }

        $calls = $query->limit($limit)->get();

        return [
            'count' => $calls->count(),
            'phone_calls' => $calls->map(fn (PhoneCall $c) => [
                'id' => $c->id,
                'direction' => $c->direction?->value,
                'from_number' => $c->from_number,
                'to_number' => $c->to_number,
                // The raw pair above is kept byte-for-byte for existing
                // readers. It is NOT literal from/to: on an outbound row
                // from_number is the number we dialled and to_number is our
                // own DID. These two say which number is the other party and
                // what kind of evidence it is. See PhoneCall::farEndNumber().
                'far_end_number' => $c->farEndNumber(),
                'far_end_provenance' => $c->farEndProvenance(),
                'status' => $c->status?->value,
                'started_at' => $c->started_at?->toIso8601String(),
                'duration' => $c->duration,
                'client_id' => $c->client_id,
                'ticket_id' => $c->ticket_id,
                // The spam-dismissal / follow-up marker. Returned so the agent
                // can SEE that a technician already resolved this call instead
                // of being structurally blind to it (see create_ticket_from_call,
                // which refuses a followed-up call).
                'followed_up_at' => $c->followed_up_at?->toIso8601String(),
                'transcription_status' => $c->transcription_status?->value,
            ])->toArray(),
        ];
    }

    /**
     * get_phone_call — full call detail by id. Includes the
     * transcription; only the by-id read exposes it, never the list.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function getPhoneCall(array $input): array
    {
        $id = (int) ($input['phone_call_id'] ?? 0);
        $callQuery = PhoneCall::query();
        if ($this->clientId) {
            $callQuery->where('client_id', $this->clientId);
        }
        $call = $id > 0 ? $callQuery->find($id) : null;
        if (! $call) {
            return ['error' => 'Phone call not found'];
        }

        return ['phone_call' => [
            'id' => $call->id,
            'direction' => $call->direction?->value,
            'from_number' => $call->from_number,
            'to_number' => $call->to_number,
            // Same pair as list_phone_calls, so a list-then-get read does not
            // lose the field it just relied on. See listPhoneCalls().
            'far_end_number' => $call->farEndNumber(),
            'far_end_provenance' => $call->farEndProvenance(),
            'status' => $call->status?->value,
            'started_at' => $call->started_at?->toIso8601String(),
            'duration' => $call->duration,
            'billable_minutes' => $call->billable_minutes,
            'billed_minutes' => $call->billedSeconds() === null ? null : $call->billedSeconds() / 60,
            'client_id' => $call->client_id,
            'person_id' => $call->person_id,
            'ticket_id' => $call->ticket_id,
            'transcription_status' => $call->transcription_status?->value,
            'transcription' => $call->transcription,
        ]];
    }

    // ── Invoicing reads (psa-ij59) ──

    /**
     * list_invoices — cross-client staff-class read, mirroring listEmailItems().
     *
     * Scope note: client_id is NOT read from $input. The MCP boundary lifts it out of
     * the raw arguments and into this executor's constructor scope before dispatch
     * (McpStaffController::callTool), so reading $input['client_id'] here would be
     * both dead and a scope-bypass shape. Omitted client => cross-client, which is
     * Charlie's ruling for this tool ("staff-wide, per-token grant").
     *
     * Exposes internal cost/margin, unlike its psa_read contract-tool neighbours.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function listInvoices(array $input): array
    {
        // max(1, …) guards the lower bound: Laravel's limit() treats a negative value
        // as "no limit", which would dump the whole cross-client invoice table.
        $limit = max(1, min((int) ($input['limit'] ?? 25), 50));

        $query = Invoice::query()->with(['client:id,name', 'contract:id,name']);

        if ($this->clientId) {
            $query->where('client_id', $this->clientId);
        }

        // psa-ij59.5: same failure class as the status bug — a malformed contract_id
        // was silently DROPPED, so a caller intending to scope to one contract got
        // every invoice the token can see, cost and margin included. On a cross-client
        // financial read a bad filter must error, never fall through to a wider result.
        if (array_key_exists('contract_id', $input) && $input['contract_id'] !== null && $input['contract_id'] !== '') {
            $raw = $input['contract_id'];
            $contractId = is_int($raw) ? $raw : (is_string($raw) && preg_match('/^[1-9][0-9]*$/', $raw) === 1 ? (int) $raw : 0);
            if ($contractId <= 0) {
                return ['error' => 'contract_id must be a positive integer'];
            }
            $query->where('contract_id', $contractId);
        }

        // psa-ij59.2 / .4: an unrecognised status must ERROR, never be silently
        // dropped. Ignoring it would widen a cross-client financial read to every
        // client's invoices — cost and margin included — while the caller believes
        // it filtered. 'overdue'/'outstanding' are REAL domain filters the web list
        // uses (InvoiceStatus::filterOptions, Invoice::scopeStatusFilter), so they
        // are plausible caller values and are supported here for web parity rather
        // than rejected.
        if (($status = trim((string) ($input['status'] ?? ''))) !== '') {
            $derived = ['outstanding', 'overdue'];
            if (! in_array($status, $derived, true) && InvoiceStatus::tryFrom($status) === null) {
                $valid = implode(', ', array_merge($derived, array_column(InvoiceStatus::cases(), 'value')));

                return ['error' => "status must be one of: {$valid}"];
            }
            $query->statusFilter($status);
        }

        // A malformed date must ERROR, never fall through to an unfiltered read.
        // Answering "not-a-date" with rows would silently ignore the caller's filter;
        // answering it with [] would read as "no invoices in that range" — both are
        // the confident-wrong-answer failure CLAUDE.md rule 3 exists to prevent.
        foreach ([['from', '>='], ['to', '<=']] as [$key, $op]) {
            $raw = trim((string) ($input[$key] ?? ''));
            if ($raw === '') {
                continue;
            }
            try {
                // Plain where(), not whereDate(): invoice_date is a DATE column with
                // an index (psa-ij59.2), and this mirrors the web invoice list.
                $query->where('invoice_date', $op, \Carbon\Carbon::parse($raw)->toDateString());
            } catch (\Throwable) {
                return ['error' => "{$key} must be a valid date (YYYY-MM-DD)"];
            }
        }

        $invoices = $query->orderByDesc('invoice_date')->orderByDesc('id')->limit($limit)->get();

        return [
            'count' => $invoices->count(),
            'client_id' => $this->clientId,
            'invoices' => $invoices->map(fn (Invoice $inv) => [
                'id' => $inv->id,
                'invoice_number' => $inv->invoice_number,
                'client_id' => $inv->client_id,
                'client_name' => $inv->client?->name,
                'contract_id' => $inv->contract_id,
                'contract_name' => $inv->contract?->name,
                'invoice_date' => $inv->invoice_date?->toDateString(),
                'due_date' => $inv->due_date?->toDateString(),
                'status' => $inv->status?->value,
                // Voided invoices carry zeroed live money (InvoiceVoidService) with
                // the originals in pre_void_*. Flagging it here — not just on
                // get_invoice — so a $0 row in a LIST cannot be read as "this
                // invoice was for nothing" either. original_total gives the billed
                // figure via the model's own display accessor.
                'is_void_with_snapshot' => $inv->isVoidWithSnapshot(),
                'reportable_subtotal' => $inv->subtotal,
                'reportable_tax' => $inv->tax,
                'reportable_total' => $inv->total,
                'original_total' => $inv->display_total,
                // Internal — never client-visible. Named in the tool description.
                'reportable_total_cost' => $inv->total_cost,
                'reportable_margin' => $inv->margin,
            ])->toArray(),
        ];
    }

    /**
     * get_invoice — one invoice with every line, in billing order.
     *
     * *** quantity_source IS THE AUDIT RECORD and must never be dropped. *** A
     * graduated line is expanded by BillingService into ONE LINE PER CONSUMED BAND,
     * so several lines legitimately share a description at different unit_prices;
     * quantity_source is what names the rate card that priced each one
     * ("[graduated: N bands]" / "[volume tier rate $X/GB]"). Order matters too — the
     * QBO push pairs lines by sort_order POSITION — so lines() is left in its own
     * ordering rather than re-sorted here.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function getInvoice(array $input): array
    {
        $id = (int) ($input['invoice_id'] ?? 0);
        $invoice = $id > 0
            ? Invoice::with(['client:id,name', 'contract:id,name', 'lines'])->find($id)
            : null;

        if (! $invoice) {
            return ['error' => 'Invoice not found'];
        }

        if ($this->clientId && $invoice->client_id !== $this->clientId) {
            return ['error' => 'Invoice not found'];
        }

        return [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'client_id' => $invoice->client_id,
            'client_name' => $invoice->client?->name,
            'contract_id' => $invoice->contract_id,
            'contract_name' => $invoice->contract?->name,
            'invoice_date' => $invoice->invoice_date?->toDateString(),
            'due_date' => $invoice->due_date?->toDateString(),
            'status' => $invoice->status?->value,
            // psa-ij59.3 — VOIDED INVOICES. InvoiceVoidService zeroes the live money
            // fields on void and snapshots the originals into pre_void_*, so that
            // aggregates exclude voided invoices structurally. Returning ONLY the
            // zeroed values would answer "what was on this invoice?" with a
            // detailed-looking $0 and let an agent misreport a real historical bill.
            // So we mirror the staff web detail exactly: reportable_* is the live
            // (zeroed) value that counts toward revenue, original_* is what was
            // billed, and is_void_with_snapshot says which reading applies. The
            // original_* values come from the model's own display_* accessors rather
            // than being re-derived here.
            'is_void_with_snapshot' => $invoice->isVoidWithSnapshot(),
            'reportable_subtotal' => $invoice->subtotal,
            'reportable_tax' => $invoice->tax,
            'reportable_total' => $invoice->total,
            'reportable_total_cost' => $invoice->total_cost,
            'reportable_margin' => $invoice->margin,
            'original_subtotal' => $invoice->display_subtotal,
            'original_tax' => $invoice->display_tax,
            'original_total' => $invoice->display_total,
            'original_total_cost' => $invoice->display_total_cost,
            'original_margin' => $invoice->display_margin,
            'lines' => $invoice->lines->map(fn (InvoiceLine $line) => [
                'id' => $line->id,
                'sort_order' => $line->sort_order,
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unit_price' => $line->unit_price,
                'reportable_amount' => $line->amount,
                'reportable_cost_amount' => $line->cost_amount,
                'original_amount' => $line->display_amount,
                'original_cost_amount' => $line->display_cost_amount,
                'unit_cost' => $line->unit_cost,
                'is_taxable' => (bool) $line->is_taxable,
                'prepaid_time_minutes' => $line->prepaid_time_minutes,
                'quantity_source' => $line->quantity_source,
            ])->toArray(),
        ];
    }

    // ── Recurring billing profile reads (psa-recurring-reads) ──

    /**
     * Cross-client staff-class reads over the recurring billing profiles that feed
     * `billing:generate`. Requested by Chet 2026-08-31 behind Charlie's ask to review
     * every profile before the automatic run; no MCP tool reached
     * RecurringInvoiceProfile at all before this.
     *
     * *** SCOPE NOTE, same shape as listInvoices(): client_id is NOT read from
     * $input. *** The MCP boundary lifts it out of the raw arguments into this
     * executor's constructor scope before dispatch (McpStaffController::callTool),
     * so reading $input['client_id'] here would be both dead and a scope-bypass
     * shape. A profile has no client_id column of its own — it hangs off
     * contract.client_id — so every scope filter here goes through the contract.
     *
     * *** THE DUE PREDICATE IS BORROWED, NEVER RE-DERIVED. *** Everything that
     * answers "what bills next" runs RecurringInvoiceProfile::due() — the exact
     * scope GenerateRecurringInvoices uses. A second, hand-written copy of
     * "active + next_run_date <= today + active PSA-billed contract" is how a
     * review tool starts disagreeing with the generator it exists to preview.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function listRecurringProfiles(array $input): array
    {
        // max(1, …) guards the lower bound: Laravel's limit() reads a negative
        // value as "no limit", which would dump every client's billing cadence.
        $limit = max(1, min((int) ($input['limit'] ?? 50), 200));

        $query = RecurringInvoiceProfile::query()
            ->with(['contract:id,name,client_id,status,billing_source', 'contract.client:id,name'])
            ->withCount('lines');

        $this->scopeRecurringProfilesToClient($query);

        if ($this->boolArgument($input, 'due_only')) {
            $query->due();
        }

        if ($this->boolArgument($input, 'active_only')) {
            $query->where('is_active', true);
        }

        // Counted BEFORE the limit, from its own query, so "there are more than you
        // are looking at" is a measurement rather than an inference off the row
        // count we happened to return.
        $matching = (clone $query)->count();

        $profiles = $query->orderBy('next_run_date')->orderBy('id')->limit($limit)->get();

        // The due set is resolved once, under the same client scope, so is_due on a
        // row means exactly what the generator means by it.
        $dueIds = array_flip($this->dueProfileIds());

        return [
            'count' => $profiles->count(),
            'matching_total' => $matching,
            'truncated' => $matching > $profiles->count(),
            'client_id' => $this->clientId,
            'today' => today()->toDateString(),
            'profiles' => $profiles->map(fn (RecurringInvoiceProfile $p) => array_merge(
                $this->shapeRecurringProfile($p),
                [
                    'line_count' => (int) ($p->lines_count ?? 0),
                    'is_due' => isset($dueIds[$p->id]),
                ],
            ))->toArray(),
        ];
    }

    /**
     * get_recurring_profile — one profile with every line, in billing order.
     *
     * *** THIS IS THE TOOL THAT CARRIES INTERNAL COST DATA. *** unit_cost_override
     * and pricing_tiers are the rate cards behind a line; they are never shown to a
     * client. The tool description names them outright for the same reason
     * get_invoice names cost and margin — a granter has to be able to see what the
     * grant hands over.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function getRecurringProfile(array $input): array
    {
        $profile = $this->findScopedRecurringProfile($input, ['contract.client', 'lines.sku:id,name,prepaid_time_minutes', 'lines.licenseTypeSetRows']);

        if (is_array($profile)) {
            return $profile;
        }

        return array_merge($this->shapeRecurringProfile($profile), [
            'notes' => $profile->notes,
            'line_count' => $profile->lines->count(),
            'is_due' => in_array($profile->id, $this->dueProfileIds(), true),
            'lines' => $profile->lines->map(fn (RecurringInvoiceProfileLine $line) => [
                'id' => $line->id,
                'sort_order' => $line->sort_order,
                'description' => $line->description,
                'sku_id' => $line->sku_id,
                'sku_name' => $line->sku?->name,
                'quantity_type' => $line->quantity_type?->value,
                'quantity_type_label' => $line->quantity_type?->label(),
                'fixed_quantity' => $line->fixed_quantity,
                'license_type_id' => $line->license_type_id,
                'usage_license_type_id' => $line->usage_license_type_id,
                'base_license_type_id' => $line->base_license_type_id,
                // The stored licence-type sets (card peem3qD2, PR3). Billing
                // counts only the set(s) the line's quantity type reads: the
                // count set for Per License Type and Per Reseller License
                // Type, usage and base for Overage, none for other types;
                // the figure is purchased quantity summed across that set.
                // The scalar fields above hold each set's first member.
                'license_type_ids' => $line->licenseTypeSet('count'),
                'usage_license_type_ids' => $line->licenseTypeSet('usage'),
                'base_license_type_ids' => $line->licenseTypeSet('base'),
                'included_per_base_unit' => $line->included_per_base_unit,
                'overage_divisor' => $line->overage_divisor,
                'unit_price' => $line->unit_price,
                // The NORMALIZED tiers, not the raw column: TieredPricing::normalize
                // is what priceLineSegments() actually prices against, so a reviewer
                // reading this sees the bands that will be applied rather than
                // whatever shape happens to be stored.
                'pricing_tiers' => $line->pricingTiers(),
                'is_tiered' => $line->isTiered(),
                // How the tiers price a quantity: graduated (each band at its
                // own rate) or volume (the whole quantity at the covering
                // tier's rate). Ignored on untiered lines, which bill flat (or
                // by the SKU's volume card for backup storage) whatever this says.
                'pricing_mode' => $line->pricingMode()->value,
                // Internal — never client-visible. Named in the tool description.
                'unit_cost_override' => $line->unit_cost_override,
                'prepaid_time_override' => $line->prepaid_time_override,
                'is_taxable' => (bool) $line->is_taxable,
                'updated_at' => $line->updated_at?->toIso8601String(),
            ])->toArray(),
        ]);
    }

    /**
     * preview_recurring_invoice — what a profile WILL bill, before it bills.
     *
     * Two shapes, and exactly one must be chosen:
     *  - profile_id: one profile, whether or not it is due.
     *  - due_only=true: the whole run, mirroring `billing:generate --dry-run` —
     *    the piece that turns a per-profile check into a whole-run review
     *    (Chet's framing, and the highest-value shape of the request).
     *
     * Neither is defaulted. Defaulting to the sweep would let a caller who
     * fat-fingered profile_id get a cross-client render of the entire billing run;
     * defaulting to nothing would answer a whole-run question with one profile.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function previewRecurringInvoice(array $input): array
    {
        $dueOnly = $this->boolArgument($input, 'due_only');
        $hasProfileId = array_key_exists('profile_id', $input)
            && $input['profile_id'] !== null
            && $input['profile_id'] !== '';

        if ($dueOnly && $hasProfileId) {
            return ['error' => 'Pass either profile_id (one profile) or due_only=true (the whole due run), not both.'];
        }

        if (! $dueOnly && ! $hasProfileId) {
            return ['error' => 'Pass profile_id to preview one profile, or due_only=true to preview every due profile (the billing:generate --dry-run sweep).'];
        }

        if ($hasProfileId) {
            $profile = $this->findScopedRecurringProfile($input, ['contract.client', 'lines.sku.backupStorageTiers']);

            if (is_array($profile)) {
                return $profile;
            }

            $preview = $this->previewOneRecurringProfile($profile);

            return array_merge(['today' => today()->toDateString()], $preview);
        }

        // max(1, …) as above; the cap is deliberately generous because a truncated
        // billing-run preview is a wrong answer to "what bills tomorrow", not a
        // shorter one — and truncation is reported loudly below rather than left
        // for the caller to notice.
        $limit = max(1, min((int) ($input['limit'] ?? 100), 250));

        $query = RecurringInvoiceProfile::query()
            ->due()
            ->with(['contract.client', 'lines.sku.backupStorageTiers']);

        $this->scopeRecurringProfilesToClient($query);

        $dueTotal = (clone $query)->count();
        $profiles = $query->orderBy('next_run_date')->orderBy('id')->limit($limit)->get();

        $previews = [];
        $billableSubtotal = 0.0;
        $skippedCount = 0;
        $errorCount = 0;

        foreach ($profiles as $profile) {
            $preview = $this->previewOneRecurringProfile($profile);
            $previews[] = $preview;

            if (isset($preview['error'])) {
                // Neither billable nor would_skip. Counted on its own so the
                // categories still reconcile against previewed.
                $errorCount++;

                continue;
            }

            if ($preview['would_skip']) {
                $skippedCount++;

                continue;
            }

            $billableSubtotal += (float) $preview['subtotal'];
        }

        $truncated = $dueTotal > count($previews);

        $result = [
            'today' => today()->toDateString(),
            'client_id' => $this->clientId,
            'due_total' => $dueTotal,
            'previewed' => count($previews),
            'truncated' => $truncated,
            // THREE categories, counted separately so none has to be told apart by
            // subtraction, and so they reconcile against previewed:
            //   previewed = would_skip_count + error_count + the profiles behind
            //   billable_subtotal.
            // would_skip profiles are excluded from the billable total on purpose —
            // that is the figure the run will actually invoice. An errored profile
            // is excluded too, but it is NOT a would_skip: folding the two together
            // (or dropping errors entirely) makes an understated subtotal read as a
            // complete run total.
            'would_skip_count' => $skippedCount,
            'error_count' => $errorCount,
            'billable_subtotal' => round($billableSubtotal, 2),
            'previews' => $previews,
        ];

        $warnings = [];

        if ($truncated) {
            $warnings[] = 'Only '.count($previews)." of {$dueTotal} due profiles were previewed (limit {$limit}). "
                .'billable_subtotal covers the previewed profiles ONLY and is NOT the total of the billing run. '
                .'Raise limit, or scope with client_id, before reading this as a whole-run figure.';
        }

        if ($errorCount > 0) {
            $warnings[] = $errorCount.' of the '.count($previews).' previewed profiles could not be priced (each carries an error). '
                .'They are counted in error_count, NOT in would_skip_count, and contribute nothing to billable_subtotal — '
                .'so billable_subtotal understates the run by whatever those profiles would have billed.';
        }

        if ($warnings !== []) {
            $result['warning'] = implode(' ', $warnings);
        }

        return $result;
    }

    /**
     * One profile through BillingService::previewInvoice, with the link that
     * previewInvoice itself assumes checked first.
     *
     * previewInvoice() dereferences $profile->contract->client unguarded. Contract
     * and Client are both soft-deleting models, so a profile left behind by a
     * deleted contract turns a read into a 500. Refuse it by name instead: a
     * profile that cannot be priced is a real finding for a pre-run review, and it
     * must not take the rest of a sweep down with it.
     *
     * That guarantee is the whole method, not just the orphan case, so the pricing
     * call itself is wrapped too — ANY throw comes back as this profile's 'error'
     * key, never as a failed sweep.
     *
     * @return array<string, mixed>
     */
    private function previewOneRecurringProfile(RecurringInvoiceProfile $profile): array
    {
        $header = [
            'profile_id' => $profile->id,
            'profile_name' => $profile->name,
            'contract_id' => $profile->contract_id,
            'client_id' => $profile->contract?->client_id,
            'client_name' => $profile->contract?->client?->name,
            'is_active' => (bool) $profile->is_active,
            'next_run_date' => $profile->next_run_date?->toDateString(),
            'last_run_date' => $profile->last_run_date?->toDateString(),
        ];

        if ($profile->contract === null || $profile->contract->client === null) {
            return array_merge($header, [
                'error' => $profile->contract === null
                    ? "Profile {$profile->id} has no contract (deleted); it cannot be priced."
                    : "Profile {$profile->id}'s contract {$profile->contract_id} has no client (deleted); it cannot be priced.",
            ]);
        }

        try {
            $preview = app(BillingService::class)->previewInvoice($profile);
        } catch (\Throwable $e) {
            // The null-contract check above is only the failure this method knows by
            // name. Every other unpriceable state the due() scope admits — a zero
            // overage_divisor, a line pointing at a deleted license type, a sku whose
            // tier rows have gone — reaches here, and on a sweep it must stay a
            // finding about ONE profile rather than a 500 that costs the caller the
            // other 200 due profiles the night before the run.
            // Bound the vendor/driver text at 200 chars, as every other \Throwable
            // arm in this executor does: a QueryException message carries the failing
            // SQL and its bound parameters, and on a sweep this string is returned
            // once PER PROFILE into the tool result, the agent's context and the
            // audit log.
            $reason = mb_substr($e->getMessage(), 0, 200);

            Log::warning("[MCP] preview_recurring_invoice: profile {$profile->id} could not be priced: ".$reason);

            return array_merge($header, [
                'error' => "Profile {$profile->id} could not be priced: ".$reason,
            ]);
        }

        return array_merge($header, [
            'invoice_date' => $preview['invoice_date'],
            'due_date' => $preview['due_date'],
            'subtotal' => $preview['subtotal'],
            'total_prepaid_minutes' => $preview['total_prepaid_minutes'],
            // TRUE means this profile produces NO invoice on the run. A would_skip
            // profile still renders its lines here — that is the point of a preview
            // — so never read a populated lines array as "this will bill".
            'would_skip' => (bool) $preview['would_skip'],
            'effective_skip_zero_invoices' => $profile->shouldSkipZeroInvoices(),
            // quantity_source is the audit record naming which rate card priced the
            // line, and a graduated line arrives as ONE ROW PER BAND — several rows
            // legitimately share a description at different unit prices. Same shape
            // as get_invoice, because it comes from the same pricing path.
            'lines' => $preview['lines'],
        ]);
    }

    /**
     * The profile header shared by the list and detail reads.
     *
     * updated_at is carried on the profile AND as the newest updated_at across its
     * lines (lines_updated_at), because that pair is the point of the request: an
     * edit made after the last run — including one that only touched a LINE, which
     * never moves the profile's own timestamp — is otherwise invisible until it
     * bills.
     *
     * @return array<string, mixed>
     */
    private function shapeRecurringProfile(RecurringInvoiceProfile $profile): array
    {
        $linesUpdatedAt = $profile->relationLoaded('lines')
            ? $profile->lines->max('updated_at')
            : $profile->lines()->max('updated_at');

        return [
            'id' => $profile->id,
            'name' => $profile->name,
            'contract_id' => $profile->contract_id,
            'contract_name' => $profile->contract?->name,
            'contract_status' => $profile->contract?->status?->value,
            'contract_billing_source' => $profile->contract?->billing_source?->value,
            'client_id' => $profile->contract?->client_id,
            'client_name' => $profile->contract?->client?->name,
            'is_active' => (bool) $profile->is_active,
            'billing_period' => $profile->billing_period?->value,
            'billing_day' => $profile->billing_day,
            'payment_terms_days' => $profile->payment_terms_days,
            'next_run_date' => $profile->next_run_date?->toDateString(),
            'last_run_date' => $profile->last_run_date?->toDateString(),
            // Raw NULL means "inherit the billing_skip_zero_invoices setting", which
            // is not the same answer as false. Both are returned so a reviewer never
            // has to guess which one the run will use.
            'skip_zero_invoices' => $profile->skip_zero_invoices === null
                ? null
                : (bool) $profile->skip_zero_invoices,
            'effective_skip_zero_invoices' => $profile->shouldSkipZeroInvoices(),
            'auto_push_mode' => $profile->auto_push_mode?->value,
            'updated_at' => $profile->updated_at?->toIso8601String(),
            'lines_updated_at' => $linesUpdatedAt
                ? \Carbon\Carbon::parse($linesUpdatedAt)->toIso8601String()
                : null,
        ];
    }

    /**
     * Resolve profile_id under the caller's scope.
     *
     * Returns the model, or an error array ready to hand back. A profile outside
     * the caller's client scope answers 'not found' — the same wording as one that
     * does not exist — so a fenced caller cannot probe for other clients' profile
     * ids by telling the two apart. Mirrors getInvoice().
     *
     * @param  array<string, mixed>  $input
     * @param  array<int, string>  $with
     * @return RecurringInvoiceProfile|array<string, mixed>
     */
    private function findScopedRecurringProfile(array $input, array $with): RecurringInvoiceProfile|array
    {
        $id = (int) ($input['profile_id'] ?? 0);

        if ($id <= 0) {
            return ['error' => 'profile_id must be a positive integer'];
        }

        $profile = RecurringInvoiceProfile::with($with)->find($id);

        if (! $profile) {
            return ['error' => 'Recurring profile not found'];
        }

        if ($this->clientId && $profile->contract?->client_id !== $this->clientId) {
            return ['error' => 'Recurring profile not found'];
        }

        return $profile;
    }

    /**
     * The ids the generator would pick up right now, under the caller's scope.
     *
     * @return array<int, int>
     */
    private function dueProfileIds(): array
    {
        $query = RecurringInvoiceProfile::query()->due();
        $this->scopeRecurringProfilesToClient($query);

        return $query->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * A profile carries no client_id of its own; the scope lives on its contract.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<RecurringInvoiceProfile>  $query
     */
    private function scopeRecurringProfilesToClient($query): void
    {
        if ($this->clientId) {
            $query->whereHas('contract', fn ($q) => $q->where('client_id', $this->clientId));
        }
    }

    /**
     * A boolean flag from MCP arguments, which arrive as JSON but also, from some
     * clients, as the strings "true"/"false". "false" is the one that matters:
     * PHP's (bool) cast reads the non-empty string "false" as TRUE, which on
     * due_only would silently turn a one-profile question into a whole-run
     * cross-client sweep.
     *
     * @param  array<string, mixed>  $input
     */
    private function boolArgument(array $input, string $key): bool
    {
        $raw = $input[$key] ?? false;

        if (is_string($raw)) {
            return in_array(mb_strtolower(trim($raw)), ['1', 'true', 'yes', 'on'], true);
        }

        return (bool) $raw;
    }

    /**
     * psa-gq7by: read-only visibility over the staged/held action lane, so a
     * caller can see what it proposed that a human has not decided yet instead
     * of guessing or re-proposing.
     *
     * PENDING is CockpitQuery::PENDING_STATES — the SAME set behind the cockpit
     * badge — so this answer can never drift from what the human is looking at.
     *
     * Metadata ONLY: proposed_content is client-facing draft text that belongs in
     * the cockpit approval UI, not in a status read, so it is never emitted.
     * pending_total is counted inside the caller's own scope (not globally), so a
     * client-fenced caller learns nothing about other clients' queues.
     */
    private function getStagedActionStatus(array $input): array
    {
        if (array_key_exists('run_id', $input)) {
            if (! is_int($input['run_id']) || $input['run_id'] < 1
                || array_intersect(array_keys($input), ['state', 'action_type', 'ticket_id', 'limit'])) {
                return ['error' => 'Detail requires a positive integer run_id without listing filters.'];
            }

            return app(\App\Services\Cipp\Offboarding\OffboardingStatus::class)->detail($input['run_id'], $this->clientId);
        }
        $scoped = TechnicianRun::query()->whereIn('state', CockpitQuery::PENDING_STATES);

        // client_id is the constructor-derived scope, never a raw $input argument.
        if ($this->clientId) {
            $scoped->where('client_id', $this->clientId);
        }

        $pendingTotal = (clone $scoped)->count();

        if (($state = $input['state'] ?? null) !== null) {
            if (! in_array($state, CockpitQuery::PENDING_STATES, true)) {
                return ['error' => 'state must be one of: '.implode(', ', CockpitQuery::PENDING_STATES)];
            }
            $scoped->where('state', $state);
        }

        if ($actionType = $input['action_type'] ?? null) {
            $scoped->where('action_type', (string) $actionType);
        }

        if ($ticketId = $input['ticket_id'] ?? null) {
            $scoped->where('ticket_id', (int) $ticketId);
        }

        $limit = max(1, min((int) ($input['limit'] ?? 25), 50));

        $rows = $scoped->with(['ticket:id,subject', 'client:id,name'])
            ->orderBy('created_at')
            ->limit($limit)
            ->get()
            ->map(fn (TechnicianRun $run) => [
                'id' => $run->id,
                'action_type' => $run->action_type,
                'state' => $run->state->value,
                'ticket_id' => $run->ticket_id,
                'ticket_subject' => $run->ticket?->subject,
                'client_id' => $run->client_id,
                'client' => $run->client?->name,
                'confidence' => $run->confidence,
                'drafted_by' => $run->drafterDisplayName(),
                'created_at' => $run->created_at?->toIso8601String(),
                // Only meaningful for the offline-queue lane; null elsewhere.
                'expires_at' => $run->expires_at?->toIso8601String(),
                'coalesce_count' => $run->coalesce_count,
            ])->toArray();

        return [
            'pending_total' => $pendingTotal,
            'count' => count($rows),
            'staged_actions' => $rows,
        ];
    }

    /**
     * list_mislinked_assets — READ-ONLY cross-client mislink sweep. Cross-client
     * staff-class read: $this->clientId is an OPTIONAL filter (per-client when
     * set, fleet-wide when null), mirroring listPhoneCalls/listEmailItems. An
     * OMITTED client_id is a deliberate fleet-wide sweep and stays one: breadth
     * here is bounded by the explicit token grant (PSA_READ_TOOLS — a legacy
     * full-surface token cannot reach this tool at all), not by whether the
     * argument happened to be supplied.
     *
     * Corrected 2026-07-31: this block used to state that the boundary
     * "collapses a malformed client_id to null (fleet-wide)" as though that were
     * a safety property. It is not one HERE. Collapsing to null is safe wherever
     * null means GLOBAL-ONLY scope — less reach. On this tool null means
     * FLEET-WIDE cross-client — more reach. Same rule, inverted consequence: a
     * caller that typo'd its scope was handed every client's rows. The boundary
     * now REFUSES a present-but-malformed client_id for this tool rather than
     * collapsing it (McpStaffController::SCOPE_WIDENING_READ_TOOLS). The finder
     * still additionally fails closed when a positive scope does not resolve.
     *
     * Delegates all detection to MislinkedAssetFinder — this handler only threads
     * scope + passthrough options and never writes.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function listMislinkedAssets(array $input): array
    {
        return app(\App\Services\Assets\MislinkedAssetFinder::class)->find(
            $this->clientId,
            (bool) ($input['include_inactive'] ?? false),
            (int) ($input['limit'] ?? \App\Services\Assets\MislinkedAssetFinder::DEFAULT_LIMIT),
        );
    }

    /**
     * A failed NinjaRMM or Level read, for the AI. A switched-off integration is the
     * PSA's own refusal and is named; anything else is the fixed sentence.
     *
     * @return array{error: string}
     */
    private function rmmFailure(bool $enabled, string $vendor, \Throwable $e): array
    {
        return ['error' => $enabled ? ErrorSummary::forModel($this->tool, $e) : "{$vendor} integration is switched off"];
    }

    // ── NinjaRMM Tools ──

    private function ninjaSearchDevices(array $input): array
    {
        if (! $this->clientId) {
            return ['error' => 'No client context — cannot search devices'];
        }

        $query = $input['query'] ?? '';
        $limit = min($input['limit'] ?? 20, 50);

        if (! $query) {
            return ['error' => 'query is required'];
        }

        $ninjaOrgId = $this->client?->ninja_org_id;
        if (! $ninjaOrgId) {
            return ['error' => 'Client has no NinjaRMM organization mapping'];
        }

        try {
            $results = app(NinjaClient::class)->get('/v2/devices/search', ['q' => $query, 'limit' => $limit]);
        } catch (\Throwable $e) {
            Log::warning('[Assistant] NinjaRMM search failed', ['error' => $e->getMessage()]);

            return $this->rmmFailure(NinjaConfig::isEnabled(), 'NinjaRMM', $e);
        }

        // Search endpoint wraps results: {"query": "...", "devices": [...]}
        $deviceList = $results['devices'] ?? $results;

        // CLIENT-SCOPED: filter to devices belonging to this client's Ninja org
        $devices = array_values(array_filter($deviceList, function ($device) use ($ninjaOrgId) {
            return ($device['organizationId'] ?? null) == $ninjaOrgId;
        }));

        return array_slice($devices, 0, $limit);
    }

    private function ninjaGetDevice(array $input): array
    {
        $deviceId = $input['device_id'] ?? null;
        if (! $deviceId) {
            return ['error' => 'device_id is required'];
        }

        if (! $this->verifyNinjaDeviceScope($deviceId)) {
            return ['error' => 'Device not found or belongs to a different client'];
        }

        try {
            return app(NinjaClient::class)->getDeviceDetail($deviceId);
        } catch (\Throwable $e) {
            Log::warning('[Assistant] NinjaRMM device query failed', ['device_id' => $deviceId, 'error' => $e->getMessage()]);

            return $this->rmmFailure(NinjaConfig::isEnabled(), 'NinjaRMM', $e);
        }
    }

    private function ninjaGetDeviceSub(array $input, string $subResource): array
    {
        $deviceId = $input['device_id'] ?? null;
        if (! $deviceId) {
            return ['error' => 'device_id is required'];
        }

        if (! $this->verifyNinjaDeviceScope($deviceId)) {
            return ['error' => 'Device not found or belongs to a different client'];
        }

        try {
            return app(NinjaClient::class)->get("/v2/device/{$deviceId}/{$subResource}");
        } catch (\Throwable $e) {
            Log::warning('[Assistant] NinjaRMM sub-resource query failed', ['device_id' => $deviceId, 'sub' => $subResource, 'error' => $e->getMessage()]);

            return $this->rmmFailure(NinjaConfig::isEnabled(), 'NinjaRMM', $e);
        }
    }

    private function verifyNinjaDeviceScope(int $ninjaDeviceId): bool
    {
        if (! $this->clientId) {
            return false;
        }

        return Asset::where('client_id', $this->clientId)
            ->where('ninja_id', $ninjaDeviceId)
            ->exists();
    }

    // ── Level RMM Tools ──

    private function levelGetDevice(array $input): array
    {
        $deviceId = $input['device_id'] ?? null;
        if (! $deviceId) {
            return ['error' => 'device_id is required'];
        }

        if (! $this->verifyLevelDeviceScope($deviceId)) {
            return ['error' => 'Device not found or belongs to a different client'];
        }

        try {
            return app(LevelClient::class)->getDevice($deviceId);
        } catch (\Throwable $e) {
            Log::warning('[Assistant] Level device query failed', ['device_id' => $deviceId, 'error' => $e->getMessage()]);

            return $this->rmmFailure(LevelConfig::isEnabled(), 'Level', $e);
        }
    }

    private function verifyLevelDeviceScope(string $levelDeviceId): bool
    {
        if (! $this->clientId) {
            return false;
        }

        return Asset::where('client_id', $this->clientId)
            ->where('level_id', $levelDeviceId)
            ->exists();
    }

    // ── Mesh Tools ──

    // Card 6abdcac2: both Mesh reads live in App\Services\Mesh\MeshReadTools, shared
    // with the triage loop, so the client binding cannot drift between surfaces.

    private function meshSearchLogs(array $input): array
    {
        return app(MeshReadTools::class)->search($this->client, $this->clientId, $input, '[Assistant]');
    }

    private function meshGetEvents(array $input): array
    {
        return app(MeshReadTools::class)->events($this->client, $this->clientId, $input, '[Assistant]');
    }

    // ── CIPP Tools ──
    //
    // The CIPP tool bodies live in the shared App\Services\Cipp\HandlesCippTools
    // trait. The Assistant sources the tenant filter from $this->client, tags its
    // CIPP failure logs [Assistant], and overrides cippMcpRelay() below to try the
    // CIPP MCP relay when it is enabled, falling back to the direct CippClient path
    // when it is not, or when the relay cannot sign in.

    protected function cippScopeClient(): ?Client
    {
        return $this->client;
    }

    protected function cippLogPrefix(): string
    {
        return '[Assistant]';
    }

    protected function cippMcpRelay(string $toolName, array $input, ?float $deadline): ?array
    {
        if ($toolName === 'cipp_compare_user_access') {
            return null;
        }

        // MCP is the primary transport whenever the relay is switched on. Each
        // `return null` below hands this call to the REST body in HandlesCippTools.
        // The three taken because MCP was switched on but unusable (settings that
        // cannot be read, MCP not configured, a failed sign-in) are logged; the
        // plain relay-off case is not.
        try {
            $relayEnabled = CippConfig::isMcpRelayEnabled();
        } catch (\Throwable $e) {
            // e.g. cipp_mcp_client_secret no longer decrypts under this APP_KEY.
            Log::warning('[Assistant] CIPP MCP relay settings could not be read; serving the read over the REST API', [
                'tool' => $toolName,
                'error' => mb_substr($e->getMessage(), 0, 300),
            ]);

            return null;
        }

        if (! $relayEnabled) {
            if (CippConfig::isEnabled()
                && \App\Models\Setting::getValue('cipp_mcp_enabled', '0') === '1'
                && ! CippConfig::isMcpConfigured()) {
                Log::warning('[Assistant] CIPP MCP relay is switched on but not configured (MCP client id/secret, API URL or tenant id missing); serving the read over the REST API', [
                    'tool' => $toolName,
                ]);
            }

            return null;
        }

        try {
            return app(CippMcpToolRelay::class)->execute($toolName, $input, $this->client, $this->clientId, $deadline);
        } catch (CippMcpAuthException $e) {
            // The MCP transport could not sign in, so CIPP did not run the query. Every
            // tool the relay maps also has a REST body in HandlesCippTools, and
            // returning null sends this call there. The upstream sign-in error
            // (e.g. an AADSTS code) goes to the log, not to the caller: it
            // describes our credentials, not the tenant's data.
            Log::warning('[Assistant] CIPP MCP relay could not sign in; serving the read over the REST API', [
                'tool' => $toolName,
                'error' => mb_substr($e->getMessage(), 0, 300),
            ]);

            return null;
        }
    }
}
