<?php

namespace App\Support;

use App\Services\Mcp\StaffCalendarToolExecutor;
use App\Services\Mcp\StaffCippWriteToolExecutor;
use App\Services\Mcp\StaffControlDOnboardingToolExecutor;
use App\Services\Mcp\StaffHuntressActionToolExecutor;
use App\Services\Mcp\StaffMeshAdminToolExecutor;
use App\Services\Mcp\StaffPrepayInvoiceToolExecutor;
use App\Services\Mcp\StaffTacticalActionToolExecutor;
use App\Services\Mcp\StaffTacticalAdminToolExecutor;
use App\Services\Technician\Scheduled\ExecuteAt;

/**
 * Unified staged/immediate execution modes for MCP action tools.
 *
 * Historically every stageable capability shipped as a PAIR of tools — an
 * immediate variant (send_email, tactical_run_script, …) and a staged
 * held-for-approval variant (stage_email, tactical_stage_script, …). The MCP
 * surface now exposes ONE tool per capability (the immediate name) with a
 * `staged` boolean parameter; the paired staged names survive only as thin
 * call-time aliases for older clients and stored grants. Internally the
 * executors, cockpit approval flow, cooldown keys, and audit action_type
 * values still use both names — this class owns the boundary translation.
 *
 * Token grants gain a per-tool MODE for stageable capabilities, encoded in
 * the mcp_tokens.tools entries as a `:staged` / `:immediate` suffix:
 *
 *  - `send_email:staged`    — staged-only: every call is held for cockpit
 *                             approval; staged=false is auto-downgraded.
 *  - `send_email:immediate` — immediate allowed: staged=false executes now.
 *                             Staging remains available (it is strictly the
 *                             safer path), so immediate implies staged.
 *  - `send_email`           — bare legacy entry; grants immediate, matching
 *                             what granting the immediate name meant before.
 *  - `stage_email`          — bare legacy alias entry; grants staged-only on
 *                             the send_email capability.
 */
class McpToolModes
{
    public const MODE_STAGED = 'staged';

    public const MODE_IMMEDIATE = 'immediate';

    /**
     * PSA-native staged aliases; the vendor families contribute theirs through
     * their executors' stagedToDirectMap() accessors.
     *
     * @var array<string, string>
     */
    private const PSA_STAGED_TO_DIRECT = [
        'stage_email' => 'send_email',
        'stage_public_note' => 'write_public_note',
        'stage_close_ticket' => 'close_ticket',
        'stage_resolve_email_item' => 'resolve_email_item',
        'stage_resolve_phone_call' => 'resolve_phone_call',
        'stage_set_call_billable' => 'set_call_billable',
        'stage_set_billable_time' => 'set_billable_time',
        'stage_move_time_entry_contract' => 'move_time_entry_contract',
        'stage_block_caller' => 'block_caller',
        'stage_allow_caller' => 'allow_caller',
        'propose_merge' => 'merge_ticket',
        'propose_asset_merge' => 'merge_asset',
    ];

    /**
     * Alias (staged internal name) → canonical (immediate/public name), across
     * every executor family that ships a staged twin.
     *
     * @return array<string, string>
     */
    public static function stagedToCanonical(): array
    {
        return array_merge(
            self::PSA_STAGED_TO_DIRECT,
            StaffTacticalActionToolExecutor::stagedToDirectMap(),
            StaffTacticalAdminToolExecutor::stagedToDirectMap(),
            StaffCippWriteToolExecutor::stagedToDirectMap(),
            StaffCalendarToolExecutor::stagedToDirectMap(),
            StaffHuntressActionToolExecutor::stagedToDirectMap(),
            StaffMeshAdminToolExecutor::stagedToDirectMap(),
            StaffControlDOnboardingToolExecutor::stagedToDirectMap(),
            StaffPrepayInvoiceToolExecutor::stagedToDirectMap(),
        );
    }

    /**
     * Canonical name → staged internal (dispatch) name.
     *
     * @return array<string, string>
     */
    public static function canonicalToStaged(): array
    {
        return array_flip(self::stagedToCanonical());
    }

