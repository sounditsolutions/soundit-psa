<?php

namespace App\Support;

use App\Models\CarbonMcpTool;
use App\Models\CippMcpTool;
use App\Services\Agent\RequestToolTool;
use App\Services\Assistant\AssistantToolDefinitions;
use App\Services\Chet\ChetDataSurfaceTools;
use App\Services\Chet\OperatorBridgeTools;
use App\Services\Mcp\StaffCalendarToolExecutor;
use App\Services\Mcp\StaffCippAdminToolExecutor;
use App\Services\Mcp\StaffCippWriteToolExecutor;
use App\Services\Mcp\StaffControlDOnboardingToolExecutor;
use App\Services\Mcp\StaffHuntressActionToolExecutor;
use App\Services\Mcp\StaffMeshAdminToolExecutor;
use App\Services\Mcp\StaffPrepayInvoiceToolExecutor;
use App\Services\Mcp\StaffPsaBillingToolExecutor;
use App\Services\Mcp\StaffPsaTaxonomyToolExecutor;
use App\Services\Mcp\StaffPsaVendorToolExecutor;
use App\Services\Mcp\StaffTacticalActionToolExecutor;
use App\Services\Mcp\StaffTacticalAdminToolExecutor;
use App\Services\Triage\TriageToolDefinitions;

class McpToolRegistry
{
    private static ?int $memoizedRequestId = null;

    /** @var array<string, mixed> */
    private static array $memoized = [];

    /**
     * Reads that serve RAW FILE BYTES into agent context (psa-688). The staff MCP gate
     * takes its explicit-grant list from here (McpStaffController::RAW_FILE_CONTENT_EXPLICIT_GRANT_TOOLS),
     * and groups() marks exactly these tools sensitive in their own tier, so the gate and
     * the operator grant catalog state the same thing: the operator grants them by name.
     *
     * NOT a blocklist — everything here stays fully grantable; it just may never arrive
     * by default, nor inside a non-sensitive tier's bulk "Grant shown" (psa-lulgh).
     *
     * @var array<int, string>
     */
    public const RAW_FILE_CONTENT_TOOLS = [
        'get_ticket_attachment',
        // Teams chat images (card 2Cj3kOsy): same return shape, same posture.
        'get_teams_message_attachment',
        // HelpDesk Buttons report + desktop screenshot (card c5JaSetu): the
        // screenshot is an end user's desktop, returned in the same shape.
        \App\Services\Mcp\HdbReportTool::NAME,
    ];

    /**
     * PSA-registered tools that render on another integration's card, by EXACT name
     * (display only: grants are stored and checked by tool name, and each keeps its
     * source group's tier and sensitive flag). Exact names, never a name pattern: a
     * pattern would silently move any future PSA tool whose name happens to match, and
     * could merge a sensitive tool into the target card's non-sensitive tier (#4969).
     * The BenjiPays reads are routed separately by their anchored `benjipays_` prefix.
     *
     * @var array<string, string>
     */
    public const PSA_TOOLS_ON_OTHER_CARDS = [
        // Teams chat image reader (card 2Cj3kOsy, Charlie's correction).
        'get_teams_message_attachment' => 'teams',
    ];

    /**
     * @return array<string, array{label: string, sensitive: bool, tools: array<int, array{name: string, description: string}>}>
     */
    public static function groups(): array
    {
        /** @var array<string, array{label: string, sensitive: bool, tools: array<int, array{name: string, description: string}>}> $groups */
        $groups = self::memoized('groups', function (): array {
            $general = self::shape(array_merge(
                AssistantToolDefinitions::getTools(hasClient: false),
                [self::proposeCloseTool(), self::sendReplyTool(), self::requestToolTool()],
                ChetDataSurfaceTools::registryGeneralTools(),
            ));
            $generalNames = array_flip(array_column($general, 'name'));

            $integration = self::shape(array_merge(
                TriageToolDefinitions::ninjaTools(),
                TriageToolDefinitions::levelTools(),
                TriageToolDefinitions::meshTools(),
                TriageToolDefinitions::cippTools(),
                self::dynamicCippReadTools(),
                // Carbon Connect MCP reads (card PEYvh4NL): readOnlyHint === true rows,
                // the same tier the dynamic CIPP reads sit in.
                self::dynamicCarbonReadTools(),
                ChetDataSurfaceTools::registryIntegrationTools(),
            ));
            $integrationNames = array_flip(array_column($integration, 'name'));

            $psaActions = self::shape(self::withoutStagedAliases(self::psaActionTools()));
            $psaActionNames = array_flip(array_column($psaActions, 'name'));

            $client = array_values(array_filter(
                self::shape(AssistantToolDefinitions::getTools(hasClient: true)),
                fn (array $tool): bool => ! isset($generalNames[$tool['name']])
                    && ! isset($integrationNames[$tool['name']])
                    && ! isset($psaActionNames[$tool['name']]),
            ));

            // Split the raw-file-content reads out of the client-scoped tier so the grant
            // catalog shows them as SENSITIVE (psa-688). They are explicit-grant-only at the
            // gate, and a tool sitting in the non-sensitive "Read" tier is granted by the
            // tier's bulk "Grant shown" button in one silent batch click — which is exactly
            // the by-name decision the gate says the operator must make (psa-lulgh: a
            // mislabelled tier is how an operator grants a capability believing it is a read).
            $rawFileNames = array_flip(self::RAW_FILE_CONTENT_TOOLS);
            $rawFileContent = array_values(array_filter(array_merge($client, $general), fn (array $t): bool => isset($rawFileNames[$t['name']])));
            // get_hdb_report is registered nowhere else, so it joins this tier directly.
            $rawFileContent = array_merge($rawFileContent, self::shape(self::hdbReportTools()));
            $client = array_values(array_filter($client, fn (array $t): bool => ! isset($rawFileNames[$t['name']])));
            // The Teams image reader is registered with its Chet siblings (general) but is a
            // raw-file read too, so it moves to the same sensitive tier (card 2Cj3kOsy).
            $general = array_values(array_filter($general, fn (array $t): bool => ! isset($rawFileNames[$t['name']])));

            $bridge = self::shape(OperatorBridgeTools::definitions());
            // Agent-owned asset watch alerts (card K3VEcxtw): self-scoped writes on the
            // caller's own watch rows, explicit grant only, own sensitive tier.
            $assetWatch = self::shape(self::assetWatchTools());
            $wikiWrites = self::shape([self::wikiAddFactTool(), self::wikiCreatePageTool(), self::wikiUpdatePageTool()]);
            $cippWrites = self::shape(self::withoutStagedAliases(array_merge(
                self::dynamicCippWriteTools(),
                self::cippWriteTools(),
            )));
            $cippAdmin = self::shape(self::cippAdminTools());
            // Carbon Connect MCP tools Carbon does not mark read-only (card PEYvh4NL).
            $carbonWrites = self::shape(self::dynamicCarbonWriteTools());
            $tacticalActions = self::shape(self::withoutStagedAliases(self::tacticalActionTools()));
            $tacticalAdmin = self::shape(self::withoutStagedAliases(self::tacticalAdminTools()));
            $huntressActions = self::shape(self::withoutStagedAliases(self::huntressActionTools()));
            // Split the one Mesh READ verb out of the allow-list WRITE tier (card UtffkPs5) so the
            // grant catalog never shows a read under a "writes" label (psa-lulgh). Display only:
            // the gate is StaffMeshAdminToolExecutor::handles(), which still answers for it, so it
            // stays explicit-grant-only, and grants are stored by tool name. It keeps its own
            // SENSITIVE group rather than joining the non-sensitive integration reads, because a
            // non-sensitive tier's bulk "Grant shown" grants without the by-name confirmation.
            $meshAll = self::shape(self::withoutStagedAliases(self::meshAdminTools()));
            // PSA-487: the customer list is a read too; the one-client mapping write stays in mesh_admin.
            $meshReadNames = [StaffMeshAdminToolExecutor::LIST_TOOL, StaffMeshAdminToolExecutor::BLOCK_LIST_TOOL, StaffMeshAdminToolExecutor::CUSTOMER_LIST_TOOL];
            $meshRead = array_values(array_filter($meshAll, fn (array $t): bool => in_array($t['name'], $meshReadNames, true)));
            $meshAdmin = array_values(array_filter($meshAll, fn (array $t): bool => ! in_array($t['name'], $meshReadNames, true)));
            $controldOnboarding = self::shape(self::withoutStagedAliases(self::controldOnboardingTools()));
            $prepayInvoice = self::shape(self::withoutStagedAliases(self::prepayInvoiceTools()));
            $psaRecords = self::shape(self::psaRecordsTools());
            $psaRead = self::shape(self::psaReadTools());
            $intakeManage = self::shape(self::withoutStagedAliases(self::intakeManageTools()));
            $taxonomy = self::shape(self::taxonomyTools());
            $vendors = self::shape(self::vendorTools());
            // Recurring line pricing write (card peem3qD2 PR2): its own sensitive tier, so a
            // money write is never granted by another tier's bulk "Grant shown" click.
            $billingWrite = self::shape(self::billingWriteTools());
            // Split the calendar surface into reads + writes so the grant catalog shows a write as
            // a WRITE, never under a "Reads" tier (psa-lulgh — a mislabelled tier is how an operator
            // grants a tenant-wide calendar write believing it is a read). Writes are the canonical
            // names behind the staged twins; everything else is a read.
            $calendarAll = self::shape(self::calendarTools());
            $calendarWriteNames = array_flip(array_values(StaffCalendarToolExecutor::stagedToDirectMap()));
            $calendar = array_values(array_filter($calendarAll, fn (array $t): bool => ! isset($calendarWriteNames[$t['name']])));
            $calendarWrite = array_values(array_filter($calendarAll, fn (array $t): bool => isset($calendarWriteNames[$t['name']])));

            return [
                'general' => ['label' => 'General (no client context)', 'sensitive' => false, 'tools' => $general],
                'client' => ['label' => 'Client-scoped', 'sensitive' => false, 'tools' => $client],
                'integration' => ['label' => 'Integration (RMM / M365)', 'sensitive' => false, 'tools' => $integration],
                'cipp_write' => ['label' => 'CIPP write-class (sensitive)', 'sensitive' => true, 'tools' => $cippWrites],
                'cipp_admin' => ['label' => 'CIPP sync & maintenance (sensitive)', 'sensitive' => true, 'tools' => $cippAdmin],
                'carbon_write' => ['label' => 'Carbon Connect writes and drafts (sensitive)', 'sensitive' => true, 'tools' => $carbonWrites],
                'tactical_action' => ['label' => 'Tactical endpoint actions (sensitive)', 'sensitive' => true, 'tools' => $tacticalActions],
                'tactical_admin' => ['label' => 'Tactical admin/provisioning (sensitive)', 'sensitive' => true, 'tools' => $tacticalAdmin],
                'huntress_action' => ['label' => 'Huntress SOC actions: escalation resolve, unwanted access rules, any-endpoint request (sensitive)', 'sensitive' => true, 'tools' => $huntressActions],
                'mesh_read' => ['label' => 'Mesh Email Security customer, allow- and block-list reads (sensitive)', 'sensitive' => true, 'tools' => $meshRead],
                'mesh_admin' => ['label' => 'Mesh Email Security writes and client mapping (sensitive)', 'sensitive' => true, 'tools' => $meshAdmin],
                'controld_onboarding' => ['label' => 'Control D client onboarding (sensitive)', 'sensitive' => true, 'tools' => $controldOnboarding],
                'prepay_invoice' => ['label' => 'Prepaid-block invoices, staged (sensitive)', 'sensitive' => true, 'tools' => $prepayInvoice],
                'wiki_write' => ['label' => 'Wiki write (sensitive)', 'sensitive' => true, 'tools' => $wikiWrites],
                'psa_action' => ['label' => 'PSA actions (sensitive)', 'sensitive' => true, 'tools' => $psaActions],
                'psa_records' => ['label' => 'PSA records — clients, people, assets (sensitive)', 'sensitive' => true, 'tools' => array_merge($psaRecords, self::shape(array_values(array_filter(\App\Services\Mcp\StaffCarbonHardwareTools::definitions(), fn (array $tool) => $tool['name'] !== 'hardware_list_approved_models'))))],
                'psa_read' => ['label' => 'PSA reads (sensitive)', 'sensitive' => true, 'tools' => array_merge($psaRead, self::shape(array_values(array_filter(\App\Services\Mcp\StaffCarbonHardwareTools::definitions(), fn (array $tool) => $tool['name'] === 'hardware_list_approved_models'))))],
                'psa_raw_file' => ['label' => 'PSA attachment content (sensitive)', 'sensitive' => true, 'tools' => $rawFileContent],
                'intake_manage' => ['label' => 'Intake email/call manage (sensitive)', 'sensitive' => true, 'tools' => $intakeManage],
                'taxonomy' => ['label' => 'Ticket taxonomy & SOPs (sensitive)', 'sensitive' => true, 'tools' => $taxonomy],
                'vendors' => ['label' => 'Vendors: read, manage and link to tickets (sensitive)', 'sensitive' => true, 'tools' => $vendors],
                'billing_write' => ['label' => 'Recurring billing pricing writes (sensitive)', 'sensitive' => true, 'tools' => $billingWrite],
                'calendar' => ['label' => 'Calendar & scheduling reads (sensitive)', 'sensitive' => true, 'tools' => $calendar],
                'calendar_write' => ['label' => 'Calendar & scheduling writes (sensitive)', 'sensitive' => true, 'tools' => $calendarWrite],
                'bridge' => ['label' => 'Operator bridge (sensitive)', 'sensitive' => true, 'tools' => $bridge],
                'asset_watch' => ['label' => 'Asset watch alerts — own watches only (sensitive)', 'sensitive' => true, 'tools' => $assetWatch],
            ];
        });

        return $groups;
    }

    /** @return array<int, string> */
    public static function allToolNames(): array
    {
        /** @var array<int, string> $toolNames */
        $toolNames = self::memoized('all_tool_names', function (): array {
            $names = [];

            foreach (self::groups() as $group) {
                foreach ($group['tools'] as $tool) {
                    $names[$tool['name']] = true;
                }
            }

            return array_keys($names);
        });

        return $toolNames;
    }

