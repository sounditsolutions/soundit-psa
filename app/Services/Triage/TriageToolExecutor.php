<?php

namespace App\Services\Triage;

use App\Enums\TicketCategoryChangeSource;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Models\Asset;
use App\Models\Person;
use App\Models\TacticalAsset;
use App\Models\Ticket;
use App\Models\TicketCategory;
use App\Models\TicketCategoryChangeLog;
use App\Models\TicketNote;
use App\Services\Cipp\HandlesCippTools;
use App\Services\Comet\CometClient;
use App\Services\Comet\CometClientScope;
use App\Services\Comet\CometJobService;
use App\Services\ControlD\ControlDAnalyticsClient;
use App\Services\ControlD\ControlDClient;
use App\Services\Level\LevelClient;
use App\Services\Mesh\MeshReadTools;
use App\Services\Ninja\NinjaClient;
use App\Services\Tactical\TacticalClient;
use App\Services\Tactical\TacticalFieldMap;
use App\Services\Tactical\TacticalPlatform;
use App\Services\Wiki\HandlesWikiTools;
use App\Services\Wiki\Mining\WikiRedactor;
use App\Support\ControlDConfig;
use App\Support\ErrorSummary;
use App\Support\PaginatesTicketLists;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Executes tool calls from the technical triage agentic loop.
 * All queries are scoped to the ticket's client_id for data isolation.
 */
class TriageToolExecutor
{
    use HandlesCippTools;
    use HandlesWikiTools;
    use PaginatesTicketLists;

    private Ticket $ticket;

    // Read by HandlesWikiTools; always set from the ticket (triage wiki scope is never global-only).
    protected int $clientId;

    /** The tool being run, for the sentence a failure gives the AI. */
    private string $tool = '';

    public function __construct(Ticket $ticket)
    {
        if (! $ticket->client_id) {
            throw new \RuntimeException("Cannot execute triage tools — ticket {$ticket->id} has no client");
        }

        $this->ticket = $ticket;
        $this->clientId = $ticket->client_id;
    }

    /**
     * Execute a tool call. Returns the result as a string or array.
     */
    public function execute(string $toolName, array $input): mixed
    {
        $this->tool = $toolName;

        if ($this->ticket->isUnverifiedContactIntake()) {
            return ['error' => 'Unverified contact intake.'];
        }

        if (str_starts_with($toolName, 'tactical_') && ! TriageToolDefinitions::isTacticalAvailable()) {
            return ['error' => 'Tactical RMM is disabled or not configured'];
        }

        Log::debug('[Triage] Tool call', [
            'tool' => $toolName,
            'ticket_id' => $this->ticket->id,
            'input' => $input,
        ]);

        return match ($toolName) {
            // PSA tools
            'search_tickets' => $this->searchTickets($input),
            'get_ticket_notes' => $this->getTicketNotes($input),
            'list_client_tickets' => $this->listClientTickets($input), // agent-only (readTools + READ_TOOLS)
            'list_client_calls' => $this->listClientCalls($input),     // agent-only (readTools + READ_TOOLS)
            'get_client_security_posture' => $this->getClientSecurityPosture(), // agent-only (readTools + READ_TOOLS)
            'set_ticket_priority' => $this->setTicketPriority($input),
            'set_ticket_status' => $this->setTicketStatus($input),
            'set_ticket_category' => $this->setTicketCategory($input),
            'set_ticket_keywords' => $this->setTicketKeywords($input),

            // NinjaRMM tools
            'ninja_search_devices' => $this->ninjaSearchDevices($input),
            'ninja_get_device' => $this->ninjaGetDevice($input),
            'ninja_get_device_volumes' => $this->ninjaGetDeviceSub($input, 'volumes'),
            'ninja_get_device_alerts' => $this->ninjaGetDeviceSub($input, 'alerts'),
            'ninja_get_device_os_patches' => $this->ninjaGetDeviceSub($input, 'os-patches'),
            'ninja_get_device_software' => $this->ninjaGetDeviceSub($input, 'software'),
            'ninja_get_device_processors' => $this->ninjaGetDeviceSub($input, 'processors'),
            'ninja_get_device_disk_drives' => $this->ninjaGetDeviceSub($input, 'disks'),
            'ninja_get_device_network_interfaces' => $this->ninjaGetDeviceSub($input, 'network-interfaces'),
            'ninja_get_device_windows_services' => $this->ninjaGetDeviceSub($input, 'windows-services'),
            'ninja_get_device_last_user' => $this->ninjaGetDeviceSub($input, 'last-logged-on-user'),

            // Level RMM tools
            'level_get_device' => $this->levelGetDevice($input),

            // Mesh tools
            'mesh_search_email_logs' => $this->meshSearchLogs($input),
            'mesh_get_email_events' => $this->meshGetEvents($input),

            // CIPP tools (dispatch + bodies shared via HandlesCippTools)
            'cipp_list_users' => $this->cippQuery('cipp_list_users', $input, 'api/ListUsers'),
            'cipp_list_mailboxes' => $this->cippQuery('cipp_list_mailboxes', $input, 'api/ListMailboxes'),
            'cipp_list_licenses' => $this->cippQuery('cipp_list_licenses', $input, 'api/ListLicenses'),
            'cipp_list_devices' => $this->cippQuery('cipp_list_devices', $input, 'api/ListDevices'),
            'cipp_list_sign_ins' => $this->cippListSignIns($input),
            'cipp_list_groups' => $this->cippQuery('cipp_list_groups', $input, 'api/ListGroups'),
            'cipp_list_user_groups' => $this->cippQueryWithUser('cipp_list_user_groups', $input, 'api/ListUserGroups'),
            'cipp_list_mailbox_permissions' => $this->cippQueryWithUser('cipp_list_mailbox_permissions', $input, 'api/ListmailboxPermissions'),
            // ListUserMailboxRules, NOT ListMailboxRules: the latter takes no user
            // parameter and returns EVERY mailbox's rules in the tenant (psa-7lgo.1).
            'cipp_list_mailbox_rules' => $this->cippQueryWithUser('cipp_list_mailbox_rules', $input, 'api/ListUserMailboxRules', 'UserID'),
            // The tenant-wide sweep (psa-4k6m) — deliberately the endpoint the line above
            // refuses, because here that IS the question: hunt BEC forwarding rules across
            // every mailbox at once. Unlike its per-mailbox sibling this does not reach
            // Exchange: it reads CIPP's hourly cache and can answer "still loading" with an
            // empty list, which CippQueueGuard turns into an error rather than a false
            // all-clear. See CippToolContract::shapeTenantMailboxRules().
            'cipp_list_tenant_mailbox_rules' => $this->cippQuery('cipp_list_tenant_mailbox_rules', $input, 'api/ListMailboxRules'),
            'cipp_list_defender_state' => $this->cippQuery('cipp_list_defender_state', $input, 'api/ListDefenderState'),
            'cipp_list_conditional_access_policies' => $this->cippQuery('cipp_list_conditional_access_policies', $input, 'api/ListConditionalAccessPolicies'),
            'cipp_list_user_conditional_access' => $this->cippQueryWithUser('cipp_list_user_conditional_access', $input, 'api/ListUserConditionalAccessPolicies'),
            'cipp_list_audit_logs' => $this->cippListAuditLogs($input),
            'cipp_list_message_trace' => $this->cippListMessageTrace($input),
            'cipp_list_mail_quarantine' => $this->cippListMailQuarantine($input),
            'cipp_list_user_mfa_methods' => $this->cippListUserMfaMethods($input),
            'cipp_list_oauth_apps' => $this->cippListOauthApps($input),

            // Control D tools
            'controld_get_devices' => $this->controldGetDevices(),
            'controld_dns_queries' => $this->controldDnsQueries($input),

            // Zorus tools
            'zorus_get_endpoints' => $this->zorusGetEndpoints(),

            // Tactical RMM tools
            'tactical_get_device' => $this->tacticalGetDevice($input),
            'tactical_get_device_checks' => $this->tacticalGetDeviceChecks($input),
            'tactical_get_device_network' => $this->tacticalGetDeviceNetwork($input),
            'tactical_get_device_software' => $this->tacticalGetDeviceSoftware($input),
            'tactical_get_device_services' => $this->tacticalGetDeviceServices($input),
            'tactical_get_device_disks' => $this->tacticalGetDeviceDisks($input),
            'tactical_run_diagnostic' => $this->tacticalRunDiagnostic($input),

            // Comet Backup tools
            'comet_get_backup_status' => $this->executeCometGetBackupStatus($input),
            'comet_get_backup_jobs' => $this->executeCometGetBackupJobs($input),

            // DNS tools (always available, no client scope required)
            'dns_lookup' => \App\Services\Dns\DnsToolkit::lookup($input['hostname'] ?? '', $input['type'] ?? ''),
            'dns_email_health' => \App\Services\Dns\DnsToolkit::emailHealth($input['domain'] ?? ''),

            // Wiki retrieval tools (client-scoped + global; spec §6)
            'wiki_list_pages' => $this->wikiListPages(),
            'wiki_search' => $this->wikiSearch($input),
            'wiki_get_page' => $this->wikiGetPage($input),

            default => ['error' => "Unknown tool: {$toolName}"],
        };
    }