    /** Capabilities whose bare grant holds; explicit :immediate is still supported. */
    private const BARE_GRANT_DEFAULTS_STAGED = [
        'resolve_phone_call',
        // The call-log writes whose effect is money or a real phone line
        // (card 6aac3226dfebbc36fd7ff4f9). set_call_billable re-runs the prepay
        // debit; block_caller makes the IVR hang up on a real number and
        // allow_caller rings one through. A bare grant — including the grant
        // catalog's bulk "Grant shown" click on the intake tier — holds for
        // approval; immediate execution takes the explicit `:immediate` grant.
        'set_call_billable',
        'set_billable_time',
        // Moves prepay hours between contracts (card I3EvQKUV PR 2, ruling Q9).
        'move_time_entry_contract',
        'block_caller',
        'allow_caller',
    ];

    /**
     * Capabilities whose IMMEDIATE lane did not exist before the staged/immediate
     * unification: merge_ticket / merge_asset shipped only as cockpit-approved
     * proposals (propose_merge / propose_asset_merge). A token that never opted
     * into immediate merging — including a full-surface token (allowedTools ===
     * null), which resolves every unlisted tool to immediate — must not acquire an
     * approval-free destructive merge just because this change landed, so these
     * default to STAGED. Immediate merging is reachable only through the explicit
     * `merge_ticket:immediate` / `merge_asset:immediate` grant, exactly as both
     * tool descriptions promise.
     *
     * Every other stageable capability keeps its legacy default (a bare grant, or
     * a full-surface token, meant immediate before this change and still does).
     *
     * @var array<int, string>
     */
    private const IMMEDIATE_REQUIRES_EXPLICIT_GRANT = [
        'resolve_email_item',
        'resolve_phone_call',
        // Same three call-log capabilities: a legacy full-surface token (which
        // resolves every unlisted tool to immediate) must not acquire an
        // approval-free prepay move or caller block just because this landed.
        'set_call_billable',
        'set_billable_time',
        'move_time_entry_contract',
        'block_caller',
        'allow_caller',
        'merge_ticket',
        'merge_asset',
        // tactical_remove_agent has no immediate implementation at all
        // (StaffTacticalAdminToolExecutor::immediateAgentRemovalRefused). It is a
        // sensitive tactical_admin tool, so a full-surface token cannot reach it
        // today either way; this entry keeps the default honest if that group is
        // ever widened, and is the second lock behind the refusal in the executor.
        'tactical_remove_agent',
        // mesh_add_allow_rule likewise has no immediate implementation
        // (StaffMeshAdminToolExecutor::immediateRefused). An allow rule
        // is a hole in a customer's mail filtering, so the entry keeps the
        // full-surface default honest and is the second lock behind the
        // refusal in the executor.
        'mesh_add_allow_rule',
        // mesh_remove_allow_rule (#1134), same construction and same second
        // lock. Removing an allow rule usually STRENGTHENS filtering, so the
        // reason it is here is the other case: the verb can also remove a rule
        // the PSA never created, which somebody outside this system put there
        // on purpose. That is a change to live mail delivery made on a
        // customer's tenant, and it is not something a full-surface token
        // should reach without a human releasing it.
        'mesh_remove_allow_rule',
        // mesh_edit_allow_rule (#1135), same construction. Extending or
        // clearing an expiry LENGTHENS a hole in a customer's mail filtering,
        // which is the create verb's reason for being here, reached later.
        'mesh_edit_allow_rule',
        // The block verbs have no immediate implementation either
        // (StaffMeshAdminToolExecutor::immediateRefused). A block rule deletes a
        // sender's mail for a customer; its removal lets that mail through
        // again. Neither is something a full-surface token reaches without a
        // human releasing it.
        'mesh_add_block_rule',
        'mesh_remove_block_rule',
        // Deliver changes live mail delivery; a full-surface token must not
        // inherit immediate trust. The Mesh sensitive group requires a named grant.
        'mesh_release_quarantined_email',
        // A CLIENT-scoped Tactical custom field is read by automation for every
        // agent under that client, so one write is a fleet-wide change and may be
        // a deploy trigger. Immediate execution requires an explicit grant; a
        // full-surface token must not inherit it.
        'tactical_set_client_custom_field',
        // controld_onboard_client (B4) has no immediate implementation
        // (StaffControlDOnboardingToolExecutor::execute refuses the canonical name).
        // It creates a vendor organization or a provisioning code; the second lock
        // behind the refusal in the executor, same construction as tactical_remove_agent.
        StaffControlDOnboardingToolExecutor::TOOL,
        // A prepaid-block invoice (money, client-facing) has no immediate implementation
        // (StaffPrepayInvoiceToolExecutor::execute refuses the canonical name); second lock.
        StaffPrepayInvoiceToolExecutor::TOOL,
    ];

