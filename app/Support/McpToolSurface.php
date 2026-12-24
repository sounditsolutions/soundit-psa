<?php

namespace App\Support;

use App\Services\Assistant\AssistantToolDefinitions;
use App\Services\Chet\ChetDataSurfaceTools;
use App\Services\Chet\OperatorBridgeTools;

/**
 * The staff MCP tool surface, classified per tool (psa-ve9v).
 *
 * Three sources of truth meet here:
 *  - the GRANT CATALOG ({@see McpToolRegistry::groups()}) — every tool that is
 *    built and token-grantable, deliberately ungated on integration config so
 *    operators can pre-grant dormant surfaces;
 *  - the LIVE surface (the config-gated assembly `tools/list` publishes) —
 *    what this instance can actually execute right now;
 *  - the caller's token grants ({@see McpStaffController::toolAllowed()}).
 *
 * From those, every catalog tool gets exactly one STATE, named for its remedy:
 *  - granted             — in this token's allowlist and live: callable now.
 *  - available_ungranted — built and configured, not in this token: an
 *    operator token grant enables it.
 *  - unavailable_config  — built but its integration is switched off or not
 *    configured on this instance: re-enabling it in Settings > Integrations
 *    or adding its credentials, not a token grant. Both causes land here, so
 *    the copy must name both remedies (psa-wzjzz made the switch a gate).
 *  - (absent from the catalog — the tool does not exist: a development build.)
 *
 * The live assembly here is the SAME code path `tools/list` uses (the
 * controller consumes {@see liveGeneralToolDefinitions()} /
 * {@see liveClientScopedToolDefinitions()}), so the classification cannot
 * drift from what the server actually publishes.
 *
 * Sibling note (psa-aob9): once per-tool mode grants exist, `granted` splits
 * into granted-immediate / granted-staged — states stay plain strings so that
 * extension is additive.
 */
class McpToolSurface
{
    public const STATE_GRANTED = 'granted';

    public const STATE_AVAILABLE_UNGRANTED = 'available_ungranted';

    public const STATE_UNAVAILABLE_CONFIG = 'unavailable_config';

    private const DESCRIPTION_MAX_LENGTH = 200;

    /**
     * State legend, keyed by state, phrased as fact + remedy (never an
     * imperative — same wake-spec posture as the tool-surface drift hint).
     *
     * @return array<string, string>
     */
    public static function states(): array
    {
        return [
            self::STATE_GRANTED => 'In this token\'s allowlist and live on this instance — callable now.',
            self::STATE_AVAILABLE_UNGRANTED => 'Built and configured on this instance but not in this token\'s allowlist — an operator token grant enables it.',
            self::STATE_UNAVAILABLE_CONFIG => 'Built but its integration is switched off or not configured on this instance — the remedy is re-enabling it in Settings > Integrations or adding its credentials, not a token grant.',
        ];
    }