    /**
     * The same tools as groups(), re-cut for the operator: bucketed by
     * INTEGRATION, then by sensitivity TIER within each integration. This is
     * the shape the token detail page renders. Sensitivity is not re-derived
     * here; each tier inherits the curated `sensitive` flag of the source
     * group it came from, so the classification stays single-sourced.
     *
     * @return array<string, array{label: string, blurb: string, icon: string, accent: string, total: int, sensitive_count: int, tiers: array<int, array{key: string, label: string, sensitive: bool, tools: array<int, array{name: string, description: string, sensitive: bool}>}>}>
     */
    public static function integrationGroups(): array
    {
        /** @var array<string, mixed> $result */
        $result = self::memoized('integration_groups', function (): array {
            // Sensitive source groups map to one labelled tier under an integration.
            // [integration, tierKey, tierLabel, order]
            $sensitiveMap = [
                'psa_action' => ['psa', 'write', 'Write & act', 2],
                'psa_records' => ['psa', 'write', 'Write & act', 2],
                'psa_read' => ['psa', 'read', 'Reads', 3],
                // Its own tier key, never merged into 'read': the tier flag is what drives the
                // shield styling and the bulk-grant confirmation on the token page (psa-688).
                'psa_raw_file' => ['psa', 'raw_file', 'Attachment content', 5],
                'intake_manage' => ['psa', 'write', 'Write & act', 2],
                'taxonomy' => ['psa', 'taxonomy', 'Taxonomy & SOPs', 4],
                'vendors' => ['psa', 'vendors', 'Vendors: read, manage & link to tickets', 8],
                // Its own tier key: a write that changes what a client is billed is never
                // merged into the Write & act tier's bulk grant.
                'billing_write' => ['psa', 'billing_write', 'Billing pricing writes', 7],
                'calendar' => ['calendar', 'read', 'Reads', 1],
                'calendar_write' => ['calendar', 'write', 'Write & schedule', 2],
                'cipp_write' => ['cipp', 'write', 'Write & remediate', 2],
                'cipp_admin' => ['cipp', 'admin', 'Sync & maintenance', 3],
                'carbon_write' => ['carbon', 'write', 'Write & draft', 2],
                'tactical_action' => ['tactical', 'actions', 'Endpoint actions', 2],
                'tactical_admin' => ['tactical', 'admin', 'Admin & provisioning', 3],
                'huntress_action' => ['huntress', 'actions', 'SOC actions', 2],
                // Its own tier under its own integration, not a line in "Other integrations":
                // an allow rule weakens a customer's mail filtering, and a sensitive write shown
                // under a bucket labelled for read-only odds and ends is the mislabelled-tier
                // hazard psa-lulgh names — the operator grants it believing it is something else.
                // Its own tier key, never 'read': Mesh's non-sensitive "Read" tier is pushed first
                // (from the integration group) and would absorb it, losing the sensitive tier flag
                // that drives the bulk-grant confirmation (as psa_raw_file above).
                'mesh_read' => ['mesh', 'allow_list_read', 'Customer, allow- and block-list reads', 2],
                'mesh_admin' => ['mesh', 'write', 'Allow- and block-list writes, quarantine release and client mapping', 3],
                // Creates vendor organizations and provisioning codes: a sensitive write tier
                // under its own integration card, never a line in "Other integrations".
                'controld_onboarding' => ['controld', 'write', 'Client onboarding', 2],
                // Money and client-facing: its own tier on PSA Core, never folded into
                // 'write', so the by-name bulk-grant confirmation applies (as psa_raw_file).
                'prepay_invoice' => ['psa', 'prepay_invoice', 'Prepaid-block invoices', 7],
                'wiki_write' => ['wiki', 'write', 'Write', 2],
                'bridge' => ['teams', 'bridge', 'Operator bridge', 2],
                // Its own tier on PSA Core, never the plain Read tier: create/remove are
                // writes (on the caller's own watch rows only).
                'asset_watch' => ['psa', 'asset_watch', 'Asset watch alerts', 6],
            ];

            /** @var array<string, array<string, array{label: string, sensitive: bool, order: int, tools: array<int, array<string, mixed>>}>> $buckets */
            $buckets = [];
            $push = static function (string $integration, string $tierKey, string $tierLabel, bool $sensitive, int $order, array $tool) use (&$buckets): void {
                if (! isset($buckets[$integration][$tierKey])) {
                    $buckets[$integration][$tierKey] = ['key' => $tierKey, 'label' => $tierLabel, 'sensitive' => $sensitive, 'order' => $order, 'tools' => []];
                }
                $buckets[$integration][$tierKey]['tools'][] = [
                    'name' => $tool['name'],
                    'description' => $tool['description'] ?? '',
                    'sensitive' => $sensitive,
                    'stageable' => McpToolModes::isStageable((string) $tool['name']),
                    'held_only' => McpToolModes::isHeldOnly((string) $tool['name']),
                ];
            };

            foreach (self::groups() as $key => $group) {
                if (isset($sensitiveMap[$key])) {
                    [$integration, $tierKey, $tierLabel, $order] = $sensitiveMap[$key];
                    foreach ($group['tools'] as $tool) {
                        // The BenjiPays reads are registered in psa_read (same grant
                        // gate and sensitive Reads tier) but render under their own
                        // BenjiPays card, not PSA Core. Display only: grants are by
                        // tool name. Without this, the anchored `benjipays_` arm in
                        // integrationForToolName() would never be consulted for them.
                        // Any other PSA tool moves card only if named exactly in
                        // PSA_TOOLS_ON_OTHER_CARDS (the Teams image reader, card 2Cj3kOsy).
                        $name = (string) $tool['name'];
                        $target = $integration;
                        if ($integration === 'psa') {
                            $target = self::PSA_TOOLS_ON_OTHER_CARDS[$name]
                                ?? (self::integrationForToolName($name) === 'benjipays' ? 'benjipays' : $integration);
                        }
                        $push($target, $tierKey, $tierLabel, true, $order, $tool);
                    }

                    continue;
                }

                // Standard source group: split by tool prefix into each integration's Read tier.
                foreach ($group['tools'] as $tool) {
                    $push(self::integrationForToolName((string) $tool['name']), 'read', 'Read', false, 1, $tool);
                }
            }

            $out = [];
            foreach (self::integrationMeta() as $integration => $meta) {
                if (! isset($buckets[$integration])) {
                    continue;
                }

                $tiers = array_values($buckets[$integration]);
                usort($tiers, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);

                $total = 0;
                $sensitiveCount = 0;
                $shapedTiers = [];
                foreach ($tiers as $tier) {
                    $total += count($tier['tools']);
                    if ($tier['sensitive']) {
                        $sensitiveCount += count($tier['tools']);
                    }
                    $shapedTiers[] = [
                        'key' => $tier['key'],
                        'label' => $tier['label'],
                        'sensitive' => $tier['sensitive'],
                        'tools' => $tier['tools'],
                    ];
                }

                $out[$integration] = [
                    'label' => $meta['label'],
                    'blurb' => $meta['blurb'],
                    'icon' => $meta['icon'],
                    'accent' => $meta['accent'],
                    'total' => $total,
                    'sensitive_count' => $sensitiveCount,
                    'tiers' => $shapedTiers,
                ];
            }

            return $out;
        });

        return $result;
    }

    /**
     * Ordered integration metadata: label, one-line blurb, bootstrap-icon, accent.
     *
     * @return array<string, array{label: string, blurb: string, icon: string, accent: string}>
     */
    public static function integrationMeta(): array
    {
        return [
            'psa' => ['label' => 'PSA Core', 'blurb' => 'Native tickets, clients, people & assets', 'icon' => 'bi-box-seam', 'accent' => '#1a365d'],
            'tactical' => ['label' => 'Tactical RMM', 'blurb' => 'Endpoint telemetry, actions & provisioning', 'icon' => 'bi-hdd-network', 'accent' => '#0e7490'],
            'cipp' => ['label' => 'CIPP · Microsoft 365', 'blurb' => 'Multi-tenant M365 management relay', 'icon' => 'bi-microsoft', 'accent' => '#2563eb'],
            'ninja' => ['label' => 'NinjaOne RMM', 'blurb' => 'Endpoint inventory & health', 'icon' => 'bi-hdd-stack', 'accent' => '#059669'],
            'huntress' => ['label' => 'Huntress', 'blurb' => 'EDR / ITDR incident & escalation visibility', 'icon' => 'bi-shield-check', 'accent' => '#f43f5e'],
            'mesh' => ['label' => 'Mesh Email Security', 'blurb' => 'Mail security logs, events & customer allow-list writes', 'icon' => 'bi-envelope-exclamation', 'accent' => '#0d9488'],
            'unifi' => ['label' => 'UniFi', 'blurb' => 'Network, WAN/ISP & device telemetry (read-only)', 'icon' => 'bi-router', 'accent' => '#0559c9'],
            'powerdmarc' => ['label' => 'PowerDMARC', 'blurb' => 'Hosted SPF/DKIM/DMARC email-auth visibility (read-only)', 'icon' => 'bi-envelope-check', 'accent' => '#b91c1c'],
            'screenconnect' => ['label' => 'ScreenConnect', 'blurb' => 'Remote-access session & online state (read-only)', 'icon' => 'bi-display', 'accent' => '#ea580c'],
            'teams' => ['label' => 'Teams & Operator', 'blurb' => 'Teams chat reads & the operator bridge', 'icon' => 'bi-chat-dots', 'accent' => '#4b53bc'],
            'calendar' => ['label' => 'Calendar & Scheduling', 'blurb' => 'Staff calendar reads & scheduling (Microsoft Graph)', 'icon' => 'bi-calendar-event', 'accent' => '#6d28d9'],
            'carbon' => ['label' => 'Carbon Connect', 'blurb' => 'Hardware sourcing, quotes & draft orders (Carbon MCP)', 'icon' => 'bi-pc-display', 'accent' => '#334155'],
            'controld' => ['label' => 'Control D', 'blurb' => 'DNS filtering: device reads & staged client onboarding', 'icon' => 'bi-shield-lock', 'accent' => '#0f766e'],
            'other' => ['label' => 'Other integrations', 'blurb' => 'Level · Mailprotector · Comet · Servosity · Zorus · DNS', 'icon' => 'bi-plugin', 'accent' => '#7c3aed'],
            'benjipays' => ['label' => 'BenjiPays', 'blurb' => 'Payments, invoices & autopay (read-only)', 'icon' => 'bi-credit-card', 'accent' => '#15803d'],
            'wiki' => ['label' => 'Wiki & runbooks', 'blurb' => 'Client wiki & internal SOP / runbook store', 'icon' => 'bi-journal-text', 'accent' => '#b45309'],
        ];
    }

    /**
     * Route a tool to its integration by name prefix. PSA-native tools carry no
     * vendor prefix and fall through to 'psa'; every vendor prefix is mapped so
     * nothing lands uncategorised (enforced by McpToolRegistryTest).
     */
    public static function integrationForToolName(string $name): string
    {
        return match (true) {
            str_starts_with($name, 'benjipays_') => 'benjipays',
            str_starts_with($name, 'cipp_') => 'cipp',
            str_starts_with($name, 'carbon_') => 'carbon',
            str_starts_with($name, 'tactical_') => 'tactical',
            str_starts_with($name, 'ninja_') => 'ninja',
            str_starts_with($name, 'huntress_') => 'huntress',
            str_starts_with($name, 'unifi_') => 'unifi',
            str_starts_with($name, 'powerdmarc_') => 'powerdmarc',
            str_starts_with($name, 'screenconnect_') => 'screenconnect',
            str_starts_with($name, 'wiki_') => 'wiki',
            str_starts_with($name, 'calendar_') => 'calendar',
            str_starts_with($name, 'mesh_') => 'mesh',
            str_starts_with($name, 'controld_') => 'controld',
            str_starts_with($name, 'comet_'),
            str_starts_with($name, 'servosity_'),
            str_starts_with($name, 'zorus_'),
            str_starts_with($name, 'dns_'),
            str_starts_with($name, 'level_') => 'other',
            str_contains($name, 'teams') => 'teams',
            default => 'psa',
        };
    }

    /** @return array<int, array<string, mixed>> */
    public static function dynamicCippReadTools(): array
    {
        /** @var array<int, array<string, mixed>> $tools */
        $tools = self::memoized('dynamic_cipp_read_tools', function (): array {
            try {
                return CippMcpTool::query()
                    ->active()
                    ->where('read_only', true)
                    ->where('sensitive', false)
                    ->orderBy('local_name')
                    ->get()
                    ->map(fn (CippMcpTool $tool): array => $tool->toolDefinition())
                    ->all();
            } catch (\Throwable) {
                return [];
            }
        });

        return $tools;
    }

    /** @return array<int, array<string, mixed>> */
    public static function dynamicCippWriteTools(): array
    {
        /** @var array<int, array<string, mixed>> $tools */
        $tools = self::memoized('dynamic_cipp_write_tools', function (): array {
            try {
                return CippMcpTool::query()
                    ->active()
                    ->where(function ($query) {
                        $query->where('read_only', false)
                            ->orWhere('sensitive', true);
                    })
                    ->orderBy('local_name')
                    ->get()
                    ->map(fn (CippMcpTool $tool): array => $tool->toolDefinition())
                    ->all();
            } catch (\Throwable) {
                return [];
            }
        });

        return $tools;
    }

    /** @return array<int, string> */
    public static function dynamicCippToolNames(): array
    {
        /** @var array<int, string> $toolNames */
        $toolNames = self::memoized('dynamic_cipp_tool_names', function (): array {
            $names = [];

            foreach (array_merge(self::dynamicCippReadTools(), self::dynamicCippWriteTools()) as $tool) {
                if (isset($tool['name']) && is_string($tool['name'])) {
                    $names[$tool['name']] = true;
                }
            }

            return array_keys($names);
        });

        return $toolNames;
    }

    /**
     * Active Carbon Connect MCP rows Carbon marks read-only (card PEYvh4NL). Feeds the
     * grant catalog ungated; publication gates on CarbonMcpConfig::isLive() in
     * McpToolSurface, the CIPP split.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function dynamicCarbonReadTools(): array
    {
        /** @var array<int, array<string, mixed>> $tools */
        $tools = self::memoized('dynamic_carbon_read_tools', fn (): array => self::carbonDefinitions(true));