    /** Capabilities with no immediate execution lane, regardless of grant. */
    private const HELD_ONLY = [
        'resolve_email_item',
        'mesh_add_allow_rule',
        'mesh_remove_allow_rule',
        'mesh_edit_allow_rule',
        'mesh_add_block_rule',
        'mesh_remove_block_rule',
        'tactical_remove_agent',
        StaffControlDOnboardingToolExecutor::TOOL,
        StaffPrepayInvoiceToolExecutor::TOOL,
    ];

    public static function isHeldOnly(string $name): bool
    {
        return in_array($name, self::HELD_ONLY, true);
    }

    /**
     * Mode for a capability the token holds no explicit per-tool mode entry for.
     */
    public static function defaultMode(string $name): string
    {
        return in_array($name, self::IMMEDIATE_REQUIRES_EXPLICIT_GRANT, true)
            ? self::MODE_STAGED
            : self::MODE_IMMEDIATE;
    }

    /**
     * The effective mode for one capability under one token. This is the single
     * resolution point for BOTH the advertised tools/list definition and the
     * controller's call-time mode gate — the surface a token is shown and the lane
     * it can actually reach must not be able to drift apart.
     *
     * defaultMode() is the LEGACY FULL-SURFACE trust level, so it is reachable only
     * by the full-surface token (allowedTools === null). A SCOPED token that carries
     * no per-tool mode entry for a capability is out of the grant grammar's contract
     * — parseGrantEntry() stamps a mode on every stageable grant (bare canonical =>
     * immediate, alias or `:staged` => staged) — so it resolves STAGED rather than
     * inheriting full-surface trust. A scoped grant can therefore never gain an
     * approval-free lane it was not explicitly given, and tools/list advertises the
     * staged schema for exactly the calls the gate will stage.
     */
    public static function effectiveMode(?McpStaffToken $token, string $name): string
    {
        $mode = $token?->modeFor($name);
        if ($mode !== null) {
            return $mode;
        }

        if ($token !== null && $token->allowedTools !== null) {
            return self::MODE_STAGED;
        }

        return self::defaultMode($name);
    }

    public static function isStagedAlias(string $name): bool
    {
        return array_key_exists($name, self::stagedToCanonical());
    }

    /** Whether this canonical tool supports the staged parameter. */
    public static function isStageable(string $name): bool
    {
        return array_key_exists($name, self::canonicalToStaged());
    }

    /** Canonical name for a staged alias, or null when the name is not an alias. */
    public static function canonicalForAlias(string $name): ?string
    {
        return self::stagedToCanonical()[$name] ?? null;
    }

    /** The staged internal (dispatch) name for a stageable canonical tool. */
    public static function stagedInternalFor(string $canonical): ?string
    {
        return self::canonicalToStaged()[$canonical] ?? null;
    }