    /**
     * The general (no client context required) live tool definitions, exactly
     * as `tools/list` publishes them (before the per-token grant filter).
     * Transport built-ins (whoami, list_tool_surface) are prepended by the
     * controller, not here.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function liveGeneralToolDefinitions(): array
    {
        // Read once: the Tactical admin tools and the asset watch tools (card
        // K3VEcxtw) gate on the same predicate, and tools/list assembles this twice.
        $tacticalLive = \App\Services\Triage\TriageToolDefinitions::isTacticalAvailable();
        $carbonLive = CarbonMcpConfig::isLive();

        return array_merge(
            AssistantToolDefinitions::getTools(hasClient: false),
            [
                McpToolRegistry::proposeCloseTool(),
                McpToolRegistry::sendReplyTool(),
                McpToolRegistry::requestToolTool(),
                McpToolRegistry::wikiAddFactTool(),
                McpToolRegistry::wikiCreatePageTool(),
                McpToolRegistry::wikiUpdatePageTool(),
            ],
            McpToolRegistry::psaActionTools(),
            McpToolRegistry::psaRecordsTools(),
            McpToolRegistry::psaReadTools(),
            McpToolRegistry::intakeManageTools(),
            // PSA-native like its psa_* neighbours: no integration config to gate
            // on, so publication is unconditional and the executor's only refusal
            // (the kill switch, writes only) is runtime state, not liveness.
            McpToolRegistry::taxonomyTools(),
            // PSA-native, with no integration to gate on.
            McpToolRegistry::vendorTools(),
            // Recurring line pricing write (card peem3qD2 PR2): PSA-native, no integration
            // to gate on. It declares its own required client_id, as get_contract does.
            McpToolRegistry::billingWriteTools(),
            // Calendar/scheduling (psa-abl0i) — UPN-scoped, so it lives on the general
            // (no-client) surface. OFF=OFF: gated on CalendarConfig::isAvailable() (switched
            // on AND Graph configured), the same predicate list_tool_surface classifies against.
            CalendarConfig::isAvailable() ? McpToolRegistry::calendarTools() : [],
            $tacticalLive ? McpToolRegistry::tacticalAdminTools() : [],
            ChetDataSurfaceTools::generalTools(),
            OperatorBridgeTools::definitions(),
            // HelpDesk Buttons report (card c5JaSetu). OFF=OFF: live only when an
            // API key is stored AND the Tier2Tickets /
            // HelpDesk Buttons integration is switched on. Declares client_id.
            HdbApiConfig::isConfigured() && T2TConfig::isEnabled() ? McpToolRegistry::hdbReportTools() : [],
            // Asset watch alerts (card K3VEcxtw). v1 covers Tactical assets only, so
            // OFF=OFF: live only while Tactical is enabled, the predicate the poller
            // and its schedule gate on. Declares its own client_id where it takes one.
            $tacticalLive ? McpToolRegistry::assetWatchTools() : [],
            // Carbon Connect MCP (card PEYvh4NL): the MSP's own Carbon account, so general
            // (never client-scoped). OFF=OFF: live only while carbon_mcp_enabled is on AND a
            // Carbon sign-in is stored, the predicate CarbonMcpToolExecutor refuses on.
            // Read once per assembly; the default-off switch short-circuits after one query.
            $carbonLive && CarbonHardwareConfig::isEnabled() ? \App\Services\Mcp\StaffCarbonHardwareTools::definitions() : [],
            $carbonLive ? McpToolRegistry::dynamicCarbonReadTools() : [],
            $carbonLive ? McpToolRegistry::dynamicCarbonWriteTools() : [],
        );
    }

    /**
     * The client-scoped live tool definitions, exactly as `tools/list`
     * publishes them (before the per-token grant filter).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function liveClientScopedToolDefinitions(): array
    {
        // CIPP publishes on TWO paths, and each must be gated on the SAME predicate its
        // executor uses — publish and dispatch answering one question, not two (psa-wzjzz).
        //
        //   - Static curated writes (cippWriteTools) execute against the CIPP REST API
        //     (CippClient), whose liveness is isEnabled() && isConfigured().
        //   - The DYNAMIC catalog (dynamicCippRead/WriteTools) executes through
        //     CippMcpDynamicToolExecutor, which refuses on !isMcpRelayEnabled()
        //     (= isEnabled() && cipp_mcp_enabled && isMcpConfigured()) — a DIFFERENT
        //     subsystem with its own sub-switch and credentials.
        //
        // The first cut of this fix gated the dynamic rows on isEnabled() alone. That closed
        // the cipp_enabled='0' bypass but left a new split: with the integration on and the
        // relay sub-switch off, the tool published as live and then refused at execution.
        // Gating each path on its own executor's predicate removes the divergence by
        // construction — there is no state where one says live and the other refuses.
        //
        // Gating happens at THIS publication site, not inside the dynamicCipp* helpers,
        // because those also feed McpToolRegistry::groups() — the GRANT CATALOG, deliberately
        // ungated so a tool can be pre-granted before its integration is switched on. Gating
        // the helper would conflate "grantable" with "live".
        $cippRestLive = CippConfig::isEnabled() && CippConfig::isConfigured();
        $cippMcpLive = CippConfig::isMcpRelayEnabled();

        return array_merge(
            AssistantToolDefinitions::getTools(hasClient: true),
            $cippRestLive ? array_values(array_filter(
                \App\Services\Triage\TriageToolDefinitions::cippTools(),
                fn (array $tool): bool => in_array($tool['name'], \App\Services\Triage\TriageToolDefinitions::MCP_ONLY_TOOLS, true),
            )) : [],
            ChetDataSurfaceTools::clientTools(),
            $cippMcpLive ? McpToolRegistry::dynamicCippReadTools() : [],
            $cippMcpLive ? McpToolRegistry::dynamicCippWriteTools() : [],
            $cippRestLive ? McpToolRegistry::cippWriteTools() : [],
            // CIPP admin/sync tools share the REST predicate because
            // StaffCippAdminToolExecutor refuses on exactly isEnabled() &&
            // isConfigured() — publish and dispatch answering one question (psa-wzjzz).
            $cippRestLive ? McpToolRegistry::cippAdminTools() : [],
            \App\Services\Triage\TriageToolDefinitions::isTacticalAvailable() ? McpToolRegistry::tacticalActionTools() : [],
            // Huntress escalation actions: gated on exactly the predicate
            // StaffHuntressActionToolExecutor refuses on — integration on and
            // the API key pair saved (psa-wzjzz: publish and dispatch answer
            // one question). Who may call them is the per-action token grant.
            HuntressConfig::isEnabled() && HuntressConfig::isConfigured()
                ? McpToolRegistry::huntressActionTools()
                : [],
            // Mesh allow-list writes: gated on exactly the predicate
            // StaffMeshAdminToolExecutor refuses on (psa-wzjzz).
            MeshConfig::isEnabled() && MeshConfig::isConfigured()
                ? McpToolRegistry::meshAdminTools()
                : [],
            // Control D client onboarding (B4): gated on exactly the predicate
            // StaffControlDOnboardingToolExecutor refuses on — integration on, key
            // present, AND the explicit default-off onboarding switch with all six
            // defaults (psa-wzjzz: publish and dispatch answer one question). The
            // default-OFF switch is read first so the common case short-circuits after
            // one settings read (McpToolsListResilienceTest's constant query budget).
            ControlDConfig::isOnboardingEnabled() && ControlDConfig::isEnabled() && ControlDConfig::isConfigured() && ControlDConfig::isOnboardingConfigured()
                ? McpToolRegistry::controldOnboardingTools()
                : [],
            // Prepaid-block invoice (staged): no integration switch of its own; who may
            // call it is the explicit per-token grant (granted to no token by default).
            McpToolRegistry::prepayInvoiceTools(),
        );
    }

    /**
     * Names of every tool live on this instance right now (config-gated,
     * grant-agnostic).
     *
     * @return array<int, string>
     */
    public static function liveToolNames(): array
    {
        $names = [];

        foreach (array_merge(self::liveGeneralToolDefinitions(), self::liveClientScopedToolDefinitions()) as $tool) {
            if (isset($tool['name']) && is_string($tool['name']) && $tool['name'] !== '') {
                $names[$tool['name']] = true;
            }
        }

        return array_keys($names);
    }