    /**
     * execute() for the triage loop: an error that escapes a tool is logged as
     * triage's and reaches the AI as a fixed sentence.
     */
    public function executeForTriage(string $toolName, array $input): mixed
    {
        try {
            return $this->execute($toolName, $input);
        } catch (\Throwable $e) {
            return $this->toolFailed('[Triage] Tool failed', ['tool' => $toolName], $e);
        }
    }

    /** @return array{error: string} */
    private function toolFailed(string $logMessage, array $context, \Throwable $e): array
    {
        Log::warning($logMessage, $context + ['error' => ErrorSummary::of($e)]);

        return ['error' => ErrorSummary::forModel($this->tool, $e)];
    }

    // ── PSA Tools ──

    private function searchTickets(array $input): array
    {
        $query = $input['query'] ?? '';

        // CLIENT-SCOPED: only search tickets for this client
        $builder = Ticket::automationVisible()->where('client_id', $this->clientId)
            ->search($query)
            ->where('id', '!=', $this->ticket->id) // Exclude current ticket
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

    /**
     * AGENT-ONLY situation drill-down: list THIS client's tickets by status with NO
     * keyword — the gap search_tickets (which requires a keyword) cannot close.
     *
     * Client scope is the ctor's $this->clientId (the ctor throws on a clientless ticket),
     * so the tool is implicitly client-bound: no client/ticket id is accepted and
     * cross-client reads are impossible. The current ticket is excluded; limit is hard-capped
     * at 20. Every free-text field passes through the shared ClientSituationContextBuilder::
     * scrub() (homoglyph-fold → strip_tags → withhold credential/injection hits → cap), the
     * same control the situation digest uses. status=closed additionally returns the
     * (scrubbed) resolution for verbatim fix-reuse. Any failure returns a generic error —
     * never $e->getMessage() — so no internal detail leaks to the model.
     */
    private function listClientTickets(array $input): array
    {
        try {
            $status = $input['status'] ?? 'open';

            $query = Ticket::automationVisible()->where('client_id', $this->clientId)
                ->where('id', '!=', $this->ticket->id);

            // Status map (there is intentionally NO scopePending): open() already includes
            // the pending statuses, so 'pending' narrows via an explicit whereIn.
            $query = match ($status) {
                'pending' => $query->whereIn('status', [TicketStatus::PendingClient, TicketStatus::PendingThirdParty]),
                'closed' => $query->closed(),
                'all' => $query,
                default => $query->open(), // 'open' and any unexpected value → the safe default
            };

            $includeResolution = $status === 'closed';

            return $this->paginatedTicketList(
                $query->orderByDesc('opened_at'),
                $input,
                ['id', 'halo_id', 'subject', 'status', 'priority', 'opened_at', 'resolution'],
                function (Ticket $t) use ($includeResolution): array {
                    $row = [
                        'id' => $t->id,
                        'display_id' => $t->display_id,
                        'subject' => ClientSituationContextBuilder::scrub($t->subject, 120),
                        'status' => $t->status->value,
                        'priority' => $t->priority->value,
                        'opened_at' => $t->opened_at?->toIso8601String(),
                    ];

                    if ($includeResolution) {
                        $row['resolution'] = ClientSituationContextBuilder::scrub($t->resolution, 600);
                    }

                    return $row;
                },
            );
        } catch (\Throwable) {
            return ['error' => 'lookup failed'];
        }
    }

    /**
     * AGENT-ONLY situation drill-down: list THIS client's recent phone calls with
     * summaries + sentiment — no keyword needed, scoped to $this->clientId.
     *
     * Data-minimisation boundary: the column allowlist EXCLUDES the three raw
     * transcript columns (transcription, transcription_summary, cleaned_transcript),
     * matching the recentCalls() allowlist in ClientSituationContextBuilder. Transcripts
     * stay on the existing per-ticket call tool only.
     *
     * All free-text (call_summary, next_steps) passes through ClientSituationContextBuilder::
     * scrub(). Nullable enums (charge_classification) and nullable int (sentiment_score)
     * are null-guarded. Hard-cap: ≤ 20 calls. Generic error only.
     */
    private function listClientCalls(array $input): array
    {
        try {
            $limit = max(1, min((int) ($input['limit'] ?? 10), 20));

            $calls = \App\Models\PhoneCall::forClient($this->clientId)
                ->recent($limit)
                ->get(['id', 'direction', 'started_at', 'call_summary', 'next_steps', 'charge_classification', 'sentiment_score']);

            return $calls->map(fn (\App\Models\PhoneCall $call): array => [
                'id' => $call->id,
                'direction' => $call->direction?->value,
                'date' => $call->started_at?->toDateString(),
                'summary' => ClientSituationContextBuilder::scrub($call->call_summary, 400),
                'next_steps' => ClientSituationContextBuilder::scrub($call->next_steps, 400),
                'charge' => $call->charge_classification?->value,
                'sentiment' => $call->sentiment_score,
            ])->toArray();
        } catch (\Throwable) {
            return ['error' => 'lookup failed'];
        }
    }

    /**
     * AGENT-ONLY situation drill-down: the full, client-scoped M365/security
     * picture — the depth behind the digest header's BEC/MFA key-indicator flags.
     * Used for security-relevant tickets. Scoped to $this->clientId; no id args.
     *
     * MED-1 (load-bearing): external mail-forwards are rendered DOMAIN ONLY. The
     * raw mailbox_forwarding_smtp is NEVER surfaced — a full email is both PII and
     * an attacker-settable value that would survive scrub()/the fence, so only the
     * extracted @-domain is returned. hasExternalForward()'s own-domain compare
     * can't be expressed in SQL, so the (rare) forwarders are loaded and filtered
     * in PHP — ->limit(50) bounds that work.
     *
     * mail_security comes straight from Client::securitySnapshot(), which returns
     * null until a CIPP sync has run (null-guarded — never fabricated). Every
     * contact name passes through the shared ClientSituationContextBuilder::scrub().
     * Generic error only.
     */
    private function getClientSecurityPosture(): array
    {
        try {
            $externalForwards = Person::where('client_id', $this->clientId)
                ->whereNotNull('mailbox_forwarding_smtp')
                ->limit(50) // bound the in-PHP own-domain filter (security CO)
                ->get()
                ->filter(fn (Person $p): bool => $p->hasExternalForward())
                ->map(fn (Person $p): array => [
                    'contact' => ClientSituationContextBuilder::scrub($p->full_name, 120),
                    // DOMAIN ONLY — never the raw mailbox_forwarding_smtp (MED-1).
                    // Through scrub() for field-level parity with every other tool field.
                    'forward_domain' => ClientSituationContextBuilder::scrub(mb_strtolower(substr(strrchr((string) $p->mailbox_forwarding_smtp, '@') ?: '', 1)), 120),
                ])
                ->values()
                ->all();

            return [
                'mail_security' => $this->ticket->client?->securitySnapshot(), // null until a CIPP sync runs
                'mfa_gaps' => $this->securityContactGroup(
                    Person::where('client_id', $this->clientId)->where('mfa_enabled', false)
                ),
                'external_forwards' => $externalForwards,
                'inactive_accounts' => $this->securityContactGroup(
                    Person::where('client_id', $this->clientId)->where('cipp_inactive', true)
                ),
                'open_device_alerts' => Asset::where('client_id', $this->clientId)
                    ->withCount('activeAlerts')
                    ->get()
                    ->sum('active_alerts_count'),
            ];
        } catch (\Throwable) {
            return ['error' => 'lookup failed'];
        }
    }

    /**
     * Shared {count, contacts[]} shape for a client-scoped Person gap query: the
     * FULL count plus up to 20 scrubbed contact names (every name through scrub()).
     */
    private function securityContactGroup(\Illuminate\Database\Eloquent\Builder $query): array
    {
        return [
            'count' => (clone $query)->count(),
            'contacts' => (clone $query)
                ->limit(20)
                ->get(['first_name', 'last_name'])
                ->map(fn (Person $p): string => ClientSituationContextBuilder::scrub($p->full_name, 120))
                ->values()
                ->all(),
        ];
    }

    private function getTicketNotes(array $input): array
    {
        $ticketId = $input['ticket_id'] ?? null;
        if (! $ticketId || (! is_int($ticketId) && ! is_string($ticketId))) {
            return ['error' => 'ticket_id is required'];
        }

        // CLIENT-SCOPED: verify the ticket belongs to this client. Resolve
        // display ids too ("#8351" / bare synced number) — callers echo back
        // the number they see, which diverges from the internal id on
        // externally-synced tickets (psa-gq0f).
        $ticket = Ticket::resolveReference($ticketId, $this->clientId);

        if (! $ticket) {
            return ['error' => 'Ticket not found or belongs to a different client'];
        }

        // G-14: an in-scope held intake ticket is refused as held, never as missing. The lookup
        // above is client-scoped, so a held ticket under another client never reaches this.
        if ($ticket->isUnverifiedContactIntake()) {
            return ['error' => 'Unverified contact intake.'];
        }

        $notes = TicketNote::automationVisible()->where('ticket_id', $ticket->id)
            ->orderBy('noted_at')
            ->limit(20)
            ->get();

        return $notes->map(fn (TicketNote $n) => [
            'type' => $n->note_type?->value,
            'author' => $n->author?->name ?? $n->author_name ?? 'System',
            'body' => mb_substr(strip_tags($n->body ?? ''), 0, 1000),
            'date' => $n->noted_at?->toDateTimeString(),
            'is_private' => $n->is_private,
        ])->toArray();
    }

    private function setTicketPriority(array $input): array
    {
        $level = $input['priority'] ?? null;
        if (! $level || ! in_array($level, [1, 2, 3, 4])) {
            return ['error' => 'priority must be 1, 2, 3, or 4'];
        }

        $priorityMap = [1 => 'p1', 2 => 'p2', 3 => 'p3', 4 => 'p4'];
        $priority = TicketPriority::from($priorityMap[$level]);

        $this->ticket->update([
            'priority' => $priority,
            'priority_order' => $priority->sortOrder(),
        ]);

        Log::info('[Triage] AI set ticket priority', [
            'ticket_id' => $this->ticket->id,
            'priority' => $priority->value,
        ]);

        return ['success' => true, 'priority' => $priority->value];
    }

    private function setTicketStatus(array $input): array
    {
        $statusValue = $input['status'] ?? null;
        $status = TicketStatus::tryFrom($statusValue);

        if (! $status) {
            return ['error' => "Invalid status: {$statusValue}"];
        }

        $allowed = $this->ticket->status->allowedTransitions();
        if (! in_array($status, $allowed, true)) {
            return ['error' => "Cannot transition from {$this->ticket->status->label()} to {$status->label()}"];
        }

        $oldStatus = $this->ticket->status;
        $this->ticket->status = $status;

        if ($status === TicketStatus::Resolved) {
            $this->ticket->resolved_at = now();
        }
        if ($status === TicketStatus::Closed) {
            $this->ticket->closed_at = now();
            if (! $this->ticket->resolved_at) {
                $this->ticket->resolved_at = now();
            }
        }

        $this->ticket->save();

        Log::info('[Triage] AI set ticket status', [
            'ticket_id' => $this->ticket->id,
            'from' => $oldStatus->value,
            'to' => $status->value,
        ]);

        return ['success' => true, 'status' => $status->value];
    }

    private function setTicketCategory(array $input): array
    {
        $category = $input['category'] ?? null;
        $subcategory = $input['subcategory'] ?? null;

        if (! $category) {
            return ['error' => 'category is required'];
        }

        // Validate category exists in config
        $validCategories = config('tickets.categories', []);
        if (! array_key_exists($category, $validCategories)) {
            return ['error' => "Invalid category: {$category}. Valid: ".implode(', ', array_keys($validCategories))];
        }

        // Validate subcategory if provided
        if ($subcategory && ! in_array($subcategory, $validCategories[$category])) {
            return ['error' => "Invalid subcategory '{$subcategory}' for {$category}. Valid: ".implode(', ', $validCategories[$category])];
        }

        $updates = ['category' => $category];
        if ($subcategory) {
            $updates['subcategory'] = $subcategory;
        }

        $this->ticket->update($updates);

        // so-0ftg Part 4: the same classification read also coarsely places the
        // ticket on the SOP taxonomy — mapping, not a second classifier.
        $taxonomy = $this->applyTaxonomyMapping($category, $subcategory);

        Log::info('[Triage] AI set ticket category', [
            'ticket_id' => $this->ticket->id,
            'category' => $category,
            'subcategory' => $subcategory,
            'taxonomy_status' => $taxonomy['status'],
            'taxonomy_path' => $taxonomy['path'],
        ]);

        return [
            'success' => true,
            'category' => $category,
            'subcategory' => $subcategory,
            'taxonomy' => $taxonomy,
        ];
    }

    /**
     * Coarse triage->taxonomy mapping (so-0ftg Part 4). Reuses the legacy
     * pair the loop just wrote: resolves it through TaxonomyNodeMapper and
     * points tickets.category_id at the mapped node so the SOP surfaces on
     * the next get_ticket_detail. Four hard rules:
     *
     *  - Ownership is decided from the LOCKED ROW ALONE: the read-decide-write
     *    runs in one transaction holding a row lock on the ticket, and the
     *    owner is read from tickets.category_source — stamped by
     *    TicketObserver::updating() in the same UPDATE statement as every
     *    category_id change, so value and owner are atomic under the lock.
     *    Two prior defects define this shape: the executor's cached model let
     *    triage clobber a category a person assigned mid-loop (psa-p4zdp),
     *    and deciding from ticket_category_change_logs left a window where a
     *    human's committed UPDATE was visible while their Staff log row —
     *    inserted AFTER the update by TicketObserver::updated() — was not,
     *    so the stale log misattributed ownership (psa-trjwf re-review). The
     *    log is audit-only here.
     *  - A node a human chose is never overwritten OR cleared, and a node a
     *    human CLEARED stays cleared — triage only writes when the row says
     *    triage owns the current value, or when category_id is unset and no
     *    human owns the clear. Unknown ownership (null stamp with a value
     *    present: pre-feature data, direct DB writes) counts as human-owned.
     *  - An unmapped pair degrades to a GAP (null), including clearing a
     *    stale triage-owned node after a reclassification — never a guess.
     *  - Every write goes through runAsTriage() so the observer stamps the
     *    column and the change log with Triage attribution (that log is
     *    Phase 1's refinement data), and lands on the freshly-read model so
     *    the log's previous_* snapshots reflect what the database actually
     *    held.
     *
     * @return array{status: string, category_id: int|null, path: string|null, note: string|null}
     */
    private function applyTaxonomyMapping(string $category, ?string $subcategory): array
    {
        return DB::transaction(function () use ($category, $subcategory): array {
            // Fresh row under FOR UPDATE — $this->ticket may predate concurrent
            // writes. withTrashed() mirrors Eloquent's own save path (which
            // bypasses global scopes), so a soft-deleted ticket behaves the
            // same as every other category_id write against it.
            $fresh = Ticket::withTrashed()->whereKey($this->ticket->getKey())->lockForUpdate()->first();

            if ($fresh === null) {
                return [
                    'status' => 'gap',
                    'category_id' => null,
                    'path' => null,
                    'note' => 'The ticket row no longer exists; no taxonomy category was written.',
                ];
            }

            $currentId = $fresh->category_id;
            $ownerSource = $fresh->category_source;

            // Human-owned: a present node triage did not write (Staff, System,
            // or an unstamped pre-feature value), or a null a person explicitly
            // chose (their clear stamped the row Staff). Read from the locked
            // row only — never from the change log, whose latest row can trail
            // the update it describes.
            $humanOwned = ($currentId !== null && $ownerSource !== TicketCategoryChangeSource::Triage)
                || ($currentId === null && $ownerSource === TicketCategoryChangeSource::Staff);

            if ($humanOwned) {
                $current = $currentId !== null ? TicketCategory::find($currentId) : null;

                return [
                    'status' => 'kept_existing',
                    'category_id' => $currentId,
                    'path' => $current?->pathString(),
                    'note' => $currentId !== null
                        ? 'A person already assigned this ticket\'s taxonomy category; triage does not overwrite it.'
                        : 'A person cleared this ticket\'s taxonomy category; triage does not reassign it.',
                ];
            }

            $node = TaxonomyNodeMapper::resolve($category, $subcategory);

            if ($node === null) {
                if ($currentId !== null) {
                    TicketCategoryChangeLog::runAsTriage(fn () => $fresh->update(['category_id' => null]));

                    return [
                        'status' => 'gap',
                        'category_id' => null,
                        'path' => null,
                        'note' => 'This classification pair has no confident taxonomy mapping; the previous triage-assigned category was cleared.',
                    ];
                }

                return [
                    'status' => 'gap',
                    'category_id' => null,
                    'path' => null,
                    'note' => 'This classification pair has no confident taxonomy mapping yet — the ticket stays a visible coverage gap.',
                ];
            }

            if ($node->id !== $currentId) {
                TicketCategoryChangeLog::runAsTriage(fn () => $fresh->update(['category_id' => $node->id]));
            }

            return [
                'status' => 'mapped',
                'category_id' => $node->id,
                'path' => $node->pathString(),
                'note' => null,
            ];
        });
    }

    private function setTicketKeywords(array $input): array
    {
        $keywords = $input['keywords'] ?? null;

        if (! is_array($keywords) || empty($keywords)) {
            return ['error' => 'keywords must be a non-empty array'];
        }

        // Normalize: lowercase, strip punctuation, drop very short tokens, dedupe.
        $normalized = [];
        foreach ($keywords as $kw) {
            if (! is_string($kw)) {
                continue;
            }
            $clean = mb_strtolower(trim($kw), 'UTF-8');
            $clean = preg_replace('/[^\p{L}\p{N}\s_-]+/u', '', $clean) ?? '';
            $clean = trim((string) $clean);
            if ($clean === '' || mb_strlen($clean) < 2) {
                continue;
            }
            $normalized[$clean] = true;
        }

        if (empty($normalized)) {
            return ['error' => 'no usable keywords after normalization'];
        }

        $stored = implode(' ', array_keys($normalized));
        $this->ticket->update(['search_keywords' => $stored]);

        Log::info('[Triage] AI set ticket keywords', [
            'ticket_id' => $this->ticket->id,
            'keyword_count' => count($normalized),
        ]);

        return ['success' => true, 'keywords' => array_keys($normalized)];
    }

    // ── NinjaRMM Tools ──

    private function ninjaSearchDevices(array $input): array
    {
        $query = $input['query'] ?? '';
        $limit = min($input['limit'] ?? 20, 50);

        if (! $query) {
            return ['error' => 'query is required'];
        }

        // CLIENT-SCOPED: check org mapping before making API call
        $ninjaOrgId = $this->ticket->client?->ninja_org_id;
        if (! $ninjaOrgId) {
            return ['error' => 'Client has no NinjaRMM organization mapping'];
        }

        try {
            $results = app(NinjaClient::class)->get('/v2/devices/search', ['q' => $query, 'limit' => $limit]);
        } catch (\Throwable $e) {
            return $this->toolFailed('[Triage] NinjaRMM search failed', [], $e);
        }

        // Search endpoint wraps results: {"query": "...", "devices": [...]}
        $deviceList = $results['devices'] ?? $results;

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

        // CLIENT-SCOPED: verify device belongs to this client's org
        if (! $this->verifyNinjaDeviceScope($deviceId)) {
            return ['error' => 'Device not found or belongs to a different client'];
        }

        try {
            return app(NinjaClient::class)->getDeviceDetail($deviceId);
        } catch (\Throwable $e) {
            return $this->toolFailed('[Triage] NinjaRMM device query failed', ['device_id' => $deviceId], $e);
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
            return $this->toolFailed('[Triage] NinjaRMM sub-resource query failed', ['device_id' => $deviceId, 'sub' => $subResource], $e);
        }
    }

    /**
     * Verify a NinjaRMM device belongs to this client by checking local assets.
     */
    private function verifyNinjaDeviceScope(int $ninjaDeviceId): bool
    {
        return \App\Models\Asset::where('client_id', $this->clientId)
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

        // CLIENT-SCOPED: verify device belongs to this client
        if (! $this->verifyLevelDeviceScope($deviceId)) {
            return ['error' => 'Device not found or belongs to a different client'];
        }

        try {
            return app(LevelClient::class)->getDevice($deviceId);
        } catch (\Throwable $e) {
            return $this->toolFailed('[Triage] Level device query failed', ['device_id' => $deviceId], $e);
        }
    }

    /**
     * Verify a Level RMM device belongs to this client by checking local assets.
     */
    private function verifyLevelDeviceScope(string $levelDeviceId): bool
    {
        return \App\Models\Asset::where('client_id', $this->clientId)
            ->where('level_id', $levelDeviceId)
            ->exists();
    }

    // ── Mesh Tools ──

    // Card 6abdcac2: both Mesh reads live in App\Services\Mesh\MeshReadTools, shared
    // with the staff Assistant and staff MCP, so the client binding cannot drift between surfaces.

    private function meshSearchLogs(array $input): array
    {
        return app(MeshReadTools::class)->search($this->ticket->client, $this->clientId, $input, '[Triage]');
    }

    private function meshGetEvents(array $input): array
    {
        return app(MeshReadTools::class)->events($this->ticket->client, $this->clientId, $input, '[Triage]');
    }

    // ── CIPP Tools ──
    //
    // The CIPP tool bodies live in the shared App\Services\Cipp\HandlesCippTools
    // trait. Triage sources the tenant filter from the ticket's client and tags its
    // CIPP failure logs [Triage]; it uses the trait's default (no-op) MCP relay.

    protected function cippScopeClient(): ?\App\Models\Client
    {
        return $this->ticket->client;
    }

    protected function cippLogPrefix(): string
    {
        return '[Triage]';
    }

    /** Replaces the trait's method, which logs the error's text and keeps two of the PSA's own sentences. */
    private function cippFailure(string $endpoint, \Throwable $e): array
    {
        return $this->toolFailed('[Triage] CIPP query failed', ['endpoint' => $endpoint], $e);
    }

    // ── Control D Tools ──

    private function controldGetDevices(): array
    {
        // Control D is gated at its call sites, not in its client (card YouDehkS).
        if (! ControlDConfig::isEnabled()) {
            return ['error' => 'Control D is switched off'];
        }

        $orgId = $this->ticket->client?->controld_org_id;

        if (! $orgId) {
            return ['error' => 'Client has no Control D organization mapping'];
        }

        try {
            $client = app()->make(ControlDClient::class, ['config' => ['api_key' => ControlDConfig::get('api_key')]]);
            $devices = $client->getDevices($orgId);
        } catch (\Throwable $e) {
            return $this->toolFailed('[Triage] Control D device query failed', [], $e);
        }

        return array_map(fn ($d) => [
            'name' => $d['name'] ?? null,
            'status' => match ($d['status'] ?? null) {
                0 => 'pending',
                1 => 'active',
                2 => 'soft_disabled',
                3 => 'hard_disabled',
                default => 'unknown',
            },
            'profile' => $d['profile']['name'] ?? null,
            'agent_connected' => ($d['ctrld']['status'] ?? 0) === 1,
            'agent_version' => $d['ctrld']['version'] ?? null,
            'agent_last_seen' => isset($d['ctrld']['last_fetch'])
                ? Carbon::createFromTimestamp($d['ctrld']['last_fetch'])->toDateTimeString()
                : null,
        ], $devices);
    }

    private function controldDnsQueries(array $input): array
    {
        if (! ControlDConfig::isEnabled()) {
            return ['error' => 'Control D is switched off'];
        }

        if (! ControlDConfig::isAnalyticsConfigured()) {
            return ['error' => 'Control D analytics is not configured'];
        }

        $orgId = $this->ticket->client?->controld_org_id;

        if (! $orgId) {
            return ['error' => 'Client has no Control D organization mapping'];
        }

        $deviceName = $input['device_name'] ?? null;

        if (! $deviceName) {
            return ['error' => 'device_name is required'];
        }

        // Resolve device name to endpointId via local asset record (client-scoped)
        $asset = Asset::where('client_id', $this->ticket->client_id)
            ->whereNotNull('controld_device_id')
            ->whereRaw('LOWER(hostname) = ?', [mb_strtolower($deviceName)])
            ->first();

        $endpointId = $asset?->controld_device_id;

        $hours = min(max((int) ($input['hours'] ?? 24), 1), 168);
        $endTime = now();
        $startTime = $endTime->copy()->subHours($hours);

        try {
            $analyticsClient = app()->make(ControlDAnalyticsClient::class, [
                'apiKey' => ControlDConfig::get('api_key'),
                'statsEndpoint' => ControlDConfig::get('stats_endpoint'),
            ]);

            $queries = $analyticsClient->getActivityLog(
                $orgId,
                $startTime->toIso8601ZuluString(),
                $endTime->toIso8601ZuluString(),
                $endpointId,
            );
        } catch (\Throwable $e) {
            return $this->toolFailed('[Triage] Control D analytics query failed', [], $e);
        }

        return array_map(fn ($q) => [
            'domain' => $q['question'] ?? null,
            'action' => match ($q['action'] ?? null) {
                1 => 'allowed',
                0 => 'blocked',
                -1 => 'nxdomain',
                default => 'unknown',
            },
            'trigger' => $q['trigger'] ?? null,
            'timestamp' => $q['timestamp'] ?? null,
            'type' => $q['rrType'] ?? null,
        ], array_slice($queries, 0, 100));
    }

    // ── Zorus Tools ──

    private function zorusGetEndpoints(): array
    {
        $customerId = $this->ticket->client?->zorus_customer_id;

        if (! $customerId) {
            return ['error' => 'Client has no Zorus customer mapping'];
        }

        // Read from local assets table (not live API call)
        $assets = Asset::where('client_id', $this->clientId)
            ->whereNotNull('zorus_endpoint_id')
            ->orderBy('hostname')
            ->limit(100)
            ->get([
                'hostname', 'name', 'zorus_group_name', 'zorus_filtering_enabled',
                'zorus_cybersight_enabled', 'zorus_agent_version', 'zorus_agent_state',
                'zorus_last_seen_at',
            ]);

        return $assets->map(fn (Asset $a) => [
            'name' => $a->hostname ?? $a->name,
            'group' => $a->zorus_group_name,
            'filtering_enabled' => $a->zorus_filtering_enabled,
            'cybersight_enabled' => $a->zorus_cybersight_enabled,
            'agent_version' => $a->zorus_agent_version,
            'agent_state' => $a->zorus_agent_state,
            'last_seen' => $a->zorus_last_seen_at?->toDateTimeString(),
        ])->toArray();
    }

    // ── Tactical RMM Tools ──

    /**
     * Resolve a hostname to a Tactical agent, enforcing client scoping.
     */
    private function resolveTacticalAgent(string $hostname): ?array
    {
        $tacticalAsset = TacticalAsset::with('asset')
            ->whereHas('asset', fn (Builder $query) => $query->where('client_id', $this->clientId))
            ->whereRaw('LOWER(hostname) = ?', [mb_strtolower($hostname)])
            ->first();

        if (! $tacticalAsset || ! $tacticalAsset->asset) {
            return null;
        }

        return ['agent_id' => $tacticalAsset->agent_id, 'tactical_asset' => $tacticalAsset];
    }

    private function tacticalGetDevice(array $input): array
    {
        $hostname = $input['hostname'] ?? null;
        if (! $hostname) {
            return ['error' => 'hostname is required'];
        }

        $resolved = $this->resolveTacticalAgent($hostname);
        if (! $resolved) {
            return ['error' => "Device '{$hostname}' not found or belongs to a different client"];
        }

        try {
            $agent = app(TacticalClient::class)->getAgent($resolved['agent_id']);
        } catch (\Throwable $e) {
            return $this->toolFailed('[Triage] Tactical device query failed', ['asset_id' => $resolved['tactical_asset']->asset_id], $e);
        }

        // Format uptime from boot_time (shared mapper — amendment E)
        $uptime = TacticalFieldMap::uptimeFromBootTime($agent['boot_time'] ?? null);

        // getAgent `checks` is a SUMMARY DICT ({total, passing, failing,
        // warning, info, …}) — TacticalFieldMap::checksFromAgentSummary owns
        // the shape (failing = failing+warning+info; vendor passing caveats
        // documented there). Absent dict stays unknown, never clean (psa-0pb9m).
        $checks = TacticalFieldMap::checksFromAgentSummary(
            is_array($agent['checks'] ?? null) ? $agent['checks'] : null,
        );

        return [
            'hostname' => $agent['hostname'] ?? $hostname,
            'status' => $agent['status'] ?? null,
            'os' => $agent['operating_system'] ?? null,
            'platform' => TacticalPlatform::fromAgentPayload(
                is_scalar($agent['plat'] ?? null) ? (string) $agent['plat'] : null,
                is_scalar($agent['operating_system'] ?? null) ? (string) $agent['operating_system'] : null,
            ),
            'cpu' => $agent['cpu_model'] ?? null,
            'ram_gb' => TacticalFieldMap::ramGb($agent['total_ram'] ?? null),
            'make_model' => $agent['make_model'] ?? null,
            'public_ip' => $agent['public_ip'] ?? null,
            'local_ips' => $agent['local_ips'] ?? null,
            // Tactical's "None" (and empty) means no user is logged in — surface
            // null to the AI, not the literal sentinel string.
            'logged_in_user' => in_array($agent['logged_in_username'] ?? null, [null, '', 'None'], true)
                ? null
                : $agent['logged_in_username'],
            'needs_reboot' => $agent['needs_reboot'] ?? false,
            'uptime' => $uptime,
            'boot_time' => $agent['boot_time'] ?? null,
            ...TacticalFieldMap::uptimeProvenance($agent['status'] ?? null, $agent['last_seen'] ?? null, $uptime),
            // psa-0pb9m: coverage answers "is this device actually monitored?"
            // separately from "is it healthy?" — zero checks reads UNMONITORED
            // and verified requires explicit passing evidence.
            'checks_total' => $checks['total'],
            'checks_failing' => $checks['failing'],
            'checks_passing' => $checks['passing'],
            'checks_coverage' => TacticalFieldMap::checksCoverage($checks['total'], $checks['failing'], $checks['passing']),
            'checks_summary' => TacticalFieldMap::checksSummaryLine($checks['total'], $checks['failing'], $checks['passing']),
        ];
    }

    private function tacticalGetDeviceChecks(array $input): array
    {
        $hostname = $input['hostname'] ?? null;
        if (! $hostname) {
            return ['error' => 'hostname is required'];
        }

        $resolved = $this->resolveTacticalAgent($hostname);
        if (! $resolved) {
            return ['error' => "Device '{$hostname}' not found or belongs to a different client"];
        }

        try {
            $checks = app(TacticalClient::class)->getAgentChecks($resolved['agent_id']);
        } catch (\Throwable $e) {
            return $this->toolFailed('[Triage] Tactical checks query failed', ['asset_id' => $resolved['tactical_asset']->asset_id], $e);
        }

        // psa-0pb9m: envelope instead of a bare list — same idiom as the MCP
        // read toolset, so every AI surface sees one coverage vocabulary.
        // Counts and coverage cover the FULL check set BEFORE the 50-row
        // display slice (revise: truncation must not misstate coverage).
        $platform = $resolved['tactical_asset']->platform();
        $allRows = array_values(array_filter($checks, 'is_array'));
        $counts = TacticalFieldMap::checksSummary($allRows);
        $rows = array_slice($allRows, 0, 50);

        $mapped = array_map(function (array $c) use ($platform): array {
            $mismatch = TacticalPlatform::checkScriptMismatch($c, $platform);

            return [
                'name' => $c['name'] ?? $c['readable_desc'] ?? 'Unknown',
                'check_type' => isset($c['check_type']) && is_scalar($c['check_type'])
                    ? (string) $c['check_type']
                    : null,
                'status' => $c['check_result']['status'] ?? $c['status'] ?? 'unknown',
                'retcode' => $c['check_result']['retcode'] ?? null,
                // Vendor CheckResult.last_run — null means NEVER reported
                // (the per-check "checked-at" stamp, psa-47vxh idiom).
                'last_run' => isset($c['check_result']['last_run']) && is_scalar($c['check_result']['last_run'])
                    ? (string) $c['check_result']['last_run']
                    : null,
                'stdout' => mb_substr(app(WikiRedactor::class)->redact((string) ($c['check_result']['stdout'] ?? '')), 0, 500),
                'platform_mismatch' => $mismatch['mismatch'],
                'platform_mismatch_reason' => $mismatch['reason'],
            ];
        }, $rows);

        return [
            'count' => count($mapped),
            'checks_total' => $counts['total'],
            'checks_failing' => $counts['failing'],
            'checks_passing' => $counts['passing'],
            'checks_not_reporting' => $counts['pending'] + $counts['unknown'],
            'truncated' => $counts['total'] > count($mapped),
            'checks_coverage' => TacticalFieldMap::checksCoverage($counts['total'], $counts['failing'], $counts['passing']),
            'checks_summary' => TacticalFieldMap::checksSummaryLine($counts['total'], $counts['failing'], $counts['passing']),
            'coverage_note' => TacticalFieldMap::COVERAGE_NOTE,
            'checks' => $mapped,
        ];
    }

    private function tacticalGetDeviceNetwork(array $input): array
    {
        $hostname = $input['hostname'] ?? null;
        if (! $hostname) {
            return ['error' => 'hostname is required'];
        }

        $resolved = $this->resolveTacticalAgent($hostname);
        if (! $resolved) {
            return ['error' => "Device '{$hostname}' not found or belongs to a different client"];
        }

        try {
            $agent = app(TacticalClient::class)->getAgent($resolved['agent_id']);
        } catch (\Throwable $e) {
            return $this->toolFailed('[Triage] Tactical network query failed', ['asset_id' => $resolved['tactical_asset']->asset_id], $e);
        }

        // Shared IP-enabled-adapter mapping (the storage/network asset panels reuse
        // the same TacticalFieldMap mapper — one shape, two consumers).
        return TacticalFieldMap::mapNetwork($agent);
    }

    private function tacticalGetDeviceSoftware(array $input): array
    {
        $hostname = $input['hostname'] ?? null;
        if (! $hostname) {
            return ['error' => 'hostname is required'];
        }

        $resolved = $this->resolveTacticalAgent($hostname);
        if (! $resolved) {
            return ['error' => "Device '{$hostname}' not found or belongs to a different client"];
        }

        try {
            $payload = app(TacticalClient::class)->getSoftware($resolved['agent_id']);
        } catch (\Throwable $e) {
            return $this->toolFailed('[Triage] Tactical software query failed', ['asset_id' => $resolved['tactical_asset']->asset_id], $e);
        }

        // The inventory rows arrive wrapped as {id, agent, software: [...]}.
        $software = TacticalFieldMap::softwareRows($payload);

        usort($software, fn ($a, $b) => strcasecmp($a['name'] ?? '', $b['name'] ?? ''));

        // psa-843: the second verbatim copy of the unmarked 50-row cut. Sorted
        // alphabetically first, so on a machine with >50 packages the list
        // stopped mid-alphabet and a package below the cut read as NOT
        // INSTALLED. Envelope shared with the Chet data surface so the two
        // copies cannot drift apart again.
        $total = count($software);
        $limit = TacticalFieldMap::listLimit($input['limit'] ?? null, 50, 500);

        return TacticalFieldMap::listEnvelope('software', array_map(fn ($s) => [
            'name' => $s['name'] ?? 'Unknown',
            'version' => $s['version'] ?? null,
            'publisher' => $s['publisher'] ?? null,
        ], array_slice($software, 0, $limit)), $total, $limit, 'installed software');
    }

    private function tacticalGetDeviceServices(array $input): array
    {
        $hostname = $input['hostname'] ?? null;
        if (! $hostname) {
            return ['error' => 'hostname is required'];
        }

        $resolved = $this->resolveTacticalAgent($hostname);
        if (! $resolved) {
            return ['error' => "Device '{$hostname}' not found or belongs to a different client"];
        }

        try {
            $agent = app(TacticalClient::class)->getAgent($resolved['agent_id']);
        } catch (\Throwable $e) {
            return $this->toolFailed('[Triage] Tactical services query failed', ['asset_id' => $resolved['tactical_asset']->asset_id], $e);
        }

        $services = collect($agent['services'] ?? []);
        $filter = $input['filter'] ?? null;

        if ($filter) {
            $filterLower = strtolower($filter);
            $services = $services->filter(function ($s) use ($filterLower) {
                if ($filterLower === 'running') {
                    return strtolower($s['status'] ?? '') === 'running';
                }
                if ($filterLower === 'stopped') {
                    return strtolower($s['status'] ?? '') === 'stopped';
                }

                // Search by name
                return str_contains(strtolower($s['display_name'] ?? $s['name'] ?? ''), $filterLower)
                    || str_contains(strtolower($s['name'] ?? ''), $filterLower);
            });
        }

        // psa-843: total counted AFTER the filter (it describes the answer to
        // the question asked) but BEFORE the slice.
        $total = $services->count();
        $limit = TacticalFieldMap::listLimit($input['limit'] ?? null, 50, 500);
        $subject = ($filter === null || $filter === '') ? 'services' : "services matching '{$filter}'";

        return TacticalFieldMap::listEnvelope('services', $services->take($limit)->map(fn ($s) => [
            'name' => $s['name'] ?? null,
            'display_name' => $s['display_name'] ?? null,
            'status' => $s['status'] ?? null,
            'start_type' => $s['start_type'] ?? null,
        ])->values()->toArray(), $total, $limit, $subject);
    }

    private function tacticalGetDeviceDisks(array $input): array
    {
        $hostname = $input['hostname'] ?? null;
        if (! $hostname) {
            return ['error' => 'hostname is required'];
        }

        $resolved = $this->resolveTacticalAgent($hostname);
        if (! $resolved) {
            return ['error' => "Device '{$hostname}' not found or belongs to a different client"];
        }

        try {
            $agent = app(TacticalClient::class)->getAgent($resolved['agent_id']);
        } catch (\Throwable $e) {
            return $this->toolFailed('[Triage] Tactical disks query failed', ['asset_id' => $resolved['tactical_asset']->asset_id], $e);
        }

        // Logical volumes — getAgent `disks` total/used/free are FORMATTED STRINGS
        // ("X.Y GB"/TB/MB) and percent is an INT (source v1.5.0 + live VM 105), so
        // parse the strings to GB; do NOT byte-divide.
        $disks = is_array($agent['disks'] ?? null) ? $agent['disks'] : [];

        // psa-843: three capped lists here, not the two the issue names — the
        // VOLUME cap lives inside mapDiskVolumes. All three take the caller's
        // limit and all three carry a pre-cut total; the mapper's default is
        // untouched, so the UI panels that share it are unaffected.
        $limit = TacticalFieldMap::listLimit($input['limit'] ?? null, 10, 100);
        $physical = collect($agent['physical_disks'] ?? []);
        $wmi = collect($agent['wmi_detail']['disk'] ?? []);

        $physicalDisks = $physical->take($limit)->map(fn ($d) => [
            'model' => $d['caption'] ?? $d['model'] ?? null,
            'size_gb' => isset($d['size']) ? round($d['size'] / 1073741824, 1) : null,
            'interface' => $d['interface_type'] ?? null,
            'status' => $d['status'] ?? null,
        ])->values()->toArray();

        // WMI disk detail if available
        $wmiDisks = $wmi->take($limit)->map(fn ($d) => [
            'caption' => $d['Caption'] ?? null,
            'size_gb' => isset($d['Size']) ? round($d['Size'] / 1073741824, 1) : null,
            'free_gb' => isset($d['FreeSpace']) ? round($d['FreeSpace'] / 1073741824, 1) : null,
        ])->values()->toArray();

        $volumes = TacticalFieldMap::mapDiskVolumes($disks, includeFilesystemType: true, limit: $limit);

        $anyTruncated = $physical->count() > $limit
            || $wmi->count() > $limit
            || count($disks) > $limit;

        return [
            'volumes' => $volumes,
            'volumes_total' => count($disks),
            'volumes_truncated' => count($disks) > $limit,
            'limit' => $limit,
            'physical_disks_total' => $physical->count(),
            'physical_disks_truncated' => $physical->count() > $limit,
            'wmi_disk_total' => $wmi->count(),
            'wmi_disk_truncated' => $wmi->count() > $limit,
            'truncation_note' => $anyTruncated ? TacticalFieldMap::disksTruncationNote() : null,
            'physical_disks' => $physicalDisks,
            'wmi_disk' => $wmiDisks,
        ];
    }

    // ── Comet Backup Tools ──

    /**
     * The bound client's Comet-linked asset for a hostname, through the SAME
     * CometClientScope rule the staff MCP toolset uses (card 6abe578e):
     *  - C-2: an unmapped client (no comet_group_id) is refused, never served
     *    from leftover rows;
     *  - C-1: two or more matching linked rows fail closed, listing this
     *    client's candidate asset ids.
     * Returns the asset, or an error array to hand straight back to the agent.
     *
     * @return \App\Models\Asset|array<string, mixed>
     */
    private function resolveCometAsset(string $hostname): \App\Models\Asset|array
    {
        $client = \App\Models\Client::find($this->clientId);
        if ($client === null) {
            return ['error' => "PSA client {$this->clientId} was not found."];
        }

        $unmapped = CometClientScope::unmappedError($client);
        if ($unmapped !== null) {
            return ['error' => $unmapped];
        }

        return CometClientScope::linkedAssetByHostname($client->id, $hostname)
            ?? ['error' => "No Comet-linked asset found for hostname '{$hostname}' in this client"];
    }

    private function executeCometGetBackupStatus(array $input): array
    {
        $hostname = $input['hostname'] ?? null;
        if (! $hostname) {
            return ['error' => 'hostname is required'];
        }

        $asset = $this->resolveCometAsset($hostname);
        if (is_array($asset)) {
            return $asset;
        }

        $jobService = new CometJobService(app(CometClient::class));
        $jobData = $jobService->getRecentJobs($asset, 30);

        $daysSinceBackup = null;
        if ($jobData['last_success']) {
            // Sign-safe (psa-lqlu): $past->diffInDays(now()) is positive; the now()-first form
            // is NEGATIVE in Carbon 3 and reported a negative "days since backup" to the agent.
            $daysSinceBackup = (int) \Carbon\Carbon::parse($jobData['last_success']['started'])->diffInDays(now());
        }

        // job_state is the device's backup POSTURE — comet_get_backup_posture's
        // vocabulary verbatim (CometReadOnlyToolset::devicePosture, psa-z30dv).
        // It is never 'ok' (psa-enpew.12): a read that worked while the newest
        // backup FAILED must not be relayable as healthy, and a failed or
        // impossible read screams 'unavailable' — never a clean all-clear.
        $result = [
            'hostname' => $asset->hostname,
            'comet_username' => $asset->comet_username,
            'cloud_storage_bytes' => $asset->backup_cloud_bytes,
            'local_storage_bytes' => $asset->backup_local_bytes,
            'last_synced' => $asset->backup_synced_at?->toDateTimeString(),
            'job_state' => $jobData['job_state'],
            'jobs_checked_at' => $jobData['jobs_checked_at'],
            'last_backup_at' => $jobData['last_backup']['started'] ?? null,
            'last_backup_status' => $jobData['last_backup']['status'] ?? null,
            'last_backup_status_code' => $jobData['last_backup']['status_code'] ?? null,
            'last_backup_success_at' => $jobData['last_success']['started'] ?? null,
            'last_backup_failure_at' => $jobData['last_failure']['started'] ?? null,
            'days_since_last_success' => $daysSinceBackup,
        ];

        if ($jobData['job_state_note'] !== null) {
            $result['job_state_note'] = $jobData['job_state_note'];
        }

        return $result;
    }

    private function executeCometGetBackupJobs(array $input): array
    {
        $hostname = $input['hostname'] ?? null;
        if (! $hostname) {
            return ['error' => 'hostname is required'];
        }

        $asset = $this->resolveCometAsset($hostname);
        if (is_array($asset)) {
            return $asset;
        }

        $days = $input['days'] ?? 7;
        $jobService = new CometJobService(app(CometClient::class));
        $jobData = $jobService->getRecentJobs($asset, $days);

        // Distinguish "the server reported no jobs" from "we could not ask" —
        // a job_count of 0 on a failed read is a false all-clear (psa-enpew).
        // job_state carries the device's backup POSTURE in the one shared
        // dialect (comet_get_backup_status / comet_get_backup_posture,
        // psa-z30dv): last_backup_succeeded / last_backup_failed /
        // last_backup_running / last_backup_unknown / no_backup_jobs_observed,
        // degrading to 'unavailable' when the history could not be read.
        // jobs_checked_at is retained whenever a lookup was actually attempted
        // (null only when nothing could be asked).
        if ($jobData['state'] === 'unavailable') {
            return [
                'hostname' => $asset->hostname,
                'job_state' => 'unavailable',
                'job_state_note' => $jobData['job_state_note'],
                'jobs_checked_at' => $jobData['jobs_checked_at'],
                'error' => match ($jobData['unavailable_reason']) {
                    'no_synced_username' => 'Job history cannot be looked up — the asset has no synced Comet username. Re-run the Comet backup sync. Backup state is UNKNOWN, not passing.',
                    'no_device_id' => 'Job history cannot be looked up — the asset has no Comet device id, so its jobs cannot be told apart from other devices under the same username. Re-run the Comet backup sync. Backup state is UNKNOWN, not passing.',
                    default => 'Backup job history unavailable — the Comet server could not be reached. Backup state is UNKNOWN, not passing. Retry, or verify in the Comet console.',
                },
            ];
        }

        $result = [
            'hostname' => $asset->hostname,
            'job_state' => $jobData['job_state'],
            'jobs_checked_at' => $jobData['jobs_checked_at'],
            'job_count' => count($jobData['jobs']),
            'jobs' => array_slice($jobData['jobs'], 0, 20),
            'last_backup_success' => $this->cometJobRow($jobData['last_success']),
            'last_backup_failure' => $this->cometJobRow($jobData['last_failure']),
        ];

        if ($jobData['job_state_note'] !== null) {
            $result['job_state_note'] = $jobData['job_state_note'];
        }
        if ($jobData['state'] === 'no_backup_jobs_observed' && $result['jobs'] !== []) {
            $result['note'] = 'The rows listed are non-backup activity (restore/retention/…) — they prove the device talks to the server, not that backups run.';
        }

        return $result;
    }

    /** Strip the internal sort key before a service job row crosses into a tool payload. */
    private function cometJobRow(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        unset($row['started_ts']);

        return $row;
    }

    private function tacticalRunDiagnostic(array $input): array
    {
        $hostname = $input['hostname'] ?? null;
        $diagnostic = $input['diagnostic'] ?? null;

        if (! $hostname) {
            return ['error' => 'hostname is required'];
        }
        if (! $diagnostic) {
            return ['error' => 'diagnostic is required'];
        }

        $diagnosticScripts = [
            'event_log_errors' => 201,
            'top_processes' => 202,
            'network_test' => 203,
            'windows_update_history' => 204,
            'printer_status' => 205,
            'startup_programs' => 206,
            'uptime_detail' => 207,
            'dns_config' => 208,
            'firewall_status' => 209,
            'disk_health' => 210,
        ];

        if (! isset($diagnosticScripts[$diagnostic])) {
            return ['error' => "Invalid diagnostic '{$diagnostic}'. Available: ".implode(', ', array_keys($diagnosticScripts))];
        }

        // Client-scoping is enforced here: resolveTacticalAgent() rejects a
        // hostname whose linked asset belongs to a different client.
        $resolved = $this->resolveTacticalAgent($hostname);
        if (! $resolved) {
            return ['error' => "Device '{$hostname}' not found or belongs to a different client"];
        }

        /** @var \App\Models\TacticalAsset $tacticalAsset */
        $tacticalAsset = $resolved['tactical_asset'];
        $asset = $tacticalAsset->asset;

        // The bus resolves the agent FROM a PSA Asset. A Tactical agent with no
        // linked PSA asset can't be dispatched through the bus; surface a clear
        // error rather than silently bypassing the audited pipeline.
        if (! $asset) {
            return ['error' => "Device '{$hostname}' is not linked to a PSA asset"];
        }

        // Dispatch through the audited bus as the AI actor (M1: no User; attribute
        // via actor_label='ai-triage', actor_id null). The bus catches/classifies
        // transport vs HTTP errors and audits the run.
        $result = app(\App\Services\Tactical\TacticalActionService::class)->dispatch(
            new \App\Services\Tactical\Actions\RunScriptAction,
            $asset,
            null,
            [
                'tactical_script_id' => $diagnosticScripts[$diagnostic],
                'args' => '',
                'timeout' => 30,
            ],
            actorLabel: 'ai-triage',
            ticketId: $this->ticket->id,
        );

        if (! $result->isOk()) {
            Log::warning('[Triage] Tactical diagnostic did not succeed', [
                'asset_id' => $asset->id,
                'diagnostic' => $diagnostic,
                'status' => $result->status,
            ]);

            return ['error' => 'Tactical diagnostic failed: '.mb_substr($result->message ?? $result->status, 0, 200)];
        }

        return [
            'diagnostic' => $diagnostic,
            'retcode' => $result->retcode,
            'stdout' => mb_substr($result->stdout ?? '', 0, 3000),
            // Carry stderr through (the bus result captures it): diagnostics like
            // disk_health/network_test write signal to stderr the AI reasons over.
            'stderr' => mb_substr($result->stderr ?? '', 0, 1000),
        ];
    }
}