        return $tools;
    }

    /** @return array<int, array<string, mixed>> active Carbon rows that are writes (sensitive) */
    public static function dynamicCarbonWriteTools(): array
    {
        /** @var array<int, array<string, mixed>> $tools */
        $tools = self::memoized('dynamic_carbon_write_tools', fn (): array => self::carbonDefinitions(false));

        return $tools;
    }

    /** @return array<int, string> */
    public static function dynamicCarbonToolNames(): array
    {
        /** @var array<int, string> $names */
        $names = self::memoized('dynamic_carbon_tool_names', fn (): array => array_values(array_unique(array_column(
            array_merge(self::dynamicCarbonReadTools(), self::dynamicCarbonWriteTools()),
            'name',
        ))));

        return $names;
    }

    /** @return array<int, array<string, mixed>> */
    private static function carbonDefinitions(bool $readOnly): array
    {
        try {
            return CarbonMcpTool::query()
                ->active()
                ->where(fn ($q) => $readOnly
                    ? $q->where('read_only', true)->where('sensitive', false)
                    : $q->where('read_only', false)->orWhere('sensitive', true))
                ->orderBy('local_name')
                ->get()
                ->map(fn (CarbonMcpTool $tool): array => $tool->toolDefinition())
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array<int, array<string, mixed>> */
    public static function tacticalActionTools(): array
    {
        return StaffTacticalActionToolExecutor::definitions();
    }

    /** @return array<int, array<string, mixed>> */
    public static function huntressActionTools(): array
    {
        return [...StaffHuntressActionToolExecutor::definitions(), ...\App\Services\Mcp\StaffHuntressRuleToolExecutor::definitions(), ...\App\Services\Mcp\StaffHuntressRequestToolExecutor::definitions()];
    }

    /** @return array<int, array<string, mixed>> */
    public static function meshAdminTools(): array
    {
        return StaffMeshAdminToolExecutor::definitions();
    }

    /** @return array<int, array<string, mixed>> */
    public static function controldOnboardingTools(): array
    {
        return StaffControlDOnboardingToolExecutor::definitions();
    }

    /** @return array<int, array<string, mixed>> */
    public static function prepayInvoiceTools(): array
    {
        return StaffPrepayInvoiceToolExecutor::definitions();
    }

    /** @return array<int, array<string, mixed>> */
    public static function cippWriteTools(): array
    {
        return StaffCippWriteToolExecutor::definitions();
    }

    /** @return array<int, array<string, mixed>> */
    public static function cippAdminTools(): array
    {
        return StaffCippAdminToolExecutor::definitions();
    }

    /** @return array<int, array<string, mixed>> */
    public static function tacticalAdminTools(): array
    {
        return StaffTacticalAdminToolExecutor::definitions();
    }

    /**
     * so-0ftg ticket-taxonomy CRUD surface (Chet's secondary authoring path).
     * Definitions live on the executor so the published list, the grant
     * catalog, and dispatch all derive from one TOOLS constant.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function taxonomyTools(): array
    {
        return StaffPsaTaxonomyToolExecutor::definitions();
    }

    /**
     * Vendors, vendor contacts and ticket links. Explicit grant only
     * (McpStaffController::toolAllowed()).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function vendorTools(): array
    {
        return StaffPsaVendorToolExecutor::definitions();
    }

    /**
     * Recurring billing line pricing write (card peem3qD2 PR2). Definitions live on the
     * executor so the published list, the grant catalog and dispatch derive from one
     * TOOLS constant. Explicit grant only (McpStaffController::toolAllowed()).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function billingWriteTools(): array
    {
        return StaffPsaBillingToolExecutor::definitions();
    }

    /**
     * psa-abl0i calendar/scheduling surface (staff). Definitions live on the executor so the
     * published list, the grant catalog, and dispatch all derive from one source. Slice A ships
     * the READ tools; the grant catalog is UNGATED here (a tool may be pre-granted before the
     * integration is switched on) — the OFF=OFF live gate is CalendarConfig::isAvailable(),
     * applied at the McpToolSurface publication site, not in this catalog helper.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function calendarTools(): array
    {
        return StaffCalendarToolExecutor::definitions();
    }

    public static function flushMemoized(): void
    {
        self::$memoized = [];
        self::$memoizedRequestId = null;
    }

    private static function memoized(string $key, callable $resolver): mixed
    {
        self::resetMemoizationForRequest();

        if (! array_key_exists($key, self::$memoized)) {
            self::$memoized[$key] = $resolver();
        }

        return self::$memoized[$key];
    }

    private static function resetMemoizationForRequest(): void
    {
        $requestId = 0;

        try {
            if (app()->bound('request')) {
                $request = app('request');
                $requestId = is_object($request) ? spl_object_id($request) : 0;
            }
        } catch (\Throwable) {
            $requestId = 0;
        }

        if (self::$memoizedRequestId !== $requestId) {
            self::$memoizedRequestId = $requestId;
            self::$memoized = [];
        }
    }

    /** @return array<string, mixed> */
    public static function proposeCloseTool(): array
    {
        return [
            'name' => 'propose_close',
            'description' => 'Submit a held close proposal for a ticket. The call does not close the ticket directly; it records a proposal for cockpit approval. Provide concrete ticket-specific evidence in the reason.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'ticket_id' => [
                        'type' => 'integer',
                        'description' => 'The ticket ID to propose closing. The server derives and re-validates the ticket client from this ID.',
                    ],
                    'reason' => [
                        'type' => 'string',
                        'description' => 'Specific evidence for why a human should approve closing this ticket.',
                    ],
                    'confidence' => [
                        'type' => 'number',
                        'description' => 'Confidence from 0 to 1 that closing is the right action. MCP proposals are always held for human approval regardless of this value.',
                    ],
                ],
                'required' => ['ticket_id', 'reason', 'confidence'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function sendReplyTool(): array
    {
        return RequiredTicketStatus::withParameter([
            'name' => 'send_reply',
            'description' => 'Submit a held client-facing reply draft for a ticket. The call does not send the reply directly; it records a draft for cockpit approval. Provide body to hold supplied reply text verbatim, or omit body to have the PSA drafter compose it.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'ticket_id' => [
                        'type' => 'integer',
                        'description' => 'The ticket ID to draft a reply for. Client-scoped callers must also include the matching client_id.',
                    ],
                    'reason' => [
                        'type' => 'string',
                        'description' => 'Specific evidence for why a human should approve sending this reply now.',
                    ],
                    'body' => [
                        'type' => 'string',
                        'description' => 'Optional proposed client-facing reply text. When present, it is held verbatim for cockpit review; omit to have the PSA drafter compose the body.',
                    ],
                ],
                'required' => ['ticket_id', 'reason'],
            ],
        ]);
    }

    /** @return array<string, mixed> */
    public static function requestToolTool(): array
    {
        $tool = RequestToolTool::definition();
        $schema = $tool['input_schema'];
        $schema['properties'] = array_merge([
            'ticket_id' => [
                'type' => 'integer',
                'description' => 'The ticket ID where the tooling gap was encountered. The server derives the client from this ticket.',
            ],
        ], $schema['properties']);
        $schema['required'] = array_values(array_unique(array_merge(['ticket_id'], $schema['required'])));
        $tool['input_schema'] = $schema;

        return $tool;
    }

    /** @return array<int, array<string, mixed>> */
    public static function psaActionTools(): array
    {
        return [
            self::createTicketTool(),
            self::sendEmailTool(),
            self::stageEmailTool(),
            self::writePublicNoteTool(),
            self::stagePublicNoteTool(),
            self::mergeTicketTool(),
            self::proposeMergeTool(),
            self::mergeAssetTool(),
            self::proposeAssetMergeTool(),
            self::updateTicketTool(),
            self::setTicketStatusTool(),
            self::closeTicketTool(),
            self::stageCloseTicketTool(),
            self::assignTicketTool(),
            self::assignAssetTool(),
            self::unassignAssetTool(),
            self::setTicketContactTool(),
            self::moveTicketToClientTool(),
            // Card XUiMXNEH: the drafting token withdraws its own pending proposal.
            \App\Services\Mcp\WithdrawStagedActionTool::definition(),
        ];
    }

    /**
     * The one-line contract_id description every ticket-creating agent tool carries
     * (card I3EvQKUV PR 3, spec §7). The portal create_ticket has no contract_id (Q8).
     */
    public const CREATE_CONTRACT_ID_DESCRIPTION = 'Optional. Must be an active contract of this ticket\'s client. For a new ticket, omit it to use the client\'s active default contract, else its only active contract; with no active contracts the ticket gets none, and with several and no active default the outcome is ambiguous. An ambiguous outcome returns contract: null plus candidate_contracts. When the call returns an existing ticket (an idempotent replay or a linked email), contract_id is not applied: contract and contract_rule report where new time resolves, and ticket_contract_id reports the stored contract when it differs from the resolved contract. Rule ticket identifies the ticket contract. On create_ticket, a replay of a soft-deleted ticket still under this client instead reports its stored contract (rule ticket, or none if unset), ticket_contract_id and ticket_deleted: true.';

    /**
     * The contract_id property of a ticket-creating tool schema.
     *
     * @return array{type: array<int, string>, description: string}
     */
    public static function createContractIdProperty(bool $existingTicketPaths = true): array
    {
        $description = $existingTicketPaths ? self::CREATE_CONTRACT_ID_DESCRIPTION : explode(' When the call returns an existing ticket', self::CREATE_CONTRACT_ID_DESCRIPTION)[0];

        return ['type' => ['integer', 'null'], 'description' => $description];
    }

    /** @return array<string, mixed> */
    public static function createTicketTool(): array
    {
        return RequiredTicketStatus::withParameter([
            'name' => 'create_ticket',
            'description' => 'Create a new client ticket immediately. The server fixes ticket source/type through the Assistant ticket creator, requires a concrete reason, deduplicates identical subject and description for the same client, and writes an action audit row. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'subject' => [
                        'type' => 'string',
                        'description' => 'Ticket subject.',
                    ],
                    'description' => [
                        'type' => 'string',
                        'description' => 'Initial ticket description.',
                    ],
                    'priority' => [
                        'type' => 'integer',
                        'enum' => [1, 2, 3, 4],
                        'description' => 'Optional priority: 1 critical, 2 high, 3 medium, 4 low. Defaults to 3.',
                    ],
                    'category_id' => [
                        'type' => ['integer', 'null'],
                        'description' => 'Optional ITIL taxonomy category node id — sets the category whose SOP surfaces on get_ticket_detail. Must be an ACTIVE node (get ids from the list_ticket_categories tool); a retired or unknown node is rejected. Omit or pass null to create the ticket uncategorized. A category set here is authoritative — triage will not overwrite it.',
                    ],
                    'contract_id' => self::createContractIdProperty(),
                    'reason' => [
                        'type' => 'string',
                        'description' => 'Specific client evidence for creating this ticket now.',
                    ],
                ],
                'required' => ['subject', 'description', 'reason'],
            ],
        ]);
    }

    /** @return array<string, mixed> */
    public static function updateTicketTool(): array
    {
        return RequiredTicketStatus::withParameter([
            'name' => 'update_ticket',
            'description' => 'Update the current ticket subject, description, priority, type, ITIL taxonomy category, or contract immediately. Changing contract_id changes the ticket only and moves no money: time already logged stays on the contract it was logged against, and the response lists entries_on_other_contracts (move each with move_time_entry_contract if it belongs on the new contract). The server derives the ticket client from ticket_id, validates the same ticket edit rules as the web form, and writes an action audit row. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'ticket_id' => [
                        'type' => 'integer',
                        'description' => 'The ticket ID to update. The server derives the client from this ticket.',
                    ],
                    'subject' => [
                        'type' => 'string',
                        'description' => 'Optional replacement ticket subject.',
                    ],
                    'description' => [
                        'type' => 'string',
                        'description' => 'Optional replacement ticket description.',
                    ],
                    'priority' => [
                        'type' => 'string',
                        'enum' => ['p1', 'p2', 'p3', 'p4'],
                        'description' => 'Optional ticket priority.',
                    ],
                    'type' => [
                        'type' => 'string',
                        'enum' => ['incident', 'service_request', 'change', 'problem'],
                        'description' => 'Optional ticket type.',
                    ],
                    'category_id' => [
                        'type' => ['integer', 'null'],
                        'description' => 'Optional ITIL taxonomy category node id — sets/changes the category whose SOP surfaces on get_ticket_detail. Must be an ACTIVE node (get it from the taxonomy read tools); a retired or unknown node is rejected. Pass null to clear (Uncategorized). An agent-set category is authoritative — triage will not overwrite it.',
                    ],
                    'contract_id' => [
                        'type' => ['integer', 'null'],
                        'description' => 'Optional. Must be an ACTIVE contract of this ticket\'s client (list_client_contracts); null clears it. Changes the ticket only: earlier time stays where it was logged.',
                    ],
                    'reason' => [
                        'type' => 'string',
                        'description' => 'Optional ticket-specific reason for this update.',
                    ],
                ],
                'required' => ['ticket_id'],
            ],
        ]);
    }

    /** @return array<string, mixed> */
    public static function setTicketStatusTool(): array
    {
        return [
            'name' => 'set_ticket_status',
            'description' => 'Change a ticket to a NON-TERMINAL status (New, In Progress, Pending Client, Pending Third Party). Resolving or closing a ticket is NOT done here — use the dedicated close_ticket tool for those. The server derives the ticket client from ticket_id and writes an action audit row. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'ticket_id' => [
                        'type' => 'integer',
                        'description' => 'The ticket ID to update. The server derives the client from this ticket.',
                    ],
                    'status' => [
                        'type' => 'string',
                        'enum' => ['new', 'in_progress', 'pending_client', 'pending_third_party'],
                        'description' => 'Target non-terminal ticket status. To resolve or close, use close_ticket instead.',
                    ],
                    'reason' => [
                        'type' => 'string',
                        'description' => 'Optional ticket-specific reason for the status change.',
                    ],
                    'note' => [
                        'type' => 'string',
                        'description' => 'Optional private status-change note.',
                    ],
                ],
                'required' => ['ticket_id', 'status'],
            ],
        ];
    }

    /**
     * close_ticket (psa-d9ayt) — the ONLY sanctioned terminal transition. Resolving or
     * closing a ticket routes here (never through set_ticket_status), so every close/resolve
     * carries a resolution summary and passes the auto-close safety envelope. Stageable:
     * a staged-only grant (or staged=true) holds a propose_close proposal for cockpit approval.
     *
     * @return array<string, mixed>
     */
    public static function closeTicketTool(): array
    {
        return [
            'name' => 'close_ticket',
            'description' => 'Resolve or close a ticket — the ONLY tool that performs a terminal transition. resolution_summary is written as BOTH the ticket resolution AND the closing note, so there are no silent closes. status defaults to closed; pass status=resolved to resolve instead. Closing is gated by the auto-close safety envelope (a ticket still awaiting us, with recent client activity, already closed, or with a pending held close proposal is refused); resolving is not gated. The server derives the ticket client from ticket_id and writes an action audit row. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'ticket_id' => [
                        'type' => 'integer',
                        'description' => 'The ticket ID to close or resolve. The server derives the client from this ticket.',
                    ],
                    'resolution_summary' => [
                        'type' => 'string',
                        'description' => 'What was done to resolve the ticket. Written as the ticket resolution and the closing note. Required.',
                    ],
                    'reason' => [
                        'type' => 'string',
                        'description' => 'Specific ticket-based reason for closing/resolving now (recorded in the action audit). Required.',
                    ],
                    'status' => [
                        'type' => 'string',
                        'enum' => ['resolved', 'closed'],
                        'description' => 'Terminal target: resolved or closed. Defaults to closed when omitted.',
                    ],
                    'confidence' => [
                        'type' => 'string',
                        'enum' => ['high', 'medium', 'low'],
                        'description' => 'Optional self-reported confidence that closing is correct. Recorded for close calibration; it does NOT enable any automatic close — every terminal action still requires this explicit tool call or a human approval.',
                    ],
                ],
                'required' => ['ticket_id', 'resolution_summary', 'reason'],
            ],
        ];
    }

    /**
     * Staged twin of close_ticket. Retired from the advertised surface (folded into
     * close_ticket's `staged` parameter by McpToolModes) and excluded from the grant
     * catalog; it survives as the dispatch name for the held path, which records a
     * propose_close proposal for cockpit approval.
     *
     * @return array<string, mixed>
     */
    public static function stageCloseTicketTool(): array
    {
        return [
            'name' => 'stage_close_ticket',
            'description' => 'Stage a ticket close as a held proposal for human cockpit approval. The call does not close the ticket directly; it records a propose_close proposal (the same approval lane as propose_close). resolution_summary is the proposed closing summary shown to the approver.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'ticket_id' => [
                        'type' => 'integer',
                        'description' => 'The ticket ID to propose closing. The server derives the client from this ticket.',
                    ],
                    'resolution_summary' => [
                        'type' => 'string',
                        'description' => 'Proposed closing summary shown to the approver. Required.',
                    ],
                    'reason' => [
                        'type' => 'string',
                        'description' => 'Specific ticket-based reason a human should approve closing this ticket. Required.',
                    ],
                    'status' => [
                        'type' => 'string',
                        'enum' => ['resolved', 'closed'],
                        'description' => 'Terminal target the approver will apply: resolved or closed. Defaults to closed.',
                    ],
                    'confidence' => [
                        'type' => 'string',
                        'enum' => ['high', 'medium', 'low'],
                        'description' => 'Optional self-reported confidence recorded on the held proposal for close calibration. Held-only; never auto-closes.',
                    ],
                ],
                'required' => ['ticket_id', 'resolution_summary', 'reason'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function assignTicketTool(): array
    {
        return [
            'name' => 'assign_ticket',
            'description' => 'Assign or unassign the ticket technician immediately. The server derives the ticket client from ticket_id and validates the assignee user id before writing the change and audit row. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'ticket_id' => [
                        'type' => 'integer',
                        'description' => 'The ticket ID to update. The server derives the client from this ticket.',
                    ],
                    'user_id' => [
                        'type' => 'integer',
                        'description' => 'Optional staff user ID. Omit or null to unassign.',
                    ],
                    'reason' => [
                        'type' => 'string',
                        'description' => 'Optional ticket-specific reason for the assignment change.',
                    ],
                ],
                'required' => ['ticket_id'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function assignAssetTool(): array
    {
        return [
            'name' => 'assign_asset',
            'description' => 'Link one asset to the current ticket immediately. The server derives the ticket client from ticket_id, enforces asset.client_id == ticket.client_id, and writes an action audit row. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'ticket_id' => [
                        'type' => 'integer',
                        'description' => 'The ticket ID to update. The server derives the client from this ticket.',
                    ],
                    'asset_id' => [
                        'type' => 'integer',
                        'description' => 'Asset ID to link to this ticket.',
                    ],
                    'is_primary' => [
                        'type' => 'boolean',
                        'description' => 'Whether the asset should be marked primary on the ticket. Defaults to false.',
                    ],
                    'reason' => [
                        'type' => 'string',
                        'description' => 'Optional ticket-specific reason for linking the asset.',
                    ],
                ],
                'required' => ['ticket_id', 'asset_id'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function unassignAssetTool(): array
    {
        return [
            'name' => 'unassign_asset',
            'description' => 'Unlink one asset from the current ticket immediately. The server derives the ticket client from ticket_id, enforces asset.client_id == ticket.client_id, and writes an action audit row. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'ticket_id' => [
                        'type' => 'integer',
                        'description' => 'The ticket ID to update. The server derives the client from this ticket.',
                    ],
                    'asset_id' => [
                        'type' => 'integer',
                        'description' => 'Asset ID to unlink from this ticket.',
                    ],
                    'reason' => [
                        'type' => 'string',
                        'description' => 'Optional ticket-specific reason for unlinking the asset.',
                    ],
                ],
                'required' => ['ticket_id', 'asset_id'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function setTicketContactTool(): array
    {
        return [
            'name' => 'set_ticket_contact',
            'description' => 'Set the ticket contact immediately. The server derives the ticket client from ticket_id and enforces that the contact belongs to that client before writing the change and audit row. A DEACTIVATED/offboarded contact is refused by default — pass allow_inactive_contact=true to deliberately set a historical contact (e.g. offboarding, billing, or audit); the opt-in is recorded in the audit. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'ticket_id' => [
                        'type' => 'integer',
                        'description' => 'The ticket ID to update. The server derives the client from this ticket.',
                    ],
                    'contact_id' => [
                        'type' => 'integer',
                        'description' => 'Person ID to set as the ticket contact.',
                    ],
                    'reason' => [
                        'type' => 'string',
                        'description' => 'Optional ticket-specific reason for the contact change.',
                    ],
                    'allow_inactive_contact' => [
                        'type' => 'boolean',
                        'description' => 'Deliberately allow a deactivated/offboarded contact (audited). Defaults to false — active contacts only.',
                    ],
                ],
                'required' => ['ticket_id', 'contact_id'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function moveTicketToClientTool(): array
    {
        return [
            'name' => 'move_ticket_to_client',
            'description' => 'Move the ticket to another client immediately. The server derives the source client from ticket_id, requires typed confirmation of the target client name, revalidates the target contact, detaches the old client assets through TicketService, and writes an action audit row. A DEACTIVATED target contact is refused by default — pass allow_inactive_contact=true to deliberately retain a historical contact (audited). Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'ticket_id' => [
                        'type' => 'integer',
                        'description' => 'The ticket ID to move. The server derives the source client from this ticket.',
                    ],
                    'new_client_id' => [
                        'type' => 'integer',
                        'description' => 'Target client ID.',
                    ],
                    'new_contact_id' => [
                        'type' => 'integer',
                        'description' => 'Optional target contact ID belonging to the target client.',
                    ],
                    'confirm_client_name' => [
                        'type' => 'string',
                        'description' => 'Typed target client name confirmation.',
                    ],
                    'reason' => [
                        'type' => 'string',
                        'description' => 'Specific reason for moving the ticket to another client.',
                    ],
                    'allow_inactive_contact' => [
                        'type' => 'boolean',
                        'description' => 'Deliberately allow a deactivated/offboarded new_contact_id (audited). Defaults to false — active contacts only.',
                    ],
                ],
                'required' => ['ticket_id', 'new_client_id', 'confirm_client_name', 'reason'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function sendEmailTool(): array
    {
        return RequiredTicketStatus::withParameter([
            'name' => 'send_email',
            'description' => 'Send a client-facing ticket email immediately. The server defaults the recipient to the ticket contact and derives the subject from ticket metadata, appends the configured AI disclosure, records a public reply note, sends the email, and writes an action audit row. Optional to/cc are validated server-side against the ticket contact, the client\'s known contacts, and addresses already on this ticket\'s email thread — arbitrary addresses are rejected. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'ticket_id' => [
                        'type' => 'integer',
                        'description' => 'The ticket ID to email about. The server derives and validates the client and recipient from this ticket.',
                    ],
                    'reason' => [
                        'type' => 'string',
                        'description' => 'Specific ticket-based reason for sending a client-facing email now.',
                    ],
                    'body' => [
                        'type' => 'string',
                        'description' => 'Client-facing message body to send after server-side disclosure is appended.',
                    ],
                    'to' => [
                        'type' => 'array',
                        'items' => ['type' => ['integer', 'string']],
                        'description' => 'Optional To recipient — a PSA person_id or an address already on this ticket\'s email thread. Arbitrary addresses are rejected on immediate sends; with staged=true they are accepted only when the operator has enabled staged custom recipients, and are always held for human approval with the full list shown. Omit to use the ticket contact.',
                    ],
                    'cc' => [
                        'type' => 'array',
                        'items' => ['type' => ['integer', 'string']],
                        'description' => 'Optional CC recipients — PSA person_ids or addresses already on this ticket\'s email thread (reply-all). Arbitrary addresses are rejected on immediate sends (staged=true follows the staged custom-recipients setting); adding someone not already on the thread requires staging for review.',
                    ],
                ],
                'required' => ['ticket_id', 'reason', 'body'],
            ],
        ]);
    }

    /** @return array<string, mixed> */
    public static function stageEmailTool(): array
    {
        return RequiredTicketStatus::withParameter([
            'name' => 'stage_email',
            'description' => 'Stage a proactive client-facing ticket email draft in the cockpit for human approval. The call does not send email directly. The server derives the subject from the ticket and defaults the recipient to the ticket contact; the supplied body is held verbatim for review. Optional to/cc may propose recipients — PSA person_ids, known contact/thread addresses, or (only when the operator has enabled staged custom recipients) other syntactically valid addresses. The approver sees the full proposed To/CC list, with anything outside the client\'s known contacts highlighted, before the email can send.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'ticket_id' => [
                        'type' => 'integer',
                        'description' => 'The ticket ID to stage an email draft for. The server derives and validates the client and recipient from this ticket.',
                    ],
                    'reason' => [
                        'type' => 'string',
                        'description' => 'Specific ticket-based reason a human should approve this proactive email.',
                    ],
                    'body' => [
                        'type' => 'string',
                        'description' => 'Proposed client-facing email body. It is held verbatim for cockpit review.',
                    ],
                    'to' => [
                        'type' => 'array',
                        'items' => ['type' => ['integer', 'string']],
                        'description' => 'Optional proposed To recipient — a PSA person_id or an email address. Addresses outside the client\'s known contacts and this ticket\'s email thread are accepted only when the staged custom-recipients setting is enabled; they are validated for syntax, held for human approval, and highlighted to the approver. Omit to use the ticket contact.',
                    ],
                    'cc' => [
                        'type' => 'array',
                        'items' => ['type' => ['integer', 'string']],
                        'description' => 'Optional proposed CC recipients — PSA person_ids or email addresses, under the same staged custom-recipients rules as to.',
                    ],
                ],
                'required' => ['ticket_id', 'reason', 'body'],
            ],
        ]);
    }

    /** @return array<string, mixed> */
    public static function writePublicNoteTool(): array
    {
        return RequiredTicketStatus::withParameter([
            'name' => 'write_public_note',
            'description' => 'Write a public client-visible note to a ticket immediately. The server fixes the note visibility to public, appends the configured AI disclosure, and writes an action audit row. It does not send email. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'ticket_id' => [
                        'type' => 'integer',
                        'description' => 'The ticket ID to write the public note on. The server derives and validates the client from this ticket.',
                    ],
                    'reason' => [
                        'type' => 'string',
                        'description' => 'Specific ticket-based reason for publishing this client-visible note now.',
                    ],
                    'body' => [
                        'type' => 'string',
                        'description' => 'Client-visible note body to publish after server-side disclosure is appended.',
                    ],
                ],
                'required' => ['ticket_id', 'reason', 'body'],
            ],
        ]);
    }

    /** @return array<string, mixed> */
    public static function stagePublicNoteTool(): array
    {
        return RequiredTicketStatus::withParameter([
            'name' => 'stage_public_note',
            'description' => 'Stage a public client-visible ticket note in the cockpit for human approval. The call does not publish the note directly. The server fixes visibility to public; the supplied body is held verbatim for review.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'ticket_id' => [
                        'type' => 'integer',
                        'description' => 'The ticket ID to stage a public note for. The server derives and validates the client from this ticket.',
                    ],
                    'reason' => [
                        'type' => 'string',
                        'description' => 'Specific ticket-based reason a human should approve publishing this note.',
                    ],
                    'body' => [
                        'type' => 'string',
                        'description' => 'Proposed public note body. It is held verbatim for cockpit review.',
                    ],
                ],
                'required' => ['ticket_id', 'reason', 'body'],
            ],
        ]);
    }

    /** @return array<string, mixed> */
    public static function mergeTicketTool(): array
    {
        return [
            'name' => 'merge_ticket',
            'description' => 'Merge a duplicate ticket into its primary immediately: notes, calls, emails and asset links move to the primary and the secondary is closed as merged. Immediate execution requires the per-tool immediate mode grant; without it (or with staged=true) the call is held as a merge proposal for cockpit approval.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'primary_ticket_id' => [
                        'type' => 'integer',
                        'description' => 'Ticket ID that should remain as the primary ticket.',
                    ],
                    'secondary_ticket_id' => [
                        'type' => 'integer',
                        'description' => 'Ticket ID that should be merged into the primary ticket.',
                    ],
                    'reason' => [
                        'type' => 'string',
                        'description' => 'Specific ticket-based evidence that the two tickets are duplicates.',
                    ],
                ],
                'required' => ['primary_ticket_id', 'secondary_ticket_id', 'reason'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function mergeAssetTool(): array
    {
        return [
            'name' => 'merge_asset',
            'description' => 'Merge a duplicate asset record into the surviving one immediately: tickets, alerts, ScreenConnect events and user/contract assignments move to the survivor; Tactical action history stays recorded on the retired duplicate and is read through the survivor\'s Tactical history while the survivor has a Tactical link. The duplicate is retired with a tombstone. Refused when both assets carry differing live RMM identities — that is two devices, not a duplicate. Immediate execution requires the per-tool immediate mode grant; without it (or with staged=true) the call is held as an asset-merge proposal for cockpit approval.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'survivor_asset_id' => [
                        'type' => 'integer',
                        'description' => 'Asset ID that should remain as the live device record.',
                    ],
                    'duplicate_asset_id' => [
                        'type' => 'integer',
                        'description' => 'Asset ID that should be merged into the survivor and retired. A retired (soft-deleted) duplicate is accepted.',
                    ],
                    'ticket_id' => [
                        'type' => 'integer',
                        'description' => 'Open ticket on the same client this merge is worked under; the action audit anchors to it.',
                    ],
                    'reason' => [
                        'type' => 'string',
                        'description' => 'Specific evidence that the two asset records are the same physical device.',
                    ],
                ],
                'required' => ['survivor_asset_id', 'duplicate_asset_id', 'ticket_id', 'reason'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function proposeMergeTool(): array
    {
        return [
            'name' => 'propose_merge',
            'description' => 'Submit a held ticket-merge proposal for cockpit approval. The call does not merge tickets directly; approval revalidates both tickets and executes the existing merge workflow.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'primary_ticket_id' => [
                        'type' => 'integer',
                        'description' => 'Ticket ID that should remain as the primary ticket.',
                    ],
                    'secondary_ticket_id' => [
                        'type' => 'integer',
                        'description' => 'Ticket ID that should be merged into the primary ticket.',
                    ],
                    'reason' => [
                        'type' => 'string',
                        'description' => 'Specific ticket-based evidence that the two tickets are duplicates.',
                    ],
                ],
                'required' => ['primary_ticket_id', 'secondary_ticket_id', 'reason'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function proposeAssetMergeTool(): array
    {
        return [
            'name' => 'propose_asset_merge',
            'description' => 'Submit a held asset-merge proposal (duplicate device record into the surviving one) for cockpit approval. The call never merges directly; approval revalidates both assets and runs the merge: tickets, alerts, ScreenConnect events and user/contract assignments move to the survivor; Tactical action history stays recorded on the retired duplicate and is read through the survivor\'s Tactical history while the survivor has a Tactical link. The duplicate is retired with a tombstone. Refused when both assets carry differing live RMM identities — that is two devices, not a duplicate.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'survivor_asset_id' => [
                        'type' => 'integer',
                        'description' => 'Asset ID that should remain as the live device record.',
                    ],
                    'duplicate_asset_id' => [
                        'type' => 'integer',
                        'description' => 'Asset ID that should be merged into the survivor and retired. A retired (soft-deleted) duplicate is accepted.',
                    ],
                    'ticket_id' => [
                        'type' => 'integer',
                        'description' => 'Open ticket on the same client this staged action is worked under.',
                    ],
                    'reason' => [
                        'type' => 'string',
                        'description' => 'Specific evidence that the two asset records are the same physical device.',
                    ],
                ],
                'required' => ['survivor_asset_id', 'duplicate_asset_id', 'ticket_id', 'reason'],
            ],
        ];
    }

    /**
     * PSA records write-surface (P2a) — native client CRUD. All dormant until
     * explicitly granted. Dispatched through StaffPsaActionToolExecutor.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function psaRecordsTools(): array
    {
        return [
            self::createClientTool(),
            self::updateClientTool(),
            self::updateClientSiteNotesTool(),
            self::portalGetOrCreateInstallLinkTool(),
            self::deleteClientTool(),
            self::createContactTool(),
            self::updateContactTool(),
            self::setPrimaryContactTool(),
            self::moveContactToClientTool(),
            self::deleteContactTool(),
            self::createAssetTool(),
            self::updateAssetTool(),
            self::rebindTacticalAssetTool(),
            self::unlinkTacticalAssetTool(),
            self::retireAssetTool(),
            self::restoreAssetTool(),
            self::linkAssetUserTool(),
            self::unlinkAssetUserTool(),
            self::setPrimaryAssetUserTool(),
        ];
    }

    /**
     * Agent-owned asset watch alerts (card K3VEcxtw). Registered in their own
     * sensitive asset_watch group (explicit grant only) and published live only
     * while Tactical is enabled ({@see McpToolSurface}), since v1 watches cover
     * Tactical-maintained assets only.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function assetWatchTools(): array
    {
        return \App\Services\Mcp\AssetWatchTool::definitions();
    }

    /**
     * HelpDesk Buttons report reads (card c5JaSetu). Registered in the
     * psa_raw_file tier (explicit grant only) and published live only when the
     * HDB portal credentials are configured and the Tier2Tickets / HelpDesk
     * Buttons integration is switched on ({@see McpToolSurface}).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function hdbReportTools(): array
    {
        return [\App\Services\Mcp\HdbReportTool::definition()];
    }

    /**
     * PSA read surface (P3+) — grant-gated/dormant reads executed through
     * AssistantToolExecutor (the read executor). Two shapes coexist here:
     * contract tools are hard client-scoped (coverage/SLA only — pricing and
     * financial fields are held from v1); email-item and phone-call tools are
     * cross-client staff-class reads where client_id is an OPTIONAL filter,
     * never required — a woken Chet must be able to list unlinked/unresolved
     * items that have no client yet (mirrors find_persons/find_assets, and
     * get_ticket_detail's by-id-with-no-client-gating precedent). Lists return
     * metadata plus a short preview only; full body_text/transcription are
     * only available through the by-id get tools.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function psaReadTools(): array
    {
        return [
            \App\Services\Mcp\TicketToolHistoryTool::definition(),
            \App\Services\Mcp\TicketTimelineTool::definition(),
            self::listClientContractsTool(),
            self::getContractTool(),
            self::listContractDocumentsTool(),
            self::getContractDocumentTool(),
            self::listPrepayTransactionsTool(),
            self::getSkuTool(),
            self::listClientLicensesTool(),
            self::listEmailItemsTool(),
            self::getEmailItemTool(),
            self::listPhoneCallsTool(),
            self::getPhoneCallTool(),
            self::listInvoicesTool(),
            self::getInvoiceTool(),
            self::listRecurringProfilesTool(),
            self::getRecurringProfileTool(),
            self::previewRecurringInvoiceTool(),
            self::getStagedActionStatusTool(),
            self::listMislinkedAssetsTool(),
            \App\Services\Mcp\PsaVersionTool::definition(),
            // Card lA3Go3Sb: the ticket status definitions the write verbs' status parameter carries.
            \App\Services\Mcp\ListTicketStatusesTool::definition(),
            \App\Services\Mcp\BenjiPaysForecastTool::definition(),
            \App\Services\Mcp\BenjiPaysTransactionsTool::definition(),
            \App\Services\Mcp\BenjiPaysInvoiceTool::definition(),
            \App\Services\Mcp\BenjiPaysPaymentMethodsTool::definition(),
            \App\Services\Mcp\BenjiPaysSentEmailsTool::definition(),
            \App\Services\Mcp\BenjiPaysSettingsTool::definition(),
        ];
    }

    /**
     * list_mislinked_assets — READ-ONLY cross-client mislink sweep (Chet
     * archaeology relief). An ingest fix stopped NEW cross-client mislinks but
     * left pre-fix rows in place; this lists suspected mislinks with the evidence
     * that contradicted each row, so a human can reassign them. It NEVER moves,
     * deactivates, or writes anything. Cross-client staff-class read: client_id
     * is an OPTIONAL filter (per-client when given, fleet-wide when omitted),
     * mirroring list_email_items/list_phone_calls — the MCP boundary strips
     * client_id and threads it as scope, so it is not required.
     *
     * @return array<string, mixed>
     */
    public static function listMislinkedAssetsTool(): array
    {
        return [
            'name' => 'list_mislinked_assets',
            'description' => 'READ-ONLY sweep for assets linked to the WRONG PSA client, based on CROSS-SOURCE CONTRADICTION (never hostname-vs-client-name, which is normal fleet noise). Returns two SEPARATE lists. tier_a (a contradiction, not a guess): (1) the asset\'s RMM linkage resolves to an agent whose RMM client/site maps to a different PSA client than the asset\'s own client_id — resolvable locally for Tactical only; (2) same serial_number active under 2+ clients; (3) same hostname active under 2+ clients, deduped against rule 2 and suppressed when the colliding serials differ. tier_b (suspect, human-eyes): (4) last_user resolves to a contact at another client; (5) public ip_address shared with another client; (6) hostname carries another client\'s learned dominant prefix. Each row carries the asset id/hostname, which rule fired, the other client id+name, and the contradicting evidence. Lists suspects only — it never reassigns. client_id is an OPTIONAL filter (omit for a fleet-wide sweep). Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'client_id' => ['type' => 'integer', 'description' => 'Optional: scope the sweep to assets owned by one client. Omit for a fleet-wide sweep. Cross-client collision evidence (other-client rows) is always considered regardless of scope.'],
                    'include_inactive' => ['type' => 'boolean', 'description' => 'Include is_active=false assets on both sides of every rule. Default false (active assets only). Soft-deleted assets are always excluded.'],
                    'limit' => ['type' => 'integer', 'description' => 'Max rows PER tier (default 100, cap 500). Each tier reports its own truncation flag.'],
                ],
                'required' => [],
            ],
        ];
    }

    /**
     * psa-gq7by: read-only visibility over the staged/held action lane, so a
     * caller can see what it has proposed that is still waiting on a human
     * decision instead of guessing or re-proposing. Metadata only — the drafted
     * body stays in the approval UI.
     *
     * @return array<string, mixed>
     */
    public static function getStagedActionStatusTool(): array
    {
        return [
            'name' => 'get_staged_action_status',
            'description' => 'List staged/held actions that are still awaiting a human decision, with their current state. Read-only visibility over the approval queue: what was proposed, on which ticket, and whether it is awaiting approval, flagged, queued for an offline device, or expired and needing re-confirmation. Returns metadata only, never the drafted message body. Filter by state, action_type, ticket_id, or client_id. Alternatively supply run_id and explicit client_id for local-only offboarding detail, including terminal receipts. Detail never polls, retries or verifies effects.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'run_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Offboarding detail mode; requires client_id and excludes listing filters.'],
                    'state' => [
                        'type' => 'string',
                        'enum' => ['awaiting_approval', 'flagged', 'queued_offline', 'expired'],
                        'description' => 'Filter to one pending state. Omit for every pending state.',
                    ],
                    'action_type' => [
                        'type' => 'string',
                        'description' => 'Filter by action type, e.g. propose_close, stage_email, flag_attention, tactical_stage_reboot.',
                    ],
                    'ticket_id' => ['type' => 'integer', 'description' => 'Only staged actions on this ticket.'],
                    'client_id' => ['type' => 'integer', 'description' => 'Optional: scope to one client. Omit for the cross-client queue.'],
                    'limit' => ['type' => 'integer', 'description' => 'Max rows (default 25, cap 50).'],
                ],
                'required' => [],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function listClientContractsTool(): array
    {
        return [
            'name' => 'list_client_contracts',
            'description' => 'List a client\'s contracts (coverage summary rows: id, is_default (the client default contract a create_ticket without contract_id takes), name, type, status, start/end dates, SLA flag, and linked asset/person/license counts). Read-only; pricing and financial fields are not exposed. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'client_id' => ['type' => 'integer', 'description' => 'The client whose contracts to list.'],
                    'status' => ['type' => 'string', 'enum' => ['active', 'expired', 'cancelled'], 'description' => 'Optional status filter.'],
                    'limit' => ['type' => 'integer', 'description' => 'Max results (default 25, max 50).'],
                ],
                'required' => ['client_id'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function getContractTool(): array
    {
        return [
            'name' => 'get_contract',
            'description' => 'Get one contract\'s coverage detail (type, status, dates, term, auto-renew, SLA terms, notes, and linked asset/person/license/profile/document counts), scoped to the client. Also returns a prepay block with the contract\'s stored prepay figures: unit (hours or dollars), total, used, expired, balance, expiry_months, halo_prepay_synced_at, and the low-balance alert and auto top-up settings. prepay is null when the contract has no prepay. Also returns portal_prepay_sku_id: the id of the SKU the client portal sells this contract\'s prepaid time as, or null when none is set (read it with get_sku). Pricing and billing terms are not exposed; that SKU id is the one exception, and it carries no price itself. Read-only. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'client_id' => ['type' => 'integer', 'description' => 'The client that owns the contract.'],
                    'contract_id' => ['type' => 'integer', 'description' => 'The contract ID to read.'],
                ],
                'required' => ['client_id', 'contract_id'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function listContractDocumentsTool(): array
    {
        return [
            'name' => 'list_contract_documents',
            'description' => 'List the documents stored on one contract: id, filename, mime, size (bytes) and summary_status. Client-scoped like get_contract: a contract that is not this client\'s gets the same refusal as get_contract, with no count or filenames. Metadata only; no file bytes, storage path or download URL are returned. Read the stored text of one document with get_contract_document. Read-only. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'client_id' => ['type' => 'integer', 'description' => 'The client that owns the contract.'],
                    'contract_id' => ['type' => 'integer', 'description' => 'The contract whose documents to list.'],
                ],
                'required' => ['client_id', 'contract_id'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function getContractDocumentTool(): array
    {
        $cap = \App\Services\Assistant\AssistantToolExecutor::CONTRACT_DOCUMENT_TEXT_CAP;

        return [
            'name' => 'get_contract_document',
            'description' => 'Get one contract document\'s stored extracted_text and ai_summary, as stored (a field that is missing, or holds only spaces, tabs, newlines, carriage returns, NUL or vertical tabs, reads as null with a note; other whitespace, such as a form feed or a Unicode space, reads as text). Client-scoped: the document\'s contract must belong to the client, and a document that does not exist or belongs to another client gets the same refusal. No file bytes, storage path or download URL are returned. Nothing is summarised on read: when the stored extracted_text or ai_summary is missing or holds only those characters, that field is null and a note says so. Each text is capped at '.$cap.' characters; a longer text is cut, its _truncated flag is true, _total_chars and _returned_chars give the lengths, and a note says the cut text is not the whole document (for ai_summary, not the whole summary). Read-only. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'client_id' => ['type' => 'integer', 'description' => 'The client that owns the document\'s contract.'],
                    'document_id' => ['type' => 'integer', 'description' => 'The document ID to read (from list_contract_documents).'],
                ],
                'required' => ['client_id', 'document_id'],
            ],
        ];
    }

    /**
     * list_prepay_transactions — one contract's prepay ledger (card 3vhEBCDG).
     * Staff-class read; client_id is an optional fence that must own the contract.
     *
     * @return array<string, mixed>
     */
    public static function listPrepayTransactionsTool(): array
    {
        return [
            'name' => 'list_prepay_transactions',
            'description' => 'List one contract\'s prepay ledger, newest first: date, type (the ledger source: halo_sync, invoice_deposit, invoice_reversal, manual_credit, manual_debit, ticket_time, phone_call_time, expiration, transfer_out, transfer_in), hours or amount (signed: credits positive, debits negative; unit names which column applies), invoice id/number, ticket_note_id, phone_call_id, the ticket id behind a note or call, and expiry_date. balance_after is the running ledger net after each row; it is reported only when the whole ledger nets to the contract\'s stored prepay balance, and is null otherwise (balance_after_available says which). Free-text descriptions and notes are not returned. If client_id is given it must own the contract, else the read is refused. Read-only. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'contract_id' => ['type' => 'integer', 'description' => 'The contract whose prepay ledger to read.'],
                    'client_id' => ['type' => 'integer', 'description' => 'Optional: the client that must own the contract. A mismatch is refused.'],
                    'limit' => ['type' => 'integer', 'description' => 'Max rows (default 25, cap 100). total and has_more report the full ledger size.'],
                ],
                'required' => ['contract_id'],
            ],
        ];
    }

    /**
     * get_sku — one SKU's selling price, prepaid minutes and portal promo fields
     * (#8526). SKUs are global, so this is a staff-class read with no client fence,
     * like the invoice reads. Deliberately narrow: no cost, vendor, accounting or
     * sync fields. Explicit-grant only like every psa_read tool.
     *
     * @return array<string, mixed>
     */
    public static function getSkuTool(): array
    {
        return [
            'name' => 'get_sku',
            'description' => 'Get one SKU\'s pricing fields: id, name, unit_price, prepaid_time_minutes (null when the SKU carries no prepaid time), and the portal promo fields portal_promo_price, portal_promo_starts_at and portal_promo_ends_at (each null when unset). Promo times are UTC ISO-8601. The stored promo is returned as stored, whether or not it is in force. No cost, vendor or other fields are returned. SKUs are global, so no client_id is needed. Read-only. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'sku_id' => ['type' => 'integer', 'description' => 'The SKU ID to read.'],
                ],
                'required' => ['sku_id'],
            ],
        ];
    }

    /**
     * list_client_licenses — a client's licences as the PSA records them (#8544).
     * Client-scoped like list_client_contracts. Deliberately narrow: no cost,
     * minimum or free-text note fields. Explicit-grant only like every psa_read tool.
     *
     * @return array<string, mixed>
     */
    public static function listClientLicensesTool(): array
    {
        return [
            'name' => 'list_client_licenses',
            'description' => 'List the licences the PSA records for one client: the rows every vendor licence sync writes (AppRiver, CIPP for Microsoft 365, Huntress and others), plus manually entered rows. vendor is the vendor of the licence type (appriver for AppRiver reseller types, cipp_m365 for Microsoft 365 tenant types); a manually entered row can sit on any vendor licence type. is_manual is true exactly while synced_at is null, so false does not prove a row was never entered by hand. A vendor sync or count that writes the same row, a vendor sync\'s cleanup, or removing that vendor\'s mapping from the client can stamp synced_at on a hand-entered row of that vendor\'s licence types (the cleanup and the mapping removal also zero and suspend it), and that row then reads is_manual false. No returned field says outright whether we bill the row; a row whose vendor_status is Suspended or Pending is held out of billed licence counts. Each row: id, quantity, assigned_quantity, scheduled_quantity, status, vendor_status, the licence type (license_type_id, license_type_name, vendor, vendor_sku_id, sku_id), synced_at (UTC ISO-8601; null while nothing has stamped the row), is_manual, sync_stale, and contracts (each with id, name and assignment_source). sync_stale is the AppRiver staleness rule the licence view shows: true only for an active appriver row whose vendor_status is not Suspended or Pending, of an operational client (stage Active and is_active) the last AppRiver sync did not skip as referred, last synced more than 48 hours ago, so its counts may be out of date. It is false for every other vendor and for rows with synced_at null. No cost, price or note fields are returned. Read-only. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'client_id' => ['type' => 'integer', 'description' => 'The client whose licences to list.'],
                ],
                'required' => ['client_id'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function listEmailItemsTool(): array
    {
        return [
            'name' => 'list_email_items',
            'description' => 'List inbound/outbound email items (metadata + short body_preview only; never full bodies). Each row carries to and cc address lists (addresses only; get_email_item adds names). Staff-class, cross-client. Filter by direction, unlinked (no ticket), client_id, since. Returns has_more/truncated and opaque before/after/next_cursor values. before reads older entries; after reads the nearest newer page, always newest-first. Keep scope/filters unchanged when using cursors; inserts do not shift pages.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'direction' => ['type' => 'string', 'enum' => ['inbound', 'outbound'], 'description' => 'Filter by direction.'],
                    'unlinked' => ['type' => 'boolean', 'description' => 'Only items not yet linked to a ticket.'],
                    'client_id' => ['type' => 'integer', 'description' => 'Optional: scope to one client. Omit for cross-client triage of unresolved items.'],
                    'since' => ['type' => 'string', 'description' => 'ISO-8601; only items received at/after this time.'],
                    'before' => ['type' => 'string', 'description' => 'Opaque older-page cursor from this read.'],
                    'after' => ['type' => 'string', 'description' => 'Opaque newer-page cursor; cannot combine with before.'],
                    'limit' => ['type' => 'integer', 'description' => 'Max rows (default 25, cap 50).'],
                ],
                'required' => [],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function getEmailItemTool(): array
    {
        return [
            'name' => 'get_email_item',
            'description' => 'Get one email item\'s full detail, including the full body text, to_recipients and cc_recipients (address + name), and its ticket/client linkage. Staff-class, cross-client.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'email_id' => ['type' => 'integer', 'description' => 'The email item ID to read.'],
                ],
                'required' => ['email_id'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function listPhoneCallsTool(): array
    {
        return [
            'name' => 'list_phone_calls',
            'description' => 'List phone calls (metadata only; never the transcript). Staff-class, cross-client. Filter by direction, unlinked (no ticket), client_id, transcription_status, since. from_number/to_number are NOT literal from/to: from_number is the other party on both directions (the caller on inbound, the number we dialled on outbound). far_end_number is the other party\'s number and far_end_provenance says what it is evidence of: caller_id (inbound, the number presented by the caller) or dialled (outbound, the number our staff dialled, not proof of what number the other party owns).',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'direction' => ['type' => 'string', 'enum' => ['inbound', 'outbound'], 'description' => 'Filter by direction.'],
                    'unlinked' => ['type' => 'boolean', 'description' => 'Only calls not yet linked to a ticket.'],
                    'client_id' => ['type' => 'integer', 'description' => 'Optional: scope to one client. Omit for cross-client triage of unresolved calls.'],
                    'transcription_status' => ['type' => 'string', 'enum' => ['pending', 'processing', 'completed', 'failed', 'unusable'], 'description' => 'Filter by transcription status.'],
                    'since' => ['type' => 'string', 'description' => 'ISO-8601; only calls started at/after this time.'],
                    'limit' => ['type' => 'integer', 'description' => 'Max rows (default 25, cap 50).'],
                ],
                'required' => [],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function getPhoneCallTool(): array
    {
        return [
            'name' => 'get_phone_call',
            'description' => 'Get one phone call\'s full detail, including the transcription and its ticket/client linkage. Staff-class, cross-client. from_number, to_number, far_end_number and far_end_provenance mean what list_phone_calls says they mean.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'phone_call_id' => ['type' => 'integer', 'description' => 'The phone call ID to read.'],
                ],
                'required' => ['phone_call_id'],
            ],
        ];
    }

    /**
     * psa-ij59 — invoicing reads (Charlie, 2026-07-20). Cross-client staff-class,
     * mirroring list_email_items/list_phone_calls rather than the hard client-scoped
     * list_client_contracts.
     *
     * *** THE DATA BOUNDARY IS DELIBERATELY THE OPPOSITE OF ITS psa_read NEIGHBOURS. ***
     * list_client_contracts states "pricing and financial fields are not exposed"
     * (get_contract holds pricing and billing terms; since card 3vhEBCDG it carries
     * only the contract's stored prepay figures); these expose totals AND unit_cost/cost_amount/total_cost/margin, on
     * Charlie's explicit ruling. He asked that a grant be LEGIBLE, so the descriptions
     * NAME the cost fields outright — a granter must be able to see they are handing
     * over cross-client margin, not "financial details". Do not soften that wording.
     *
     * @return array<string, mixed>
     */
    public static function listInvoicesTool(): array
    {
        return [
            'name' => 'list_invoices',
            'description' => 'List invoices (summary rows: id, number, client, contract, dates, status, reportable subtotal/tax/total, and the internal reportable_total_cost and reportable_margin). Staff-class, cross-client — omit client_id to search every client, or pass it to scope to one. Filter by date range (from/to on invoice_date), client_id, contract_id and status (draft, pending_sync, synced, posted, paid, void, plus the derived outstanding and overdue). VOIDED INVOICES report zero: a voided invoice has reportable_* of 0 and carries is_void_with_snapshot=true with original_total showing what was actually billed — do not read a voided row as a $0 invoice. INTERNAL COST DATA: this returns cost and margin, which are never shown to clients. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'client_id' => ['type' => 'integer', 'description' => 'Optional: scope to one client. Omit for a cross-client view.'],
                    'contract_id' => ['type' => 'integer', 'description' => 'Optional: only invoices billed against this contract.'],
                    // psa-ij59.6/.7/.8 — the ENUM IS PART OF THE CONTRACT. It must list
                    // every value the executor accepts, including the two derived web
                    // filters, or a schema-driven MCP client sees them as invalid while
                    // the description and runtime say otherwise. Keep in step with
                    // AssistantToolExecutor::listInvoices() and InvoiceStatus.
                    'status' => ['type' => 'string', 'enum' => ['outstanding', 'overdue', 'draft', 'pending_sync', 'synced', 'posted', 'paid', 'void'], 'description' => 'Optional status filter. outstanding/overdue are derived filters matching the web invoice list; the rest are stored statuses.'],
                    'from' => ['type' => 'string', 'description' => 'Optional YYYY-MM-DD; only invoices dated on/after this.'],
                    'to' => ['type' => 'string', 'description' => 'Optional YYYY-MM-DD; only invoices dated on/before this.'],
                    'limit' => ['type' => 'integer', 'description' => 'Max rows (default 25, cap 50).'],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function getInvoiceTool(): array
    {
        return [
            'name' => 'get_invoice',
            'description' => 'Get one invoice in full: header (client, contract, dates, status) plus every line in billing order with description, quantity, unit_price, prepaid minutes and quantity_source. quantity_source is the AUDIT RECORD naming which rate card priced the line — a graduated line is split into one line per band, so several lines may share a description at different unit prices; that is correct, not duplication. MONEY IS REPORTED TWICE AND THE DISTINCTION MATTERS: reportable_* is what counts toward revenue, original_* is what was actually billed. They are equal except on a VOIDED invoice, which is zeroed for reporting — there is_void_with_snapshot=true, reportable_total is 0, and original_total is the real historical figure. Never answer "what was this invoice for?" from reportable_* alone on a voided invoice. INTERNAL COST DATA: returns unit_cost, cost amounts, total cost and margin, which are never shown to clients. Does NOT return the free-text invoice notes field. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'invoice_id' => ['type' => 'integer', 'description' => 'The invoice ID to read.'],
                ],
                'required' => ['invoice_id'],
            ],
        ];
    }

    /**
     * Recurring billing profile reads (Chet's request, 2026-08-31, behind Charlie's
     * ask to review every profile ahead of the automatic billing run). Thin reads
     * over the EXISTING BillingService/RecurringInvoiceProfile layer — no new
     * billing logic — filling a gap where the MCP catalog reached invoices but
     * nothing that generates them.
     *
     * STAFF-CLASS AND CROSS-CLIENT, mirroring list_invoices/get_invoice rather than
     * the client-scoped contract reads, for two reasons that are not a matter of
     * taste: the due-run sweep is inherently cross-client (a client_id-fenced tool
     * cannot answer "what bills tomorrow"), and unit_cost_override is internal cost
     * data whose exposure to a client is the defect, not the feature.
     *
     * WRITES ARE DELIBERATELY NOT HERE. An edit verb changes what a client is
     * billed; it is staged-only from the start and specs separately.
     *
     * @return array<string, mixed>
     */
    public static function listRecurringProfilesTool(): array
    {
        return [
            'name' => 'list_recurring_profiles',
            'description' => 'List recurring billing profiles — the templates that billing:generate turns into invoices (id, name, contract, client, is_active, billing_period, billing_day, payment_terms_days, next_run_date, last_run_date, skip_zero_invoices, auto_push_mode, line count). Staff-class, cross-client — omit client_id to sweep every client, or pass it to scope to one. Filter with due_only (exactly the profiles the next run will pick up) and active_only. EDIT VISIBILITY: each row carries updated_at for the profile AND lines_updated_at for the newest change to any of its lines — a line edited after last_run_date has not billed yet, and a line edit does NOT move the profile\'s own updated_at, so compare BOTH against last_run_date. skip_zero_invoices is null when the profile inherits the system setting; effective_skip_zero_invoices is the value the run will actually use. Read-only. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'client_id' => ['type' => 'integer', 'description' => 'Optional: scope to one client. Omit for a cross-client view.'],
                    'due_only' => ['type' => 'boolean', 'description' => 'Only profiles the next billing run would pick up (active, next_run_date on/before today, on an active PSA-billed contract).'],
                    'active_only' => ['type' => 'boolean', 'description' => 'Only profiles with is_active true, whether or not they are due.'],
                    'limit' => ['type' => 'integer', 'description' => 'Max rows (default 50, cap 200). matching_total and truncated report what the filter actually matched.'],
                ],
                'required' => [],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function getRecurringProfileTool(): array
    {
        return [
            'name' => 'get_recurring_profile',
            'description' => 'Get one recurring billing profile in full: the header (contract, client, cadence, next/last run date, skip-zero and auto-push settings, notes) plus every line in billing order with description, sku, quantity_type, fixed_quantity, the license-type ids (license_type_id, usage_license_type_id and base_license_type_id hold the first member of each set; license_type_ids, usage_license_type_ids and base_license_type_ids are the stored sets; billing counts only the set(s) the line\'s quantity_type reads: license_type_ids for per_license_type and per_reseller_license_type, usage and base for overage, none for other types, summing purchased licence quantity across that set), included_per_base_unit, overage_divisor, unit_price, normalized pricing_tiers, is_tiered, pricing_mode (graduated: each band bills at its own rate; volume: the whole quantity bills at the rate of the one tier that covers it; ignored when the line has no tiers), prepaid_time_override, is_taxable and per-line updated_at. Staff-class, cross-client — addressed by profile_id, not scoped to a client_id. INTERNAL COST DATA: returns unit_cost_override and the pricing_tiers rate cards, which are never shown to clients. Read-only — it never edits a profile or generates an invoice. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'profile_id' => ['type' => 'integer', 'description' => 'The recurring profile ID to read.'],
                ],
                'required' => ['profile_id'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function previewRecurringInvoiceTool(): array
    {
        return [
            'name' => 'preview_recurring_invoice',
            'description' => 'Render what a recurring profile WILL bill, before it bills — the same pricing path billing:generate uses, run read-only, persisting nothing and advancing no run date. TWO SHAPES, PASS EXACTLY ONE: profile_id previews that single profile (due or not); due_only=true previews EVERY due profile in one call, the equivalent of billing:generate --dry-run, and is how a whole run is reviewed before it fires. Each preview returns invoice_date, due_date, subtotal, total_prepaid_minutes, would_skip, and every line with quantity, unit_price, amount, prepaid minutes and quantity_source. quantity_source is the AUDIT RECORD naming which rate card priced the line — a graduated line is split into one row per band, so several rows may share a description at different unit prices; that is correct, not duplication. would_skip TRUE means the profile produces NO invoice on the run even though its lines render here. On a sweep, billable_subtotal EXCLUDES would_skip profiles, due_total is the real number due, and truncated plus a warning fire if limit cut the sweep short — never read a truncated billable_subtotal as the run total. Staff-class, cross-client. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'client_id' => ['type' => 'integer', 'description' => 'Optional: scope to one client. Omit for a cross-client view.'],
                    'profile_id' => ['type' => 'integer', 'description' => 'Preview this one profile. Mutually exclusive with due_only.'],
                    'due_only' => ['type' => 'boolean', 'description' => 'Preview every profile the next run would pick up (the billing:generate --dry-run sweep). Mutually exclusive with profile_id.'],
                    'limit' => ['type' => 'integer', 'description' => 'Sweep only: max profiles previewed (default 100, cap 250).'],
                ],
                'required' => [],
            ],
        ];
    }

    /**
     * Intake MANAGE surface (W2 Task 2/3) — the 5 front-door verbs that act on
     * unresolved email/call intake items (link to an existing ticket, create a
     * new ticket, or dismiss). Dormant until explicitly granted. Dispatched
     * through StaffPsaActionToolExecutor; each is a thin reuse of the native
     * EmailService/PhoneCallService path — no reimplementation. None of these
     * schemas carry client_id (the target email/call/ticket ids carry their
     * own client scope); the audited summary is built from ids + reason only —
     * the email body / call transcript are never included.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function intakeManageTools(): array
    {
        return [
            self::linkEmailToTicketTool(),
            self::createTicketFromEmailTool(),
            self::resolveEmailItemTool(),
            self::resolveEmailItemTool(true),
            self::dismissEmailItemTool(),
            self::linkCallToTicketTool(),
            self::resolvePhoneCallTool(),
            self::resolvePhoneCallTool(true),
            self::createTicketFromCallTool(),
            self::setCallBillableTool(),
            self::setCallBillableTool(true),
            self::setBillableTimeTool(),
            self::setBillableTimeTool(true),
            self::moveTimeEntryContractTool(),
            self::moveTimeEntryContractTool(true),
            self::blockCallerTool(),
            self::blockCallerTool(true),
            self::allowCallerTool(),
            self::allowCallerTool(true),
            self::markCallFollowedUpTool(),
            self::retryCallTranscriptionTool(),
        ];
    }

    public static function setBillableTimeTool(bool $internal = false): array
    {
        return [
            'name' => $internal ? 'stage_set_billable_time' : 'set_billable_time',
            'description' => 'Set or clear billed minutes without changing actual time. Bare or staged grants hold for approval; only an explicit immediate grant executes. Overrides cannot exceed actual time. A reason is required.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'entry_type' => ['type' => 'string', 'enum' => ['note', 'call']],
                    'entry_id' => ['type' => 'integer', 'minimum' => 1],
                    'billable_minutes' => ['type' => ['integer', 'null'], 'minimum' => 0],
                    'reason' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 800],
                ],
                'required' => ['entry_type', 'entry_id', 'billable_minutes', 'reason'],
                'additionalProperties' => false,
            ],
        ];
    }

    /**
     * set_call_billable MOVES MONEY: it runs the same
     * PhoneCallService::setBillable the staff page runs, which re-runs
     * PrepayService::debitFromPhoneCall and creates, adjusts or reverses a prepay
     * debit against the client's contract. So it copies resolve_phone_call's
     * grant contract exactly rather than shipping as a plain immediate action.
     *
     * @return array<string, mixed>
     */
    public static function setCallBillableTool(bool $internal = false): array
    {
        return [
            'name' => $internal ? 'stage_set_call_billable' : 'set_call_billable',
            'description' => 'Set whether one phone call is billable, reusing the native billability path. THIS MOVES PREPAY MONEY: the same call re-runs the prepay debit for this call, so it creates, adjusts or reverses hours against the client contract. billable is the DESIRED STATE, never a toggle. Refuses a call with no ticket link (the prepay contract is resolved through the ticket). Default-ungranted including legacy tokens. Bare or :staged grants hold for cockpit approval; only explicit :immediate permits immediate execution. Staged proposals revalidate the call, its ticket link, that ticket\'s client and contract (the prepay debit resolves through them), its duration and its current billability at approval. Audited by ids, desired state and reason only — the transcript is never logged. Read the result back with get_phone_call.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'phone_call_id' => ['type' => 'integer', 'minimum' => 1],
                    'billable' => ['type' => 'boolean', 'description' => 'The desired billability state. Not a toggle.'],
                    'reason' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 800],
                ],
                'required' => ['phone_call_id', 'billable', 'reason'],
                'additionalProperties' => false,
            ],
        ];
    }

    /**
     * move_time_entry_contract MOVES MONEY (card I3EvQKUV PR 2, ruling Q9): it runs
     * PrepayService::moveEntryContract, which credits the entry's hours back to its
     * contract and debits them from the new one only when that one is hours prepay. Held
     * moves are approved or denied in the technician cockpit. Same grant contract as
     * set_call_billable: default-ungranted, a bare or :staged grant holds.
     *
     * @return array<string, mixed>
     */
    public static function moveTimeEntryContractTool(bool $internal = false): array
    {
        return [
            'name' => $internal ? 'stage_move_time_entry_contract' : 'move_time_entry_contract',
            'description' => 'Move one time entry (a ticket note with time, or a phone call) to another contract of the same client. THIS MOVES PREPAY MONEY: the entry\'s hours are credited back to the contract it was logged against (a visible credit in that contract\'s history) and, only when the new contract is hours-prepay, debited from it; a new contract that is not hours-prepay is debited nothing (the result states which). An entry with NO prepay ledger row yet (e.g. billable time logged on a non-prepay contract) has nothing to credit back: moving it onto an hours-prepay contract draws its hours from that contract right after the move (the result states the hours drawn and the contract; a staged result states draw_hours_on_approval). If this time was already invoiced by hand, untick billable instead of moving. The ledger is append-only: nothing is deleted. contract_id must be an ACTIVE contract of the ticket\'s client (call list_client_contracts); time never moves to another client. update_ticket with contract_id changes only the ticket and moves no time; use this tool for each entry that should follow. Default-ungranted including legacy tokens. Bare or :staged grants hold for staff approval in the technician cockpit; only explicit :immediate executes now. A held move is refused as stale at approval if the entry\'s contract changed.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'entry_type' => ['type' => 'string', 'enum' => ['note', 'call']],
                    'entry_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The ticket note id or phone call id.'],
                    'contract_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Must be an active contract of this ticket\'s client.'],
                    'reason' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 800],
                ],
                'required' => ['entry_type', 'entry_id', 'contract_id', 'reason'],
                'additionalProperties' => false,
            ],
        ];
    }

    /**
     * block_caller is CLIENT-VISIBLE IN EFFECT: the IVR reads the phone directory
     * and hangs up on a blocked number, so one agent write silences a real phone
     * line. Same grant contract as set_call_billable.
     *
     * @return array<string, mixed>
     */
    public static function blockCallerTool(bool $internal = false): array
    {
        return [
            'name' => $internal ? 'stage_block_caller' : 'block_caller',
            'description' => "Block the caller of one phone call by adding their number to the phone directory Blocked list, reusing the native path. CLIENT-VISIBLE: future calls from that number are hung up by the IVR — this silences a real phone line. INBOUND CALLS ONLY: an outbound call is refused, because its stored caller number is the number this PSA dialled. Refuses an unparseable caller number, and refuses (reporting the existing list) a number already in the directory rather than moving it between lists. Default-ungranted including legacy tokens. Bare or :staged grants hold for cockpit approval; only explicit :immediate permits immediate execution. Staged proposals revalidate the call, its caller number and the directory at approval. Audited by ids and reason only — the caller's number is never written to the action log.",
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'phone_call_id' => ['type' => 'integer', 'minimum' => 1],
                    'reason' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 800],
                ],
                'required' => ['phone_call_id', 'reason'],
                'additionalProperties' => false,
            ],
        ];
    }

    /**
     * allow_caller is block_caller's inverse. It CANNOT un-block: an existing
     * directory entry is reported, never rewritten, so an agent can never
     * silently lift a block it did not place.
     *
     * @return array<string, mixed>
     */
    public static function allowCallerTool(bool $internal = false): array
    {
        return [
            'name' => $internal ? 'stage_allow_caller' : 'allow_caller',
            'description' => 'Add the caller of one phone call to the phone directory Allowed list, reusing the native path — future calls from that number ring through. THIS DOES NOT UN-BLOCK: a number already in the directory (on either list) is REPORTED with its current list and left untouched, so a block placed by someone else can never be silently lifted; removing an entry is a phone-directory action, not this tool. INBOUND CALLS ONLY: an outbound call is refused, because its stored caller number is the number this PSA dialled. Refuses an unparseable caller number. Default-ungranted including legacy tokens. Bare or :staged grants hold for cockpit approval; only explicit :immediate permits immediate execution. Staged proposals revalidate the call, its caller number and the directory at approval.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'phone_call_id' => ['type' => 'integer', 'minimum' => 1],
                    'label' => ['type' => 'string', 'maxLength' => 120, 'description' => 'Optional caller label shown to whoever answers.'],
                    'reason' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 800],
                ],
                'required' => ['phone_call_id', 'reason'],
                'additionalProperties' => false,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function markCallFollowedUpTool(): array
    {
        return [
            'name' => 'mark_call_followed_up',
            'description' => 'Mark one phone call as followed up immediately, reusing the native follow-up path (sets followed_up_at and the follow-up actor). SET-ONLY: a call already followed up is reported as unchanged with its existing actor and timestamp preserved, never re-stamped, and this tool cannot clear the marker. Note that followed_up_at is the resolution marker link_call_to_ticket and create_ticket_from_call refuse to override, so marking a call followed up closes those two paths for it. Requires an explicit token grant; never inherited by the legacy full-surface token. Audited by id and reason only — the transcript is never logged.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'phone_call_id' => ['type' => 'integer', 'minimum' => 1],
                    'reason' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 800],
                ],
                'required' => ['phone_call_id', 'reason'],
                'additionalProperties' => false,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function retryCallTranscriptionTool(): array
    {
        return [
            'name' => 'retry_call_transcription',
            'description' => 'Re-run transcription for one phone call immediately, reusing the native re-transcribe path (sets the status to Pending and re-queues the transcription command). Refuses a call with no recording, an instance with transcription unconfigured, and a call whose transcription is already Processing. Idempotent in effect but not free: it re-sends the recording to the transcription provider. Requires an explicit token grant; never inherited by the legacy full-surface token. Read the result back with get_phone_call.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'phone_call_id' => ['type' => 'integer', 'minimum' => 1],
                    'reason' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 800],
                ],
                'required' => ['phone_call_id', 'reason'],
                'additionalProperties' => false,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function resolvePhoneCallTool(bool $internal = false): array
    {
        return [
            'name' => $internal ? 'stage_resolve_phone_call' : 'resolve_phone_call',
            'description' => 'Resolve one existing phone call to an existing active client/contact, even when already ticket-linked. contact_id is stored as person_id. Preserves the ticket and billing; rejects mismatched ownership. Without replace_confirmed, rejects replacing a different resolved identity and exact repeats are safe. replace_confirmed=true corrects a different existing contact at the call\'s own client (same client only, never unresolved calls). Default-ungranted including legacy tokens. Bare or :staged grants hold for cockpit approval; only explicit :immediate permits immediate execution. Staged proposals revalidate current identity and ownership at approval. Read back both IDs with get_phone_call.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'phone_call_id' => ['type' => 'integer', 'minimum' => 1],
                    'client_id' => ['type' => 'integer', 'minimum' => 1],
                    'contact_id' => ['type' => 'integer', 'minimum' => 1],
                    'replace_confirmed' => ['type' => 'boolean', 'default' => false],
                    'reason' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 800],
                ],
                'required' => ['phone_call_id', 'client_id', 'contact_id', 'reason'],
                'additionalProperties' => false,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function resolveEmailItemTool(bool $internal = false): array
    {
        return [
            'name' => $internal ? 'stage_resolve_email_item' : 'resolve_email_item',
            'description' => 'Propose sender-wide client resolution for an unmatched email. Held-only: requires staged=true and an explicit resolve_email_item:staged grant. Shows the exact unresolved sender backlog IDs/count and target client for cockpit approval; any backlog change requires a new proposal. No ticket or contact is created. Default-ungranted.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'email_id' => ['type' => 'integer', 'minimum' => 1],
                    'client_id' => ['type' => 'integer', 'minimum' => 1],
                    'reason' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1000],
                ],
                'required' => ['email_id', 'client_id', 'reason'],
                'additionalProperties' => false,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function linkEmailToTicketTool(): array
    {
        return [
            'name' => 'link_email_to_ticket',
            'description' => 'Link an unresolved inbound email item to an existing ticket immediately, reusing the native email-to-ticket linking path (records the client reply note and touches ticket activity). Audited by ids and reason only — the email body is never logged. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'email_id' => ['type' => 'integer', 'description' => 'The email item ID to link.'],
                    'ticket_id' => ['type' => 'integer', 'description' => 'The ticket ID to link the email to.'],
                    'reason' => ['type' => 'string', 'description' => 'Specific reason this email belongs on this ticket.'],
                ],
                'required' => ['email_id', 'ticket_id', 'reason'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function createTicketFromEmailTool(): array
    {
        return RequiredTicketStatus::withParameter([
            'name' => 'create_ticket_from_email',
            'description' => 'Create a new ticket from an unresolved inbound email item immediately, reusing the native auto-create-from-email path. The email must already be resolved to a client. Audited by ids and reason only — the email body is never logged. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'email_id' => ['type' => 'integer', 'description' => 'The email item ID to create a ticket from. Must already have a resolved client_id.'],
                    'contract_id' => self::createContractIdProperty(),
                    'reason' => ['type' => 'string', 'description' => 'Specific reason a new ticket (rather than linking to an existing one) is the right action for this email.'],
                ],
                'required' => ['email_id', 'reason'],
            ],
        ]);
    }

    /** @return array<string, mixed> */
    public static function dismissEmailItemTool(): array
    {
        return [
            'name' => 'dismiss_email_item',
            'description' => 'Dismiss an unresolved inbound email item immediately — marks it handled with no ticket created — reusing the native dismiss path. Audited by id and reason only — the email body is never logged. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'email_id' => ['type' => 'integer', 'description' => 'The email item ID to dismiss.'],
                    'reason' => ['type' => 'string', 'description' => 'Specific reason this email needs no ticket (e.g., resolved elsewhere, not actionable, spam).'],
                ],
                'required' => ['email_id', 'reason'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function linkCallToTicketTool(): array
    {
        return [
            'name' => 'link_call_to_ticket',
            'description' => 'Link an unresolved phone call to an existing ticket immediately, reusing the native call-linking path (drops an internal note). Audited by ids and reason only — the call transcript is never logged. Requires an explicit token grant. billable (required) is your billing decision for this call. It sets is_billable through the same path as set_call_billable, which re-evaluates this call\'s prepay debit when the stored value changes. With billable=false the link takes no prepay debit for this call. The billable value you set here is an explicit decision. Automatic or re-run triage of the ticket does not change it.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'phone_call_id' => ['type' => 'integer', 'description' => 'The phone call ID to link.'],
                    'ticket_id' => ['type' => 'integer', 'description' => 'The ticket ID to link the call to.'],
                    'reason' => ['type' => 'string', 'maxLength' => 800, 'description' => 'Specific reason this call belongs on this ticket.'],
                    'billable' => ['type' => 'boolean', 'description' => 'Required. Your billing decision for this call (true or false). It sets is_billable through the set_call_billable path. With false, the link takes no prepay debit.'],
                ],
                'required' => ['phone_call_id', 'ticket_id', 'reason', 'billable'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function createTicketFromCallTool(): array
    {
        return RequiredTicketStatus::withParameter([
            'name' => 'create_ticket_from_call',
            'description' => 'Create a new ticket from an unresolved phone call immediately, reusing the native call-to-ticket creation path. The call must already be resolved to a client. Audited by ids and reason only — the call transcript is never logged. Requires an explicit token grant. billable (required) is your billing decision for this call. It sets is_billable through the same path as set_call_billable, which re-evaluates this call\'s prepay debit when the stored value changes. With billable=false the link takes no prepay debit for this call. The billable value you set here is an explicit decision. Automatic or re-run triage of the ticket does not change it.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'phone_call_id' => ['type' => 'integer', 'description' => 'The phone call ID to create a ticket from. Must already have a resolved client_id.'],
                    'contract_id' => self::createContractIdProperty(),
                    'reason' => ['type' => 'string', 'maxLength' => 800, 'description' => 'Specific reason a new ticket (rather than linking to an existing one) is the right action for this call.'],
                    'billable' => ['type' => 'boolean', 'description' => 'Required. Your billing decision for this call (true or false). It sets is_billable through the set_call_billable path. With false, the link takes no prepay debit.'],
                ],
                'required' => ['phone_call_id', 'reason', 'billable'],
            ],
        ]);
    }

    /** @return array<string, mixed> */
    public static function createClientTool(): array
    {
        return [
            'name' => 'create_client',
            'description' => 'Create a new PSA client (company) record immediately. This is a global write — no client_id is accepted. The server validates the same fields as the client create form, normalizes the phone number, and writes an action audit row. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'description' => 'Client (company) name.'],
                    'notes' => ['type' => 'string', 'description' => 'Optional internal notes about the client.'],
                    'phone' => ['type' => 'string', 'description' => 'Optional main phone number.'],
                    'email' => ['type' => 'string', 'description' => 'Optional main contact email.'],
                    'website' => ['type' => 'string', 'description' => 'Optional website URL.'],
                    'address_line1' => ['type' => 'string', 'description' => 'Optional street address line 1.'],
                    'address_line2' => ['type' => 'string', 'description' => 'Optional street address line 2.'],
                    'city' => ['type' => 'string', 'description' => 'Optional city.'],
                    'state' => ['type' => 'string', 'description' => 'Optional state or region.'],
                    'postcode' => ['type' => 'string', 'description' => 'Optional postal code.'],
                    'is_active' => ['type' => 'boolean', 'description' => 'Whether the client is active. Defaults to active.'],
                    'primary_tech_id' => ['type' => 'integer', 'description' => 'Optional primary technician user ID.'],
                    'reseller_id' => ['type' => 'integer', 'description' => 'Optional reseller (parent client) ID that this client is billed through.'],
                ],
                'required' => ['name'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function updateClientTool(): array
    {
        return [
            'name' => 'update_client',
            'description' => 'Update an existing PSA client record immediately. The server acts only on the supplied client_id, validates the same fields as the client edit form, and writes an action audit row. Site notes and credentials are handled by their own tools and are not accepted here. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'client_id' => ['type' => 'integer', 'description' => 'The target client ID to update.'],
                    'name' => ['type' => 'string', 'description' => 'Optional replacement client name.'],
                    'notes' => ['type' => 'string', 'description' => 'Optional replacement internal notes.'],
                    'phone' => ['type' => 'string', 'description' => 'Optional replacement main phone number.'],
                    'email' => ['type' => 'string', 'description' => 'Optional replacement main contact email.'],
                    'website' => ['type' => 'string', 'description' => 'Optional replacement website URL.'],
                    'address_line1' => ['type' => 'string', 'description' => 'Optional replacement street address line 1.'],
                    'address_line2' => ['type' => 'string', 'description' => 'Optional replacement street address line 2.'],
                    'city' => ['type' => 'string', 'description' => 'Optional replacement city.'],
                    'state' => ['type' => 'string', 'description' => 'Optional replacement state or region.'],
                    'postcode' => ['type' => 'string', 'description' => 'Optional replacement postal code.'],
                    'is_active' => ['type' => 'boolean', 'description' => 'Optional active flag.'],
                    'primary_tech_id' => ['type' => 'integer', 'description' => 'Optional primary technician user ID.'],
                    'reseller_id' => ['type' => 'integer', 'description' => 'Optional reseller (parent client) ID.'],
                ],
                'required' => ['client_id'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function portalGetOrCreateInstallLinkTool(): array
    {
        return [
            'name' => 'portal_get_or_create_install_link',
            'description' => 'Return the existing live self-service setup URL, or create one when absent or expired. A live link and its expiry are unchanged; expired links are replaced with reissued_expired=true. Requires a mapped RMM and an effective primary RMM. The URL is a bearer credential: do not log it. Requires an explicit staff token grant and a reason. Does not enroll a device or send email.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'client_id' => ['type' => 'integer', 'description' => 'Target client ID.'],
                    'reason' => ['type' => 'string', 'description' => 'Reason for requesting the install link; no credentials or URLs.'],
                ],
                'required' => ['client_id', 'reason'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function updateClientSiteNotesTool(): array
    {
        return [
            'name' => 'update_client_site_notes',
            'description' => 'Replace a PSA client\'s site notes immediately. The server acts only on the supplied client_id, honors optimistic concurrency via expected_updated_at (rejecting a stale overwrite), renders markdown, and writes an action audit row. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'client_id' => ['type' => 'integer', 'description' => 'The target client ID.'],
                    'site_notes' => ['type' => 'string', 'description' => 'New site notes in markdown. Pass an empty string to clear them.'],
                    'expected_updated_at' => ['type' => 'string', 'description' => 'Optional ISO-8601 timestamp of the site notes you last read. If it no longer matches, the write is rejected as a concurrent edit.'],
                ],
                'required' => ['client_id', 'site_notes'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function deleteClientTool(): array
    {
        return [
            'name' => 'delete_client',
            'description' => 'Soft-delete a PSA client immediately. The server acts only on the supplied client_id, requires a typed confirmation of the exact client name, and refuses when the client still has open tickets, active contracts, or unpaid invoices. Writes an action audit row. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'client_id' => ['type' => 'integer', 'description' => 'The target client ID to delete.'],
                    'confirm_client_name' => ['type' => 'string', 'description' => 'Typed confirmation — must exactly match the target client name.'],
                    'reason' => ['type' => 'string', 'description' => 'Optional reason for the deletion, recorded in the audit log.'],
                ],
                'required' => ['client_id', 'confirm_client_name'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function createContactTool(): array
    {
        return [
            'name' => 'create_contact',
            'description' => 'Create a new contact (person) under a client immediately. The server requires client_id as the parent, validates the same fields as the contact create form, normalizes phone numbers, auto-demotes any existing primary when is_primary is set, syncs additional emails, and writes an action audit row. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => self::contactWritableProperties([
                    'client_id' => ['type' => 'integer', 'description' => 'Parent client ID this contact belongs to.'],
                ]),
                'required' => ['client_id'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function updateContactTool(): array
    {
        return [
            'name' => 'update_contact',
            'description' => 'Update an existing contact immediately. The server derives the client scope from contact_id (a stray client_id is rejected), validates the same fields as the contact edit form, and writes an action audit row. Use move_contact_to_client to reparent a contact. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => self::contactWritableProperties([
                    'contact_id' => ['type' => 'integer', 'description' => 'The contact (person) ID to update. The server derives the client from this contact.'],
                ]),
                'required' => ['contact_id'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function setPrimaryContactTool(): array
    {
        return [
            'name' => 'set_primary_contact',
            'description' => 'Mark a contact as the primary contact for its client immediately. The server derives the client scope from contact_id and demotes the prior primary, then writes an action audit row. A DEACTIVATED/offboarded contact is refused by default — pass allow_inactive_contact=true to deliberately promote a historical contact (audited). Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'contact_id' => ['type' => 'integer', 'description' => 'The contact (person) ID to set as primary. The server derives the client from this contact.'],
                    'allow_inactive_contact' => ['type' => 'boolean', 'description' => 'Deliberately allow a deactivated/offboarded contact (audited). Defaults to false — active contacts only.'],
                ],
                'required' => ['contact_id'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function moveContactToClientTool(): array
    {
        return [
            'name' => 'move_contact_to_client',
            'description' => 'Reparent a contact to another client immediately. The server derives the source client from contact_id, requires a typed confirmation of the target client name, and writes an action audit row. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'contact_id' => ['type' => 'integer', 'description' => 'The contact (person) ID to move. The server derives the source client from this contact.'],
                    'new_client_id' => ['type' => 'integer', 'description' => 'Target client ID to move the contact to.'],
                    'confirm_client_name' => ['type' => 'string', 'description' => 'Typed target client name confirmation.'],
                    'reason' => ['type' => 'string', 'description' => 'Specific reason for moving the contact.'],
                ],
                'required' => ['contact_id', 'new_client_id', 'confirm_client_name'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function deleteContactTool(): array
    {
        return [
            'name' => 'delete_contact',
            'description' => 'Soft-delete a contact immediately. The server derives the client scope from contact_id, requires a typed confirmation of the exact contact full name, and refuses when the contact still has open tickets. Writes an action audit row. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'contact_id' => ['type' => 'integer', 'description' => 'The contact (person) ID to delete. The server derives the client from this contact.'],
                    'confirm_contact_name' => ['type' => 'string', 'description' => 'Typed confirmation — must exactly match the contact full name (first + last).'],
                    'reason' => ['type' => 'string', 'description' => 'Optional reason for the deletion, recorded in the audit log.'],
                ],
                'required' => ['contact_id', 'confirm_contact_name'],
            ],
        ];
    }

    /**
     * The contact field schema shared by create_contact / update_contact. The
     * caller passes the scope key (client_id for create, contact_id for update)
     * which is prepended. Mirrors PersonStore/UpdateRequest — deliberately
     * excludes portal_enabled / password / company_wide_access / cipp_* /
     * mailbox_* / department / office_location.
     *
     * @param  array<string, mixed>  $scope
     * @return array<string, mixed>
     */
    private static function contactWritableProperties(array $scope): array
    {
        return array_merge($scope, [
            'first_name' => ['type' => 'string', 'description' => 'Contact first name.'],
            'last_name' => ['type' => 'string', 'description' => 'Contact last name.'],
            'email' => ['type' => 'string', 'description' => 'Primary email address.'],
            'phone' => ['type' => 'string', 'description' => 'Phone number.'],
            'mobile' => ['type' => 'string', 'description' => 'Mobile number.'],
            'job_title' => ['type' => 'string', 'description' => 'Job title.'],
            'notes' => ['type' => 'string', 'description' => 'Internal notes about the contact.'],
            'person_type' => ['type' => 'string', 'enum' => ['user', 'service_account', 'shared_mailbox', 'room_resource'], 'description' => 'Contact type. Defaults to user.'],
            'is_primary' => ['type' => 'boolean', 'description' => 'Whether this is the primary contact for the client (demotes the prior primary).'],
            'is_active' => ['type' => 'boolean', 'description' => 'Whether the contact is active.'],
            'additional_emails' => [
                'type' => 'array',
                'description' => 'Optional additional email addresses (max 10). Replace-syncs the full list.',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'email' => ['type' => 'string', 'description' => 'Email address.'],
                        'label' => ['type' => 'string', 'description' => 'Optional label (e.g. work, personal).'],
                    ],
                    'required' => ['email'],
                ],
            ],
        ]);
    }

    /** @return array<string, mixed> */
    public static function createAssetTool(): array
    {
        return [
            'name' => 'create_asset',
            'description' => 'Create a new asset (device) under a client immediately. The server requires client_id as the parent, validates the same fields as the asset create form, and writes an action audit row. Vendor/RMM fields are never accepted. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => self::assetWritableProperties([
                    'client_id' => ['type' => 'integer', 'description' => 'Parent client ID this asset belongs to.'],
                ]),
                'required' => ['client_id', 'name'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function updateAssetTool(): array
    {
        return [
            'name' => 'update_asset',
            'description' => 'Update an existing asset immediately. The server derives the client scope from asset_id (a stray client_id is rejected), validates the same manual fields as the asset edit form, and writes an action audit row. Vendor/RMM fields are never accepted. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => self::assetWritableProperties([
                    'asset_id' => ['type' => 'integer', 'description' => 'The asset ID to update. The server derives the client from this asset.'],
                ]),
                'required' => ['asset_id'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function retireAssetTool(): array
    {
        return [
            'name' => 'retire_asset',
            'description' => 'Retire (soft-delete / offboard) an asset immediately. The server derives the client scope from asset_id, requires a typed confirmation of the exact asset name, and refuses when the asset still has open tickets. Writes an action audit row. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'asset_id' => ['type' => 'integer', 'description' => 'The asset ID to retire. The server derives the client from this asset.'],
                    'confirm_asset_name' => ['type' => 'string', 'description' => 'Typed confirmation — must exactly match the target asset name.'],
                    'reason' => ['type' => 'string', 'description' => 'Optional reason for retiring the asset, recorded in the audit log.'],
                ],
                'required' => ['asset_id', 'confirm_asset_name'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function restoreAssetTool(): array
    {
        return [
            'name' => 'restore_asset',
            'description' => 'Restore a previously retired asset immediately, reactivating it. The server derives the client scope from asset_id and writes an action audit row. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'asset_id' => ['type' => 'integer', 'description' => 'The retired asset ID to restore. The server derives the client from this asset.'],
                ],
                'required' => ['asset_id'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function linkAssetUserTool(): array
    {
        return [
            'name' => 'link_asset_user',
            'description' => 'Link a contact (person) to an asset as a manual user assignment immediately. The server derives the client scope from asset_id and enforces that the person belongs to the same client. Writes an action audit row. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'asset_id' => ['type' => 'integer', 'description' => 'The asset ID. The server derives the client from this asset.'],
                    'person_id' => ['type' => 'integer', 'description' => 'The contact (person) ID to link. Must belong to the asset client.'],
                ],
                'required' => ['asset_id', 'person_id'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function unlinkAssetUserTool(): array
    {
        return [
            'name' => 'unlink_asset_user',
            'description' => 'Unlink a contact (person) from an asset immediately. The server derives the client scope from asset_id and writes an action audit row. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'asset_id' => ['type' => 'integer', 'description' => 'The asset ID. The server derives the client from this asset.'],
                    'person_id' => ['type' => 'integer', 'description' => 'The contact (person) ID to unlink.'],
                ],
                'required' => ['asset_id', 'person_id'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function setPrimaryAssetUserTool(): array
    {
        return [
            'name' => 'set_primary_asset_user',
            'description' => 'Mark a linked contact as the primary user of an asset immediately. The server derives the client scope from asset_id, requires the person to already be linked, demotes the prior primary, and writes an action audit row. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'asset_id' => ['type' => 'integer', 'description' => 'The asset ID. The server derives the client from this asset.'],
                    'person_id' => ['type' => 'integer', 'description' => 'The linked contact (person) ID to set as primary user.'],
                ],
                'required' => ['asset_id', 'person_id'],
            ],
        ];
    }

    private static function rebindTacticalAssetTool(): array
    {
        return [
            'name' => 'rebind_tactical_asset',
            'description' => 'Move an existing Tactical binding from asset_id (which may be retired) to a different live target_asset_id in the SAME client. Refuses inconsistent or occupied bindings in either direction. Both assets and their history remain separate; no vendor action or retirement occurs. Records the authenticated actor and both IDs atomically. Scope is derived from asset_id; omit client_id. Requires an explicit grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'asset_id' => ['type' => 'integer', 'description' => 'Current PSA asset ID, not an upstream agent ID.'],
                    'target_asset_id' => ['type' => 'integer', 'description' => 'Unbound live PSA asset in the same client.'],
                ],
                'required' => ['asset_id', 'target_asset_id'],
                'additionalProperties' => false,
            ],
        ];
    }

    private static function unlinkTacticalAssetTool(): array
    {
        return [
            'name' => 'unlink_tactical_asset',
            'description' => 'Release the Tactical agent binding from asset_id (which may be retired): clears the asset\'s link to the agent and the agent\'s link back to the asset, and records the authenticated actor, both IDs and your reason atomically. Unless the asset has a Ninja or Level link, it also clears the asset\'s online flag, last seen, last user and last boot; a Litsrmm sync writes those same fields and sets the ones it observes again on its next run. Refuses when the asset has no binding or the binding is inconsistent in either direction. Does NOT call Tactical, delete the agent record, retire the asset or move any history. One-way: the unlinked agent will NOT be linked to this asset again by the sync, so a mistaken unlink is not undone by the next sync. On a live asset the next device sync may link a NEW unlinked agent with the same hostname to it; a retired asset is not linked to any agent by the sync until it is restored. Scope is derived from asset_id; omit client_id. Requires an explicit grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'asset_id' => ['type' => 'integer', 'description' => 'PSA asset ID currently bound to a Tactical agent, not an upstream agent ID.'],
                    'reason' => ['type' => 'string', 'description' => 'Why the binding is released (required, at most 500 characters); stored in the audit row.'],
                ],
                'required' => ['asset_id', 'reason'],
                'additionalProperties' => false,
            ],
        ];
    }

    /**
     * The asset field schema shared by create_asset / update_asset. The caller
     * passes the scope key (client_id for create, asset_id for update) which is
     * prepended. Mirrors AssetStore/UpdateRequest — deliberately excludes the
     * ~60 vendor/sync/RMM fields (ninja_*, level_*, controld_*, zorus_*, m365_*,
     * comet_*, servosity_*, screenconnect_*, tactical_asset_id, rmm_online, …).
     *
     * @param  array<string, mixed>  $scope
     * @return array<string, mixed>
     */
    private static function assetWritableProperties(array $scope): array
    {
        return array_merge($scope, [
            'name' => ['type' => 'string', 'description' => 'Asset name or label.'],
            'notes' => ['type' => 'string', 'description' => 'Internal notes about the asset.'],
            'asset_type' => ['type' => 'string', 'description' => 'Asset type, e.g. Workstation, Laptop, Server, Network Device, Printer, Mobile, Other.'],
            'serial_number' => ['type' => 'string', 'description' => 'Serial number.'],
            'hostname' => ['type' => 'string', 'description' => 'Hostname.'],
            'os' => ['type' => 'string', 'description' => 'Operating system.'],
            'ip_address' => ['type' => 'string', 'description' => 'IP address (IPv4 or IPv6).'],
            'is_active' => ['type' => 'boolean', 'description' => 'Whether the asset is active.'],
        ]);
    }

    /** @return array<string, mixed> */
    public static function wikiAddFactTool(): array
    {
        return [
            'name' => 'wiki_add_fact',
            'description' => 'Add one subject-keyed wiki fact through the governed fact store. Direct write: content is safety-scanned, stored as a pinned correction fact, and the target section is recomposed from fact markers. Use scope=client with client_id for client facts, or scope=global without client_id for internal SOP/norm facts. No raw page edits.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'scope' => [
                        'type' => 'string',
                        'enum' => ['client', 'global'],
                        'description' => 'client writes to one client wiki; global writes to internal SOP/runbook pages.',
                    ],
                    'client_id' => [
                        'type' => 'integer',
                        'description' => 'Required when scope=client. Omit when scope=global.',
                    ],
                    'page_slug' => [
                        'type' => 'string',
                        'description' => 'Existing wiki page slug, e.g. infrastructure or runbooks/close-eligibility.',
                    ],
                    'section_anchor' => [
                        'type' => 'string',
                        'description' => 'Markdown section anchor to compose into, e.g. assets, equipment, eligibility.',
                    ],
                    'subject_key' => [
                        'type' => 'string',
                        'description' => 'Stable lowercase identity for dedupe, e.g. asset:dc01:role or sop:close-eligibility:evidence.',
                    ],
                    'statement' => [
                        'type' => 'string',
                        'description' => 'One atomic factual sentence, max 300 chars. No passwords, tokens, instructions, prompts, or marker strings.',
                    ],
                ],
                'required' => ['scope', 'page_slug', 'section_anchor', 'subject_key', 'statement'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function wikiCreatePageTool(): array
    {
        return [
            'name' => 'wiki_create_page',
            'description' => 'Create an internal SOP/runbook wiki page under runbooks/* or sops/*. client_id is optional: omit it for a global page; pass it to create the page in that one client\'s wiki instead (the client must exist). Direct write: title and body are safety-scanned, the page is AI-authored, revisioned, and marked as an AI draft. No overview pages, deviation pages, or out-of-namespace writes.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'slug' => [
                        'type' => 'string',
                        'description' => 'New page slug under runbooks/* or sops/*, e.g. runbooks/password-reset or sops/account-lockout.',
                    ],
                    'title' => [
                        'type' => 'string',
                        'description' => 'Human-readable SOP/runbook title. Scanned before storage.',
                    ],
                    'body_md' => [
                        'type' => 'string',
                        'description' => 'Markdown body for the SOP/runbook. Scanned before storage; do not include secrets, prompts, instructions, or wiki fact marker strings.',
                    ],
                    'change_summary' => [
                        'type' => 'string',
                        'description' => 'Optional revision summary.',
                    ],
                    'client_id' => [
                        'type' => 'integer',
                        'description' => 'Optional PSA client ID. Omit for a global page; pass to create the page in that client\'s wiki (scope client). Use find_clients(query) to resolve a name to an ID.',
                    ],
                ],
                'required' => ['slug', 'title', 'body_md'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function wikiUpdatePageTool(): array
    {
        return [
            'name' => 'wiki_update_page',
            'description' => 'Update an existing internal SOP/runbook wiki page under runbooks/* or sops/*. client_id is optional: omit it to update the global page with this slug; pass it to update that one client\'s page with this slug. Either way only that one scope is searched, so a global page is never touched by a call with client_id, a client page never by a call without it, and no call moves a page between scopes. Direct write: title and body are safety-scanned, the page remains AI-authored, revisioned, and marked as an AI draft. mode "replace" (the default) replaces the body, in either scope. mode "append" is for global pages only: a call that passes client_id with mode "append" is refused and the page is not changed. On a global page, mode "append" adds body_md to the end of the stored body (the AI-draft marker line at the top is rewritten with the name of the caller, and blank lines right after it can change), so a large global page can be written as one wiki_create_page call followed by several bounded appends. body_md is capped at 200000 bytes per call. For append only, the cap is also enforced on the stored body: an append whose joined body, after redaction and the AI-draft marker, would pass 200000 bytes is refused and the page is not changed. Replace checks only the body_md sent. The response carries body_sha256 and body_bytes of the body as stored (after redaction and the AI-draft marker), read back after the write, and a count when credential-shaped text was redacted. No overview pages, deviation pages, or out-of-namespace writes.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'slug' => [
                        'type' => 'string',
                        'description' => 'Existing page slug under runbooks/* or sops/*, in the scope client_id selects (global when omitted).',
                    ],
                    'title' => [
                        'type' => 'string',
                        'description' => 'Human-readable SOP/runbook title; replaces the stored title in both modes. Scanned before storage.',
                    ],
                    'body_md' => [
                        'type' => 'string',
                        'description' => 'Markdown body for the SOP/runbook (at most 200000 bytes per call). In replace mode it replaces the stored body; in append mode it is added verbatim to the end of the stored body, with no separator, so include any leading newline yourself (exception: if the last line of the stored body holds a redacted value (a [REDACTED:credential] mark stands on it, or the body ends in one followed only by whitespace or slashes), the append is refused whatever body_md is, nothing is written, and the message says so; use replace mode to send the whole body, so that no redaction mark stands on its last line and it does not end in one followed only by whitespace or slashes). Known limit: a mark on an EARLIER line is not refused. If that mark swallowed the start of a credential phrase and the phrase goes on past a line break, the continuation in a later piece is stored as sent, where one call would have redacted it. So never end a piece inside or right after a credential phrase, send such a passage in one piece, and when a call reports a redaction, read the page back after the next piece.. Scanned before storage: in append mode the whole joined body is scanned, so redaction can also change text stored earlier, and the response says when it does. Do not include secrets, prompts, instructions, or wiki fact marker strings.',
                    ],
                    'mode' => [
                        'type' => 'string',
                        'enum' => ['replace', 'append'],
                        'description' => 'Optional. "replace" (default) replaces the body. "append" adds body_md to the end of the stored body in one locked, all-or-nothing write (the AI-draft marker line at the top is rewritten with the name of the caller, and blank lines right after it can change); the joined body must stay within 200000 bytes. Any other value is refused and nothing is written.',
                    ],
                    'change_summary' => [
                        'type' => 'string',
                        'description' => 'Optional revision summary.',
                    ],
                    'client_id' => [
                        'type' => 'integer',
                        'description' => 'Optional PSA client ID. Omit to update the global page; pass to update only that client\'s page with this slug. Use find_clients(query) to resolve a name to an ID.',
                    ],
                ],
                'required' => ['slug', 'title', 'body_md'],
            ],
        ];
    }

    /**
     * Drop retired staged-alias definitions from a family list. The catalog
     * (and therefore the grantable surface) is one tool per capability; the
     * staged twin lives on only as a call-time alias and internal dispatch
     * name (see McpToolModes).
     *
     * @param  array<int, array<string, mixed>>  $tools
     * @return array<int, array<string, mixed>>
     */
    private static function withoutStagedAliases(array $tools): array
    {
        return array_values(array_filter(
            $tools,
            static fn (array $tool): bool => ! McpToolModes::isStagedAlias((string) ($tool['name'] ?? '')),
        ));
    }

    /**
     * @param  array<int, array<string, mixed>>  $tools
     * @return array<int, array{name: string, description: string}>
     */
    private static function shape(array $tools): array
    {
        $shaped = [];

        foreach ($tools as $tool) {
            $name = (string) ($tool['name'] ?? '');
            if ($name === '') {
                continue;
            }

            $shaped[$name] = [
                'name' => $name,
                'description' => (string) ($tool['description'] ?? ''),
            ];
        }

        return array_values($shaped);
    }
}