    /**
     * Classify the full grant catalog for one caller. `$granted` is the
     * caller's live grant check (the controller's toolAllowed); null means no
     * grant context (internal callers) — nothing classifies as granted.
     *
     * @param  callable(string): bool|null  $granted
     * @return array<int, array{name: string, category: string, state: string, description: string}>
     */
    public static function classify(?callable $granted): array
    {
        $live = array_flip(self::liveToolNames());
        $entries = [];

        foreach (McpToolRegistry::groups() as $categoryKey => $group) {
            foreach ($group['tools'] as $tool) {
                $name = (string) $tool['name'];
                $entries[] = [
                    'name' => $name,
                    'category' => $categoryKey,
                    'state' => self::stateFor($name, isset($live[$name]), $granted),
                    'description' => self::oneLineDescription((string) ($tool['description'] ?? '')),
                ];
            }
        }

        return $entries;
    }

    /**
     * Query-filtered projection of {@see classify()} (psa-cplo3.1): the same
     * per-caller entries, narrowed to case-insensitive substring matches on
     * tool name, category, or one-line description. An empty or whitespace
     * query matches nothing — the full listing is list_tool_surface's job.
     *
     * Matching runs over EXACTLY the fields classify() returns, never the
     * full catalog descriptions: whatever list_tool_surface reveals to this
     * caller, search may match and reveal — and nothing else, so a query
     * cannot act as an oracle over text the surface listing does not itself
     * disclose (parity posture; the security review owns tightening it).
     *
     * @param  callable(string): bool|null  $granted
     * @return array<int, array{name: string, category: string, state: string, description: string}>
     */
    public static function search(string $query, ?callable $granted): array
    {
        $needle = trim($query);
        if ($needle === '') {
            return [];
        }

        return array_values(array_filter(
            self::classify($granted),
            static fn (array $entry): bool => mb_stripos($entry['name'], $needle) !== false
                || mb_stripos($entry['category'], $needle) !== false
                || mb_stripos($entry['description'], $needle) !== false,
        ));
    }