    /**
     * Parse one stored grant entry into [tool name, mode]. Mode is null for
     * tools without a staged/immediate split. Order matters: an entry that IS
     * a known name (alias or canonical) is never suffix-parsed, so a real tool
     * name can never be mis-read as a mode grant.
     *
     * @return array{0: string, 1: string|null}
     */
    public static function parseGrantEntry(string $entry): array
    {
        $entry = trim($entry);

        if (($canonical = self::canonicalForAlias($entry)) !== null) {
            return [$canonical, self::MODE_STAGED];
        }

        if (in_array($entry, self::BARE_GRANT_DEFAULTS_STAGED, true)) {
            // These capabilities require an explicit :immediate grant.
            return [$entry, self::MODE_STAGED];
        }

        if (self::isStageable($entry)) {
            // Held-only capabilities cannot inherit the legacy immediate lane.
            return [$entry, self::isHeldOnly($entry) ? self::MODE_STAGED : self::MODE_IMMEDIATE];
        }

        foreach ([self::MODE_STAGED, self::MODE_IMMEDIATE] as $mode) {
            $suffix = ':'.$mode;
            if (str_ends_with($entry, $suffix)) {
                $base = substr($entry, 0, -strlen($suffix));
                $canonical = self::canonicalForAlias($base) ?? $base;
                if ($mode === self::MODE_IMMEDIATE && self::isHeldOnly($canonical)) {
                    // Reject as an unrecognized grant, including old stored values.
                    // Do not throw during authentication or silently grant staged access.
                    return [$entry, null];
                }
                if (($canonical = self::canonicalForAlias($base)) !== null) {
                    // A suffixed alias is nonsense; an alias grant is always staged.
                    return [$canonical, self::MODE_STAGED];
                }
                if (self::isStageable($base)) {
                    return [$base, $mode];
                }
            }
        }

        return [$entry, null];
    }

    /**
     * Parse a stored grant list into the plain allowed-tool list plus the
     * per-tool mode map for stageable capabilities. When the same capability
     * is granted in both modes, immediate wins (it implies staged).
     *
     * @param  array<int, string>  $entries
     * @return array{tools: array<int, string>, modes: array<string, string>}
     */
    public static function parseGrants(array $entries): array
    {
        $tools = [];
        $modes = [];

        foreach ($entries as $entry) {
            [$name, $mode] = self::parseGrantEntry((string) $entry);
            if ($name === '') {
                continue;
            }

            $tools[$name] = true;
            if ($mode !== null && ($modes[$name] ?? null) !== self::MODE_IMMEDIATE) {
                $modes[$name] = $mode;
            }
        }

        return ['tools' => array_keys($tools), 'modes' => $modes];
    }

    /**
     * Normalize submitted grant entries into canonical storage form: stageable
     * capabilities always carry an explicit `:mode` suffix, everything else is
     * a plain name. Entries whose tool is not in the grantable catalog are
     * returned under `unknown` for the caller to reject.
     *
     * @param  array<int, string>  $entries
     * @return array{entries: array<int, string>, unknown: array<int, string>}
     */
    public static function normalizeGrantEntries(array $entries): array
    {
        $known = array_flip(McpToolRegistry::allToolNames());
        $plain = [];
        $modes = [];
        $unknown = [];

        foreach ($entries as $raw) {
            $raw = trim((string) $raw);
            if ($raw === '') {
                continue;
            }

            if (str_ends_with($raw, ':immediate')) {
                $base = substr($raw, 0, -strlen(':immediate'));
                $canonical = self::canonicalForAlias($base) ?? $base;
                if (self::isHeldOnly($canonical)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'tools' => $canonical.' is held-only; use '.$canonical.':staged. Immediate execution is not supported.',
                    ]);
                }
            }

            [$name, $mode] = self::parseGrantEntry($raw);
            if (! isset($known[$name])) {
                $unknown[] = $raw;

                continue;
            }