    /**
     * Classify specific catalog tool names for one caller. Unknown names are
     * skipped. The live-surface assembly only runs when `$names` is non-empty,
     * so no-match callers (the common request_tool case) pay nothing.
     *
     * @param  array<int, string>  $names
     * @param  callable(string): bool|null  $granted
     * @return array<string, string> tool name => state
     */
    public static function classifyNames(array $names, ?callable $granted): array
    {
        $names = array_values(array_intersect($names, McpToolRegistry::allToolNames()));
        if ($names === []) {
            return [];
        }

        $live = array_flip(self::liveToolNames());
        $states = [];

        foreach ($names as $name) {
            $states[$name] = self::stateFor($name, isset($live[$name]), $granted);
        }

        return $states;
    }

    /**
     * Deterministic catalog-tool mention detection for request_tool
     * auto-classification. Matches exact snake_case tool-name tokens
     * ("huntress_list_escalations") and spaced tool names ("create ticket
     * from email") against the grant catalog. Purely lexical — no AI call.
     *
     * @return array<int, string> catalog tool names mentioned in the text
     */
    public static function matchCatalogTools(string $text): array
    {
        $normalized = ' '.trim((string) preg_replace('/[^a-z0-9_]+/', ' ', mb_strtolower($text))).' ';
        if (trim($normalized) === '') {
            return [];
        }

        $matches = [];

        foreach (McpToolRegistry::allToolNames() as $name) {
            if (str_contains($normalized, ' '.$name.' ')
                || str_contains($normalized, ' '.str_replace('_', ' ', $name).' ')) {
                $matches[] = $name;
            }
        }

        // Most specific first: "create ticket from email" mentions both
        // create_ticket and create_ticket_from_email — the longer match is
        // the real reference.
        usort($matches, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return $matches;
    }

    /** @param  callable(string): bool|null  $granted */
    private static function stateFor(string $name, bool $isLive, ?callable $granted): string
    {
        if (! $isLive) {
            return self::STATE_UNAVAILABLE_CONFIG;
        }

        return $granted !== null && $granted($name)
            ? self::STATE_GRANTED
            : self::STATE_AVAILABLE_UNGRANTED;
    }

    /**
     * Catalog descriptions run to several sentences; the surface listing wants
     * one line. First sentence, capped.
     */
    private static function oneLineDescription(string $description): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $description));

        $period = mb_strpos($text, '. ');
        if ($period !== false) {
            $text = mb_substr($text, 0, $period + 1);
        }

        if (mb_strlen($text) > self::DESCRIPTION_MAX_LENGTH) {
            $text = rtrim(mb_substr($text, 0, self::DESCRIPTION_MAX_LENGTH - 1)).'…';
        }

        return $text;
    }
}