            if ($mode === null) {
                $plain[$name] = true;
            } elseif (($modes[$name] ?? null) !== self::MODE_IMMEDIATE) {
                $modes[$name] = $mode;
            }
        }

        $normalized = [];
        foreach (array_keys($plain) as $name) {
            $normalized[] = $name;
        }
        foreach ($modes as $name => $mode) {
            $normalized[] = $name.':'.$mode;
        }

        return ['entries' => $normalized, 'unknown' => array_values(array_unique($unknown))];
    }

    /**
     * Re-cut a raw tools/list definition set for the unified surface: staged
     * alias definitions are absorbed into their canonical tool, which gains a
     * `staged` boolean parameter. The advertised schema follows the caller's
     * effective mode — a staged-only token sees the staged variant's schema
     * (its calls are always staged), an immediate-granted or legacy
     * full-surface token sees the immediate schema with the staged fields
     * folded in as conditional.
     *
     * @param  array<int, array<string, mixed>>  $tools
     * @return array<int, array<string, mixed>>
     */
    public static function unifyDefinitionsForList(array $tools, ?McpStaffToken $token): array
    {
        $aliases = self::stagedToCanonical();

        $stagedDefs = [];
        foreach ($tools as $tool) {
            $name = (string) ($tool['name'] ?? '');
            if (isset($aliases[$name])) {
                $stagedDefs[$aliases[$name]] = $tool;
            }
        }

        $unified = [];
        foreach ($tools as $tool) {
            $name = (string) ($tool['name'] ?? '');
            if (isset($aliases[$name])) {
                continue; // retired from the advertised surface
            }

            if (self::isStageable($name)) {
                $tool = self::unifyDefinition($tool, $stagedDefs[$name] ?? null, self::effectiveMode($token, $name));
            }

            $unified[] = $tool;
        }

        return $unified;
    }

    /**
     * Build the single advertised definition for one stageable capability from
     * its immediate definition and (when present) its staged twin.
     *
     * @param  array<string, mixed>  $direct
     * @param  array<string, mixed>|null  $stagedDef
     * @return array<string, mixed>
     */
    private static function unifyDefinition(array $direct, ?array $stagedDef, string $mode): array
    {
        $directSchema = is_array($direct['input_schema'] ?? null) ? $direct['input_schema'] : ['type' => 'object', 'properties' => []];
        $stagedSchema = is_array($stagedDef['input_schema'] ?? null) ? $stagedDef['input_schema'] : null;

        if ($mode === self::MODE_STAGED && $stagedSchema !== null) {
            // Staged-only grant: every call is staged, so advertise the staged
            // variant's schema (e.g. required ticket_id, no confirm_* friction).
            $schema = $stagedSchema;
            $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            $properties['staged'] = [
                'type' => 'boolean',
                'description' => 'This token holds the staged-only grant for this tool: every call is held as a staged proposal for human cockpit approval. staged=false is automatically downgraded to a staged proposal.',
            ];
            $schema['properties'] = $properties;

            $description = trim((string) ($stagedDef['description'] ?? $direct['description'] ?? ''));
            $description .= ' This token grants staged mode only; immediate execution (staged=false) is downgraded to a staged proposal.';
        } else {
            $schema = $directSchema;
            $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            $directRequired = array_map(strval(...), (array) ($schema['required'] ?? []));
            $stagedRequired = $stagedSchema !== null ? array_map(strval(...), (array) ($stagedSchema['required'] ?? [])) : [];
            $stagedProperties = $stagedSchema !== null && is_array($stagedSchema['properties'] ?? null) ? $stagedSchema['properties'] : [];

            // Fold in fields the staged variant carries that the immediate one
            // does not, and mark fields whose requiredness depends on the mode.
            foreach ($stagedProperties as $key => $property) {
                if (! array_key_exists($key, $properties)) {
                    if (is_array($property)) {
                        $property['description'] = rtrim((string) ($property['description'] ?? '')).' Only used when staged=true.';
                    }
                    $properties[$key] = $property;

                    continue;
                }

                // Some pairs deliberately allow more values in staged mode
                // (e.g. external mailbox forwarding is held-only). Advertise
                // the union so a staged call is not blocked by client-side
                // schema validation; the server still enforces the immediate
                // restriction on staged=false.
                if (is_array($properties[$key]) && is_array($property)
                    && is_array($properties[$key]['enum'] ?? null) && is_array($property['enum'] ?? null)) {
                    $stagedOnlyValues = array_values(array_diff($property['enum'], $properties[$key]['enum']));
                    if ($stagedOnlyValues !== []) {
                        $properties[$key]['enum'] = array_values(array_unique(array_merge($properties[$key]['enum'], $property['enum'])));
                        $properties[$key]['description'] = rtrim((string) ($properties[$key]['description'] ?? ''))
                            .' Values ['.implode(', ', array_map(strval(...), $stagedOnlyValues)).'] are only accepted when staged=true.';
                    }
                }
            }
            foreach ($stagedRequired as $key) {
                if (! in_array($key, $directRequired, true) && isset($properties[$key]) && is_array($properties[$key])) {
                    $properties[$key]['description'] = rtrim((string) ($properties[$key]['description'] ?? '')).' Required when staged=true.';
                }
            }

            $properties['staged'] = [
                'type' => 'boolean',
                'description' => 'Set true to hold this action as a staged proposal for human cockpit approval instead of executing it now (requires ticket_id). Defaults to false (immediate execution). Immediate execution requires this token to hold the immediate mode grant for this tool; otherwise the call is automatically downgraded to a staged proposal.',
            ];
            $schema['properties'] = $properties;
            $schema['required'] = $directRequired;

            $description = trim((string) ($direct['description'] ?? ''));
            $description .= ' Supports staged=true to hold the action for cockpit approval instead of executing immediately.';
        }

        if (($direct['name'] ?? null) === 'resolve_email_item') {
            $schema['properties']['staged'] = ['type' => 'boolean', 'enum' => [true], 'description' => 'Required true. No immediate execution or automatic downgrade.'];
            $schema['required'] = array_values(array_unique([...($schema['required'] ?? []), 'staged']));
            $description = (string) $direct['description'];
        }

        // Scheduled execution (ruled design point 1): `execute_at` is advertised ONLY on
        // the capabilities with a scheduled adapter, in every grant mode. Any other tool
        // refuses the key by name at call time; it is never a silent run-now.
        if (ExecuteAt::supportsCanonical((string) ($direct['name'] ?? ''))) {
            $schema['properties']['execute_at'] = [
                'type' => 'string',
                'description' => 'Optional. ISO-8601 instant WITH an explicit offset (e.g. 2026-09-18T17:00:00-07:00) at which to run this action: strictly in the future, at most 7 days ahead. The call is staged for cockpit approval and, once approved, runs in the window [execute_at, execute_at + 60 min] after fire-time rechecks (kill switch, clock, target identity, token grant). Omit to stage or run now as usual. Refused by name on unsupported tools or out-of-bounds values; never silently run now.',
            ];
            $description .= ' Supports execute_at to schedule the approved action for a later instant.';
        }

        if (($direct['name'] ?? null) === 'cipp_set_mailbox_delegate') {
            $schema['properties']['target_mailbox_upn'] = [
                'type' => 'string',
                'description' => 'SharedMailbox, RoomMailbox or EquipmentMailbox UPN instead of person_id; requires staged=true and forbids execute_at. Verified live at staging and approval.',
            ];
            $schema['required'] = array_values(array_diff($schema['required'] ?? [], ['person_id', 'confirm_upn']));
            $schema['properties']['person_id']['description'] .= ' Required with confirm_upn on the person shape; mutually exclusive with target_mailbox_upn.';
            $schema['properties']['confirm_upn']['description'] .= ' Required for person_id; unused for target_mailbox_upn.';
            $schema['properties']['target_mailbox_upn']['description'] .= ' Requires ticket_id; forbids person_id; confirm_upn is unused. No active PSA person mapping is allowed.';
            $schema['properties']['staged']['description'] = $mode === self::MODE_STAGED
                ? 'For person_id, every call is held for cockpit approval; staged=false is downgraded to a staged proposal. target_mailbox_upn requires true explicitly.'
                : 'For person_id, controls held versus immediate execution under the token grant. target_mailbox_upn requires true explicitly.';
            $schema['properties']['execute_at']['description'] = 'Person_id shape only. '.$schema['properties']['execute_at']['description'];
            $description .= ' Choose exactly one target shape. The person_id shape requires person_id and confirm_upn and supports execute_at scheduling. Alternatively, target_mailbox_upn reaches only SharedMailbox, RoomMailbox or EquipmentMailbox with no active PSA person mapping; live verification runs at staging and approval. This shape requires staged=true and ticket_id, forbids person_id and execute_at, and does not use confirm_upn. Its verified mailbox, tenant and delegate evidence is encrypted; redacted parameters retain local ids, permission/operation and a keyed mailbox hash. The delegate must be an active PSA person on grant; remove allows an inactive delegate.';
        }

        $direct['description'] = $description;
        $direct['input_schema'] = $schema;

        return $direct;
    }
}
