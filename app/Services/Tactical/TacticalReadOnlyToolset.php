<?php

namespace App\Services\Tactical;

use App\Models\Asset;
use App\Models\Client;
use App\Models\TacticalActionLog;
use App\Models\TacticalAsset;
use App\Models\TacticalScript;
use App\Services\Chet\ChetDataSurfaceTextSanitizer;
use App\Services\Tactical\Actions\ActionRedactor;
use App\Services\Technician\PromptFence;
use App\Services\Triage\TriageToolDefinitions;
use App\Support\ErrorSummary;
use App\Support\TacticalConfig;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

class TacticalReadOnlyToolset
{
    private const LEGACY_CLIENT_TOOL_NAMES = [
        'tactical_get_device',
        'tactical_get_device_checks',
        'tactical_get_device_network',
        'tactical_get_device_software',
        'tactical_get_device_services',
        'tactical_get_device_disks',
    ];

    private const CLIENT_TOOL_NAMES = [
        ...self::LEGACY_CLIENT_TOOL_NAMES,
        'tactical_list_devices',
        'tactical_get_device_patches',
        'tactical_get_device_tasks',
        'tactical_get_endpoint_insight',
        'tactical_list_recent_actions',
        'tactical_diagnose_device',
    ];

    /** The client-scoped tools that resolve ONE device (card 6abdcac2). */
    private const DEVICE_TOOL_NAMES = [
        ...self::LEGACY_CLIENT_TOOL_NAMES,
        'tactical_get_device_patches',
        'tactical_get_device_tasks',
        'tactical_get_endpoint_insight',
        'tactical_list_recent_actions',
        'tactical_diagnose_device',
    ];

    public const DEVICE_KEY_NOTE = 'Device lookup: client_id is the primary key: it resolves through the client\'s stored Tactical site (clients.tactical_site_id), and asset_id through the asset\'s stored Tactical link. hostname is a fallback for when asset_id is not known. A client not mapped to Tactical, an ambiguous hostname, or an agent on another client\'s Tactical site is an error, never a cross-client search.';

    private const GENERAL_TOOL_NAMES = [
        'tactical_list_scripts',
        'tactical_get_script',
        'tactical_list_clients_sites',
        'tactical_list_policies',
        'tactical_list_url_actions',
        'tactical_list_alert_templates',
        'tactical_list_custom_fields',
        'tactical_list_audit_log',
        'tactical_list_debug_log',
        'tactical_get_core_settings',
        'tactical_health_check',
    ];

    /**
     * The only keys tactical_list_custom_fields returns. The producer row
     * (tacticalrmm core/serializers.py CustomFieldSerializer, fields="__all__")
     * also carries options, default_value_string, default_value_bool,
     * default_values_multiple and audit columns; none of them leave this class.
     */
    private const CUSTOM_FIELD_KEYS = ['id', 'name', 'model', 'type'];

    /**
     * Tactical's own logs (tacticalrmm@271759af, api/tacticalrmm: logs/models.py,
     * logs/views.py, logs/serializers.py, tacticalrmm/constants.py). The keys below
     * are the serializer keys these reads rely on; a row missing one is a changed
     * shape, reported as an error. Two keys are left out on purpose, because the
     * serializer omits a dotted-source field it cannot follow: ip_address when
     * debug_info has no ip, and a debug row's agent when the row has no agent.
     */
    private const AUDIT_ROW_KEYS = ['id', 'entry_time', 'username', 'agent', 'agent_id', 'action', 'object_type', 'before_value', 'after_value', 'message'];

    private const DEBUG_ROW_KEYS = ['id', 'entry_time', 'log_level', 'log_type', 'message'];

    /** AuditActionType. view, check_run and task_run exist there, but no code at that commit writes them. */
    private const AUDIT_ACTIONS = ['login', 'failed_login', 'delete', 'modify', 'add', 'view', 'check_run', 'task_run', 'agent_install', 'remote_session', 'execute_script', 'execute_command', 'file_transfer', 'bulk_action', 'url_action'];

    /**
     * What the source writes as object_type: `bulk`, and the lower-cased class name of
     * each BaseAuditModel. The key store is therefore `globalkvstore`; the `keystore`
     * in AuditObjType is never written.
     */
    private const AUDIT_OBJECT_TYPES = ['agent', 'alerttemplate', 'apikey', 'automatedtask', 'bulk', 'check', 'client', 'coresettings', 'customfield', 'globalkvstore', 'policy', 'reportdataquery', 'reporthistory', 'reporthtmltemplate', 'reportschedule', 'reporttemplate', 'role', 'schedule', 'script', 'site', 'urlaction', 'user', 'winupdatepolicy'];

    private const DEBUG_LOG_TYPES = ['agent_update', 'agent_issues', 'win_updates', 'system_issues', 'scripting'];

    private const DEBUG_LOG_LEVELS = ['info', 'warning', 'error', 'critical'];

    private const LOG_MAX_WINDOW_DAYS = 7;

    private const LOG_MAX_AGE_DAYS = 90;

    private const LOG_DEFAULT_LIMIT = 50;

    private const LOG_MAX_LIMIT = 200;

    private const AUDIT_PAGE_SIZE = 100;

    private const AUDIT_PAGE_CAP = 40;

    /**
     * Budget for paging only, under the 60s after which the web server ends the request.
     * Cleaning and redacting the rows comes after it and is not covered by it.
     */
    private const AUDIT_TIME_CAP_S = 45;

    /** cURL takes whole milliseconds: a shorter timeout reaches it as 0, which means no timeout. */
    private const AUDIT_PAGE_TIMEOUT_MIN_S = 0.001;

    private const AUDIT_PAGE_TIMEOUT_S = 15;

    /** GetDebugLog slices its queryset [0:1000]. */
    private const DEBUG_SERVER_CAP = 1000;

    private const CHANGED_FIELDS_MAX = 30;

    private const TASK_COMMAND_WITHHELD = '[task command withheld]';

    private const TASK_SCRIPT_ARGS_WITHHELD = '[task script args withheld]';

    /** @var array<int, string> */
    private const DEVICE_TASK_FIELDS = [
        'id',
        'name',
        'status',
        'agent',
        'policy',
        'custom_field',
        'assigned_check',
        'check_name',
        'enabled',
        'continue_on_error',
        'collector_all_output',
        'alert_severity',
        'email_alert',
        'text_alert',
        'dashboard_alert',
        'task_type',
        'win_task_name',
        'schedule',
        'run_time_date',
        'expire_date',
        'daily_interval',
        'run_time_bit_weekdays',
        'weekly_interval',
        'run_time_minute',
        'monthly_days_of_month',
        'monthly_months_of_year',
        'monthly_weeks_of_month',
        'task_repetition_duration',
        'task_repetition_interval',
        'stop_task_at_duration_end',
        'random_task_delay',
        'remove_if_not_scheduled',
        'run_asap_after_missed',
        'task_instance_policy',
        'created_by',
        'created_time',
        'modified_by',
        'modified_time',
    ];

    /** @var array<int, string> */
    private const DEVICE_TASK_RESULT_FIELDS = [
        'id',
        'agent',
        'task',
        'retcode',
        'execution_time',
        'last_run',
        'status',
        'sync_status',
        'run_status',
        'locked_at',
    ];

    /** A longer text is withheld whole: it is never cut before it is checked for secrets. */
    private const LOG_TEXT_MAX = 100000;

    /**
     * The one list of characters removed as invisible: every format and control character
     * (Cf, Cc) except tab, LF and CR, and these, most of them in neither class: combining
     * grapheme joiner (034F), Hangul fillers (115F, 1160, 3164, FFA0), Khmer inherent
     * vowels (17B4, 17B5), Mongolian variation selectors and vowel separator (180B-180F),
     * braille blank (2800), variation selectors (FE00-FE0F, and E0100-E01EF within
     * E0000-E0FFF), and the unassigned ignorables 2065, FFF0-FFF8 and the rest of
     * E0000-E0FFF.
     */
    private const LOG_INVISIBLE = '/(?![\t\n\r])[\p{Cf}\p{Cc}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{2065}\x{2800}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{FFF0}-\x{FFF8}\x{E0000}-\x{E0FFF}]/u';

    private const LOG_TEXT_TOO_LONG = 'Withheld: this text is over '.self::LOG_TEXT_MAX.' characters, as stored or after clean-up, and that is too long to check for secrets. Read it in Tactical.';

    /** One sentence for both cases: a redactor that failed can look like one that found something. */
    private const LOG_TEXT_UNCHECKED = 'Withheld: this text holds what looks like a secret, or it could not be checked for secrets. Read it in Tactical.';

    private const LOG_COMPLETE_NOTE = 'complete is true when the read was not cut short by a limit and returned every matching row it was given; it covers only rows that the PSA\'s Tactical API user can see and that Tactical has not yet deleted. If a row is saved while the read runs, that row or, in the audit log, an older one can be missed. When complete is false, incomplete_reasons says why, and rows may be missing.';

    private const URL_ACTION_MESSAGE = 'A URL action was run or tested. The URL is withheld because it can carry a token; read it in Tactical.';

    /**
     * AuditLog.audit_user_failed_login and audit_user_failed_twofactor, the two writers of
     * this action in logs/models.py, store the typed name as username and again at the start of message, and
     * set neither agent nor before/after values.
     */
    private const FAILED_LOGIN_ACTION = 'failed_login';

    private const FAILED_LOGIN_USERNAME = 'Withheld: on a failed login, Tactical stores whatever was typed as the user name, and that can be a password. Read it in Tactical.';

    /** How each writer ends its message => our sentence. */
    private const FAILED_LOGIN_MESSAGES = [
        ' failed to login: Credentials were rejected' => 'A login failed: the credentials were rejected. Tactical\'s own message is withheld because it repeats what was typed as the user name.',
        ' failed to login: Two Factor token rejected' => 'A login failed: the two-factor token was rejected. Tactical\'s own message is withheld because it repeats what was typed as the user name.',
    ];

    /** Also for a long typed name: Tactical cuts a message over 255 characters, and the ending goes. */
    private const FAILED_LOGIN_MESSAGE_UNKNOWN = 'A login failed. Tactical\'s own message is withheld because it can repeat what was typed as the user name. This read did not recognise the reason in it.';

    private const LOG_EMPTY_NOTE = 'An empty list means the log returned no row to the PSA\'s Tactical API user in this window. It does not mean nothing ran.';

    /**
     * Checks-coverage semantics (psa-0pb9m), the sibling of the psa-47vxh
     * freshness envelope: presence in RMM is NOT coverage, and "verified"
     * requires an EXPLICITLY passing check (never failing < total). Every
     * device payload carries checks_coverage so "is this device actually
     * monitored?" and "is it healthy?" are two separately answerable
     * questions. The note copy is shared with the triage tool loop via
     * TacticalFieldMap::COVERAGE_NOTE.
     */
    private const COVERAGE_NOTE = TacticalFieldMap::COVERAGE_NOTE;

    /**
     * Snapshot freshness threshold (psa-47vxh idiom). tactical:sync-devices is
     * a DAILY schedule (routes/console.php, 05:32), so a snapshot older than
     * 48h means at least one sync cycle was missed — mirrors the Zorus
     * daily-sync precedent. Live reads carry their own stamps.
     */
    private const SNAPSHOT_STALE_AFTER_HOURS = 48;

    private const SNAPSHOT_FRESHNESS_NOTE = 'Rows come from the PSA tactical_assets snapshot (refreshed by the daily tactical:sync-devices), NOT a live Tactical query. data_as_of is the OLDEST row sync stamp in this result — the freshest the whole reading can honestly claim; data_stale is true when ANY row is stale (older than '.self::SNAPSHOT_STALE_AFTER_HOURS.'h) or missing its stamp, so one stale device can never hide under a sibling\'s fresh stamp. Each row carries synced_at + stale, and coverage_summary tallies a stale row under \'stale\' instead of its last-known coverage — do not treat a stale row\'s status, counts, or checks_coverage as current truth; use the live per-device tools to confirm.';

    public function __construct(
        private readonly ChetDataSurfaceTextSanitizer $textSanitizer,
        private readonly ActionRedactor $actionRedactor,
        private readonly PromptFence $promptFence,
    ) {}

    /** @return array<int, array<string, mixed>> */
    public static function definitions(): array
    {
        return array_values(array_merge(self::clientDefinitions(), self::generalDefinitions()));
    }

    /** @return array<int, array<string, mixed>> */
    public static function clientDefinitions(): array
    {
        return array_values(array_filter(
            self::allDefinitions(),
            fn (array $tool): bool => in_array((string) ($tool['name'] ?? ''), self::CLIENT_TOOL_NAMES, true),
        ));
    }

    /** @return array<int, array<string, mixed>> */
    public static function generalDefinitions(): array
    {
        return array_values(array_filter(
            self::allDefinitions(),
            fn (array $tool): bool => in_array((string) ($tool['name'] ?? ''), self::GENERAL_TOOL_NAMES, true),
        ));
    }

    public static function handles(string $toolName): bool
    {
        return in_array($toolName, array_merge(self::CLIENT_TOOL_NAMES, self::GENERAL_TOOL_NAMES), true);
    }

    public static function requiresClient(string $toolName): bool
    {
        return in_array($toolName, self::CLIENT_TOOL_NAMES, true);
    }

    public function execute(string $toolName, array $input, ?int $clientId): array
    {
        if (! TacticalConfig::isEnabled()) {
            return ['error' => 'Tactical RMM is disabled or not configured'];
        }

        if (self::requiresClient($toolName) && $clientId === null) {
            return ['error' => 'client_id is required for '.$toolName.'.'];
        }

        return match ($toolName) {
            'tactical_list_devices' => $this->listDevices($input, (int) $clientId),
            'tactical_get_device' => $this->getDevice($input, $clientId),
            'tactical_get_device_checks' => $this->getDeviceChecks($input, $clientId),
            'tactical_get_device_network' => $this->getDeviceNetwork($input, $clientId),
            'tactical_get_device_software' => $this->getDeviceSoftware($input, $clientId),
            'tactical_get_device_services' => $this->getDeviceServices($input, $clientId),
            'tactical_get_device_disks' => $this->getDeviceDisks($input, $clientId),
            'tactical_get_device_patches' => $this->getDevicePatches($input, (int) $clientId),
            'tactical_get_device_tasks' => $this->getDeviceTasks($input, (int) $clientId),
            'tactical_get_endpoint_insight' => $this->getEndpointInsight($input, (int) $clientId),
            'tactical_list_scripts' => $this->listScripts($input),
            'tactical_get_script' => $this->getScript($input),
            'tactical_list_recent_actions' => $this->listRecentActions($input, (int) $clientId),
            'tactical_list_clients_sites' => $this->listClientsSites($input, $clientId),
            'tactical_list_policies' => $this->listPolicies($input),
            'tactical_list_url_actions' => $this->listUrlActions($input),
            'tactical_list_alert_templates' => $this->listAlertTemplates($input),
            'tactical_list_custom_fields' => $this->listCustomFields(),
            'tactical_list_audit_log' => $this->listAuditLog($input, $clientId),
            'tactical_list_debug_log' => $this->listDebugLog($input, $clientId),
            'tactical_get_core_settings' => $this->getCoreSettings(),
            'tactical_health_check' => $this->healthCheck(),
            'tactical_diagnose_device' => $this->diagnoseDevice($input, (int) $clientId),
            default => ['error' => "Unknown tool: {$toolName}"],
        };
    }

    /** @return array<int, array<string, mixed>> */
    private static function allDefinitions(): array
    {
        $legacy = array_values(array_filter(
            TriageToolDefinitions::tacticalTools(),
            fn (array $tool): bool => in_array((string) ($tool['name'] ?? ''), self::LEGACY_CLIENT_TOOL_NAMES, true),
        ));

        // The triage loop shares this definition and still returns the output.
        $legacy = array_map(function (array $tool): array {
            if ($tool['name'] === 'tactical_get_device_checks') {
                $tool['description'] = str_replace(
                    ', and output, plus',
                    ', and stdout_withheld (whether the check wrote anything to standard output; the text is withheld), plus',
                    $tool['description'],
                ).' Each check also has check_id, policy_id (the automation policy it comes from, null for a check of the device itself), run_interval in seconds (0 = the check interval of the agent), alert_severity, email_alert, text_alert and dashboard_alert. "unknown" in one of these means that Tactical\'s value was missing or unreadable, not that it is off. Tactical uses alert_severity only for ping, service and event log checks.'
                    .' Error output and other check details are neither shown nor flagged.';
            }

            return $tool;
        }, $legacy);

        return array_map(
            fn (array $tool): array => in_array((string) $tool['name'], self::DEVICE_TOOL_NAMES, true)
                ? self::withDeviceKeys($tool)
                : $tool,
            array_merge($legacy, self::phaseOneDefinitions()),
        );
    }

    /**
     * Card 6abdcac2: every device read resolves through the stored keys first. The
     * legacy six definitions are shared with the triage loop (TriageToolDefinitions),
     * whose own executor takes hostname only, so asset_id is added HERE, for this
     * surface, never there.
     *
     * @param  array<string, mixed>  $tool
     * @return array<string, mixed>
     */
    private static function withDeviceKeys(array $tool): array
    {
        $optional = $tool['name'] === 'tactical_list_recent_actions';
        $schema = $tool['input_schema'];
        $properties = (array) $schema['properties'];
        $properties = [
            'asset_id' => ['type' => 'integer', 'description' => 'PSA asset ID (preferred): the device is resolved through the asset\'s stored Tactical link (tactical_asset_id), within client_id.'],
            ...$properties,
            'hostname' => ['type' => 'string', 'description' => 'Device hostname: a FALLBACK when asset_id is not known. Matched only within client_id\'s devices, through the stored Tactical link first; an ambiguous or unlinked match is an error, never a guess.'.($optional ? ' Optional: omit both to read the whole client.' : '')],
        ];
        $schema['properties'] = $properties;
        $schema['required'] = array_values(array_diff($schema['required'] ?? [], ['hostname']));
        $tool['input_schema'] = $schema;
        $tool['description'] = rtrim((string) $tool['description']).' '.self::DEVICE_KEY_NOTE;

        return $tool;
    }

    /** @return array<int, array<string, mixed>> */
    private static function phaseOneDefinitions(): array
    {
        return [
            [
                'name' => 'tactical_list_devices',
                'description' => 'List Tactical-linked devices for a PSA client from the local snapshot. client_id is the primary key: it resolves through the client\'s stored Tactical site (clients.tactical_site_id); a client not mapped to Tactical is an error, not an empty list, and a linked device whose agent reports another site is withheld (withheld_off_site). query only narrows this client\'s devices by hostname. No live Tactical call is made; the payload carries data_as_of/data_stale/freshness_note and each row carries synced_at + stale. Each device carries platform plus checks_coverage (verified/unverified/none/unknown) and the payload carries coverage_summary + coverage_note: "none" = zero checks, the device is UNMONITORED; "unverified" = checks exist but NONE currently passes (all failing or none reporting — coverage cannot be demonstrated); only "verified" (an explicitly passing check) is coverage — never read a clean-looking count as healthy. "Is it monitored?" (checks_coverage) and "is it healthy?" (checks_failing) are separate questions.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Optional hostname substring, applied within client_id\'s devices only (never a cross-client search).'],
                        'status' => ['type' => 'string', 'description' => 'Optional Tactical status filter such as online, offline, or overdue.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max devices to return (default 25, max 100).'],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'tactical_get_device_patches',
                'description' => 'Read Windows update/patch status for one Tactical-linked device of the PSA client.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'hostname' => ['type' => 'string', 'description' => 'Device hostname.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max patch rows to return (default 50, max 100).'],
                    ],
                    'required' => ['hostname'],
                ],
            ],
            [
                'name' => 'tactical_get_device_tasks',
                'description' => 'Read the tasks of one Tactical-linked device of the PSA client: name, schedule, state and last result. Commands, script arguments, environment values and task output are withheld.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'hostname' => ['type' => 'string', 'description' => 'Device hostname.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max task rows to return (default 25, max 50).'],
                    ],
                    'required' => ['hostname'],
                ],
            ],
            [
                'name' => 'tactical_get_endpoint_insight',
                'description' => 'Read endpoint insight for a Tactical-linked device: snapshot health, bounded live status/checks, alerts, patches, and recent actions. insight.failing_checks shows name, status and retcode of each failing check, but only when the live checks read succeeded (insight.checks_state "live"). When it failed, that list is empty, and insight.checks_failing is the count from the last sync ("snapshot"), or null when none is stored ("unavailable"): an empty list then does not mean that no check is failing. The text of a failing check is withheld: stdout_withheld says whether it wrote anything to standard output, and its error output and other details are neither shown nor flagged. insight.checks_coverage distinguishes explicitly-passing coverage ("verified") from nothing-currently-passing ("unverified" — all failing or none reporting), zero-checks/UNMONITORED ("none"), and no-passing-evidence ("unknown") — a clean-looking device with no passing check is unverified or unknown, not healthy. checks_as_of/checks_stale stamp the checks signal itself (fresh_as_of alone can read newer than the checks actually are).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'hostname' => ['type' => 'string', 'description' => 'Device hostname.'],
                    ],
                    'required' => ['hostname'],
                ],
            ],
            [
                'name' => 'tactical_list_scripts',
                'description' => 'List visible Tactical script metadata from the local script catalog. Script bodies are not returned.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Optional name/category search term.'],
                        'category' => ['type' => 'string', 'description' => 'Optional script category filter.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max scripts to return (default 25, max 100).'],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'tactical_get_script',
                'description' => 'Get visible Tactical script metadata by PSA catalog row ID or Tactical script ID. Script bodies are not returned.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'script_id' => ['type' => 'integer', 'description' => 'PSA tactical_scripts.id or Tactical script ID.'],
                    ],
                    'required' => ['script_id'],
                ],
            ],
            [
                'name' => 'tactical_list_recent_actions',
                'description' => 'List recent local Tactical action audit rows for a PSA client or one resolved device. Read-only audit history. The text of a row\'s message and output is withheld: message_withheld and output_withheld say whether there was any.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'hostname' => ['type' => 'string', 'description' => 'Optional device hostname to narrow the action history.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max audit rows to return (default 10, max 50).'],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'tactical_list_clients_sites',
                'description' => 'List local PSA client to Tactical site mappings. Pass client_id to get that client\'s mapping (a client not mapped to Tactical, or a site shared with another client, is an error, not an empty list); omit it to list every mapping. Does not create or modify Tactical clients.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'client_id' => ['type' => 'integer', 'description' => 'PSA client ID: returns only that client\'s Tactical site mapping. Omit to list all mappings.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max mappings to return (default 50, max 100).'],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'tactical_list_policies',
                'description' => 'Read Tactical automation policy names and IDs for operator selection. No policy changes are made.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'limit' => ['type' => 'integer', 'description' => 'Max policies to return (default 50, max 100).'],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'tactical_list_url_actions',
                'description' => 'Read Tactical URL action metadata. Headers and bodies are redacted from the response.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'limit' => ['type' => 'integer', 'description' => 'Max URL actions to return (default 50, max 100).'],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'tactical_list_alert_templates',
                'description' => 'Read Tactical alert template metadata. No alert settings are changed.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'limit' => ['type' => 'integer', 'description' => 'Max alert templates to return (default 50, max 100).'],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'tactical_list_custom_fields',
                'description' => 'Read Tactical custom field definitions (id, name, model, type). No field values are returned and nothing is changed.',
                'input_schema' => ['type' => 'object', 'properties' => (object) [], 'required' => []],
            ],
            [
                'name' => 'tactical_list_audit_log',
                'description' => 'Read Tactical\'s OWN audit log: who did what in Tactical, when, and to which device. This is not the PSA\'s log (tactical_list_recent_actions is the PSA\'s). Newest first. '.self::LOG_EMPTY_NOTE.' Tactical\'s source has no code that writes an audit entry for a scheduled task run, so a missing task run here says nothing about whether the task ran. Values are withheld: command text, script contents, request details, the IP address field and URL action URLs are never returned. From a row\'s before/after values only three things are returned: object_id, which is the id held in them and is Tactical\'s own id, not a PSA id; changed_fields, which gives field names only (at most '.self::CHANGED_FIELDS_MAX.'); and details_withheld, which says whether the row held any before/after values. On a failed login the user name and Tactical\'s message are withheld, because Tactical stores whatever was typed as the user name and that can be a password. An IP address written inside a message or user name can still appear. '.self::LOG_COMPLETE_NOTE,
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::logWindowProperties('Rows recorded without an agent id (such as changes to tasks, scripts and policies, bulk actions and agent installs) are not in a device read.'),
                        'object_type' => ['type' => 'string', 'enum' => self::AUDIT_OBJECT_TYPES, 'description' => 'Only rows about this kind of object.'],
                        'action' => ['type' => 'string', 'enum' => self::AUDIT_ACTIONS, 'description' => 'Only rows with this action.'],
                    ],
                    'required' => ['from', 'to'],
                ],
            ],
            [
                'name' => 'tactical_list_debug_log',
                'description' => 'Read Tactical\'s OWN debug log: messages the Tactical server recorded about itself and its agents. This is not the PSA\'s log (tactical_list_recent_actions is the PSA\'s). Newest first. '.self::LOG_EMPTY_NOTE.' Tactical gives only its newest '.self::DEBUG_SERVER_CAP.' matching rows, so an older window can be out of reach; complete is then false. Secret-shaped values in messages are withheld, and so is a whole message over '.self::LOG_TEXT_MAX.' characters (as stored or after clean-up); an IP address inside a message can appear. Rows carry only the device\'s name, not its id. So a read for one device is refused when another Tactical device the PSA knows of has the same name or one that differs only in upper and lower case, and a device renamed in Tactical gives an error until the next device sync. The PSA cannot see a same-named device it has not synced. '.self::LOG_COMPLETE_NOTE,
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        ...self::logWindowProperties('Rows not tied to a device are not in a device read.'),
                        'log_type' => ['type' => 'string', 'enum' => self::DEBUG_LOG_TYPES, 'description' => 'Only rows of this type.'],
                        'log_level' => ['type' => 'string', 'enum' => self::DEBUG_LOG_LEVELS, 'description' => 'Only rows of exactly this level. Tactical\'s source stores its warnings as info, so use info to look for warnings.'],
                    ],
                    'required' => ['from', 'to'],
                ],
            ],
            [
                'name' => 'tactical_get_core_settings',
                'description' => 'Read Tactical core settings with secret-like fields removed from the response.',
                'input_schema' => ['type' => 'object', 'properties' => (object) [], 'required' => []],
            ],
            [
                'name' => 'tactical_health_check',
                'description' => 'Return whether Tactical RMM is configured and reachable. Does not include secrets or device data.',
                'input_schema' => ['type' => 'object', 'properties' => (object) [], 'required' => []],
            ],
            [
                'name' => 'tactical_diagnose_device',
                'description' => 'Compose read-only Tactical diagnostics for one client-scoped device: endpoint insight, patches, tasks, and recent local actions. Does not run scripts or commands. insight.failing_checks shows name, status and retcode of each failing check, but only when the live checks read succeeded (insight.checks_state "live"). When it failed, that list is empty, and insight.checks_failing is the count from the last sync ("snapshot"), or null when none is stored ("unavailable"): an empty list then does not mean that no check is failing. The text of a failing check is withheld: stdout_withheld says whether it wrote anything to standard output, and its error output and other details are neither shown nor flagged. In recent_actions.actions, the text of a row\'s message and output is withheld: message_withheld and output_withheld say whether there was any. insight.checks_coverage says whether anything actually monitors this device: "none" = unmonitored (zero checks); "unverified" = coverage cannot currently be demonstrated (nothing passing — inspect the checks); only "verified" means monitoring demonstrably works, regardless of how clean the device looks.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'hostname' => ['type' => 'string', 'description' => 'Device hostname.'],
                    ],
                    'required' => ['hostname'],
                ],
            ],
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private static function logWindowProperties(string $deviceNote): array
    {
        return [
            'from' => ['type' => 'string', 'description' => 'Start of the window, included. ISO 8601 with a zone, for example 2026-01-31T20:00:00Z. At most '.self::LOG_MAX_AGE_DAYS.' days back.'],
            'to' => ['type' => 'string', 'description' => 'End of the window, excluded. ISO 8601 with a zone, after from, at most '.self::LOG_MAX_WINDOW_DAYS.' days after it. A time in the future is read as now; the answer gives the window used.'],
            'client_id' => ['type' => 'integer', 'description' => 'PSA client ID that owns asset_id. Used only with asset_id; omit both to read every client\'s rows.'],
            'asset_id' => ['type' => 'integer', 'description' => 'PSA asset ID: only rows for the Tactical agent this asset links to now. Needs client_id. '.$deviceNote],
            'limit' => ['type' => 'integer', 'description' => 'Max rows to return (default '.self::LOG_DEFAULT_LIMIT.', max '.self::LOG_MAX_LIMIT.').'],
        ];
    }

    /**
     * The client's Tactical site key (clients.tactical_site_id, the "ClientName|SiteName"
     * pair the device sync maps agents by), or an error payload. Card 6abdcac2, Huntress
     * pattern (#4486): client_id resolves through the stored integration key, never a
     * cross-client search. Unmapped is an explicit refusal; a key another client also
     * carries is ambiguous and refused (the same rule TacticalEvidence applies).
     *
     * @return string|array{error: string}
     */
    private function clientSiteKey(int $clientId): string|array
    {
        $client = Client::find($clientId);
        if ($client === null) {
            return ['error' => "PSA client {$clientId} was not found."];
        }

        $site = trim((string) $client->tactical_site_id);
        if ($site === '') {
            return ['error' => "PSA client {$clientId} is not mapped to Tactical (it has no Tactical site). Map it in Settings > Tactical Sites; this read does not search other clients' devices."];
        }

        // Compared with the same PHP trim() that produced $site (SQL TRIM() strips only
        // spaces), so a copy of another client's key padded with any whitespace trim()
        // removes is that same key.
        $shared = Client::whereKeyNot($clientId)
            ->whereNotNull('tactical_site_id')
            ->pluck('tactical_site_id')
            ->contains(fn (mixed $other): bool => trim((string) $other) === $site);
        if ($shared) {
            return ['error' => "PSA client {$clientId}'s Tactical site is also mapped to another PSA client, so its devices cannot be attributed. Fix the duplicate mapping in Settings > Tactical Sites."];
        }

        return $site;
    }

    /** The snapshot row's own Tactical site, as the sync keys it, or null when not recorded. */
    private function agentSiteKey(TacticalAsset $tacticalAsset): ?string
    {
        if ($tacticalAsset->client_name === null || $tacticalAsset->site_name === null) {
            return null;
        }

        return $tacticalAsset->client_name.'|'.$tacticalAsset->site_name;
    }

    /**
     * Resolve one device for a client-scoped read. Order (card 6abdcac2):
     *   1. asset_id: the PSA asset (this client's) and its tactical_asset_id key.
     *   2. hostname: the agent a PSA asset of this client links by tactical_asset_id,
     *      matched on the agent's or the asset's hostname.
     *   3. hostname fallback, ONLY for agent rows no PSA asset links by key: the old
     *      tactical_assets.hostname match within the client's assets.
     * Every path then requires the agent's recorded site to be this client's site.
     * Not found, ambiguous, inconsistent or off-site: an error, never a guess.
     *
     * @return array{error: string}|array{agent_id: string, tactical_asset: TacticalAsset, asset: Asset, match: string}
     */
    private function resolvedFromInput(array $input, int $clientId): array
    {
        $site = $this->clientSiteKey($clientId);
        if (is_array($site)) {
            return $site;
        }

        $hostname = trim((string) ($input['hostname'] ?? ''));
        $hasAssetId = array_key_exists('asset_id', $input) && $input['asset_id'] !== null && $input['asset_id'] !== '';

        if ($hasAssetId) {
            $assetId = $this->positiveInt($input['asset_id']);
            if ($assetId === null) {
                return ['error' => 'asset_id must be a positive integer PSA asset ID.'];
            }
            $resolved = $this->resolveByAssetId($assetId, $clientId);
            if (! isset($resolved['error']) && $hostname !== '' && ! $this->hostnameMatches($resolved, $hostname)) {
                return ['error' => "hostname '{$hostname}' is not the device linked to asset {$assetId}. Pass one or the other."];
            }
        } elseif ($hostname !== '') {
            $resolved = $this->resolveByHostname($hostname, $clientId);
        } else {
            return ['error' => 'asset_id or hostname is required'];
        }

        if (isset($resolved['error'])) {
            return $resolved;
        }

        $agentSite = $this->agentSiteKey($resolved['tactical_asset']);
        if ($agentSite === null) {
            return ['error' => 'The Tactical agent linked to this device has no recorded site, so it cannot be confirmed as this client\'s. Run the Tactical device sync, then retry.'];
        }
        if ($agentSite !== $site) {
            return ['error' => 'The Tactical agent linked to this device is on a Tactical site that is not mapped to this client, so it was not read. Review the device link (list_mislinked_assets).'];
        }

        // Asset::tacticalAsset is a HasOne on the reverse pointer; pin it to the agent
        // resolved here so a downstream reader (TacticalInsightService::forAsset) cannot
        // pick a stale sibling row.
        $resolved['asset']->setRelation('tacticalAsset', $resolved['tactical_asset']);

        return $resolved;
    }

    /** @return array{error: string}|array{agent_id: string, tactical_asset: TacticalAsset, asset: Asset, match: string} */
    private function resolveByAssetId(int $assetId, int $clientId): array
    {
        $asset = Asset::whereKey($assetId)->where('client_id', $clientId)->first();
        if ($asset === null) {
            return ['error' => "Asset {$assetId} not found or belongs to a different client"];
        }
        if ($asset->tactical_asset_id === null) {
            return ['error' => "Asset {$assetId} is not linked to a Tactical agent."];
        }

        return $this->linkedAgent($asset, 'asset_id');
    }

    /** @return array{error: string}|array{agent_id: string, tactical_asset: TacticalAsset, asset: Asset, match: string} */
    private function resolveByHostname(string $hostname, int $clientId): array
    {
        $needle = mb_strtolower($hostname);

        // Keyed: this client's assets that link an agent by tactical_asset_id.
        $keyed = Asset::where('client_id', $clientId)
            ->whereNotNull('tactical_asset_id')
            ->where(function (Builder $query) use ($needle) {
                $query->whereRaw('LOWER(hostname) = ?', [$needle])
                    ->orWhereIn('tactical_asset_id', TacticalAsset::query()
                        ->whereRaw('LOWER(hostname) = ?', [$needle])
                        ->select('id'));
            })
            ->get();

        if ($keyed->count() > 1) {
            return ['error' => "Hostname '{$hostname}' matches more than one linked device for this client. Pass asset_id."];
        }
        if ($keyed->count() === 1) {
            return $this->linkedAgent($keyed->first(), 'tactical_asset_id');
        }

        // Fallback for UNMAPPED rows only: an agent row no PSA asset links by key, on
        // an asset of this client that links no agent itself.
        $unkeyed = TacticalAsset::with('asset')
            ->whereRaw('LOWER(hostname) = ?', [$needle])
            ->whereHas('asset', fn (Builder $query) => $query->where('client_id', $clientId)->whereNull('tactical_asset_id'))
            ->whereNotIn('id', Asset::withTrashed()->whereNotNull('tactical_asset_id')->select('tactical_asset_id'))
            ->get();

        if ($unkeyed->count() > 1) {
            return ['error' => "Hostname '{$hostname}' matches more than one unlinked Tactical agent for this client. Link the device, then pass asset_id."];
        }
        $tacticalAsset = $unkeyed->first();
        if ($tacticalAsset === null || $tacticalAsset->asset === null) {
            return ['error' => "Device '{$hostname}' not found or belongs to a different client"];
        }

        return [
            'agent_id' => (string) $tacticalAsset->agent_id,
            'tactical_asset' => $tacticalAsset,
            'asset' => $tacticalAsset->asset,
            'match' => 'hostname_fallback_unlinked',
        ];
    }

    /** @return array{error: string}|array{agent_id: string, tactical_asset: TacticalAsset, asset: Asset, match: string} */
    private function linkedAgent(Asset $asset, string $match): array
    {
        $tacticalAsset = TacticalAsset::find($asset->tactical_asset_id);
        if ($tacticalAsset === null || (int) $tacticalAsset->asset_id !== (int) $asset->id
            || ! is_string($tacticalAsset->agent_id) || $tacticalAsset->agent_id === '') {
            return ['error' => "Asset {$asset->id}'s Tactical link is missing or inconsistent, so it was not read. Reconcile the device link first."];
        }
        $tacticalAsset->setRelation('asset', $asset);

        return [
            'agent_id' => $tacticalAsset->agent_id,
            'tactical_asset' => $tacticalAsset,
            'asset' => $asset,
            'match' => $match,
        ];
    }

    /** @param  array{tactical_asset: TacticalAsset, asset: Asset}  $resolved */
    private function hostnameMatches(array $resolved, string $hostname): bool
    {
        $needle = mb_strtolower($hostname);

        return mb_strtolower((string) $resolved['tactical_asset']->hostname) === $needle
            || mb_strtolower((string) $resolved['asset']->hostname) === $needle;
    }

    private function listDevices(array $input, int $clientId): array
    {
        $limit = $this->limit($input, default: 25, max: 100);
        $queryText = trim((string) ($input['query'] ?? ''));
        $status = trim((string) ($input['status'] ?? ''));

        // Card 6abdcac2: the client must map to a Tactical site; unmapped is an error,
        // never an answer built from leftover rows.
        $site = $this->clientSiteKey($clientId);
        if (is_array($site)) {
            return $site;
        }

        $query = TacticalAsset::with('asset')
            ->whereHas('asset', fn (Builder $assetQuery) => $assetQuery->where('client_id', $clientId));

        if ($queryText !== '') {
            $like = '%'.strtolower($queryText).'%';
            $query->where(function (Builder $deviceQuery) use ($like) {
                $deviceQuery
                    ->whereRaw('LOWER(hostname) LIKE ?', [$like])
                    ->orWhereHas('asset', fn (Builder $assetQuery) => $assetQuery->whereRaw('LOWER(hostname) LIKE ?', [$like]));
            });
        }

        if ($status !== '') {
            $query->whereRaw('LOWER(status) = ?', [mb_strtolower($status)]);
        }

        // An agent whose recorded site is ANOTHER site is not this client's device, even
        // when a PSA asset of this client points at it (a mislink): withheld and counted,
        // never listed. Partitioned before the limit so the cut counts only listed rows.
        $withheldOffSite = 0;
        $devices = $query
            ->orderByRaw('LOWER(COALESCE(hostname, ""))')
            ->get()
            ->filter(function (TacticalAsset $asset) use ($site, &$withheldOffSite): bool {
                $agentSite = $this->agentSiteKey($asset);
                if ($agentSite !== null && $agentSite !== $site) {
                    $withheldOffSite++;

                    return false;
                }

                return true;
            })
            ->take($limit)
            ->map(fn (TacticalAsset $asset): array => $this->mapDeviceSnapshot($asset) + [
                'site_verified' => $this->agentSiteKey($asset) === $site,
            ])
            ->values()
            ->all();

        // Fleet-scan support (psa-0pb9m): per-state tallies so "how many of
        // these devices are actually monitored?" is one read, not a row walk.
        // Freshness-separated (psa-0pb9m R2): a STALE row's last-known coverage
        // is quarantined into its own 'stale' bucket instead of counting as
        // current — stale check data must not pass as a current tally entry.
        $coverageSummary = [
            TacticalFieldMap::COVERAGE_VERIFIED => 0,
            TacticalFieldMap::COVERAGE_UNVERIFIED => 0,
            TacticalFieldMap::COVERAGE_NONE => 0,
            TacticalFieldMap::COVERAGE_UNKNOWN => 0,
            'stale' => 0,
        ];
        foreach ($devices as $device) {
            if ($device['stale'] === true) {
                $coverageSummary['stale']++;

                continue;
            }
            $coverageSummary[$device['checks_coverage']]++;
        }

        // Snapshot freshness envelope (psa-47vxh idiom, R2 fail-closed):
        // data_as_of is the OLDEST known row stamp — the freshest the WHOLE
        // reading can honestly claim — and data_stale propagates any-stale/
        // any-missing, so one three-day-old row can never hide under a
        // sibling's fresh stamp.
        $oldestSync = null;
        $anyStale = $devices === [];
        foreach ($devices as $device) {
            if ($device['stale'] === true || ($device['synced_at'] ?? null) === null) {
                $anyStale = true;
            }
            $syncedAt = $device['synced_at'] ?? null;
            if ($syncedAt !== null && ($oldestSync === null || $syncedAt < $oldestSync)) {
                $oldestSync = $syncedAt;
            }
        }

        return [
            'count' => count($devices),
            'devices' => $devices,
            'coverage_summary' => $coverageSummary,
            'coverage_note' => self::COVERAGE_NOTE,
            'data_as_of' => $oldestSync,
            'data_stale' => $anyStale,
            'freshness_note' => self::SNAPSHOT_FRESHNESS_NOTE,
            'tactical_site_id' => $site,
            'withheld_off_site' => $withheldOffSite,
            'site_note' => $withheldOffSite > 0
                ? $withheldOffSite.' linked device(s) report a Tactical site that is not this client\'s and were withheld. Review them with list_mislinked_assets.'
                : null,
        ];
    }

    private function getDevicePatches(array $input, int $clientId): array
    {
        $resolved = $this->resolvedFromInput($input, $clientId);
        if (isset($resolved['error'])) {
            return $resolved;
        }

        $limit = $this->limit($input, default: 50, max: 100);

        try {
            $patches = app(TacticalClient::class)->getPatches($resolved['agent_id']);
        } catch (\Throwable $e) {
            Log::warning('[ChetDataSurface] Tactical patches query failed', [
                'hostname' => $input['hostname'] ?? null,
                'error' => $e->getMessage(),
            ]);

            return ['error' => ErrorSummary::forModel('tactical_get_device_patches', $e)];
        }

        $rows = $this->strictList($patches);
        if ($rows === null) {
            Log::warning('[ChetDataSurface] Tactical patches returned an unrecognised shape');

            return ['error' => 'Tactical returned the patch list in an unrecognised shape, so it could not be read. This is not a "no patches" answer.'];
        }

        $mapped = array_map(
            fn (array $patch): array => $this->redactSensitiveKeys($patch),
            array_slice($rows, 0, $limit),
        );

        return [
            'device' => $this->mapDeviceSnapshot($resolved['tactical_asset']),
            'count' => count($mapped),
            'patches' => $mapped,
        ];
    }

    private function getDeviceTasks(array $input, int $clientId): array
    {
        $resolved = $this->resolvedFromInput($input, $clientId);
        if (isset($resolved['error'])) {
            return $resolved;
        }

        $limit = $this->limit($input, default: 25, max: 50);

        try {
            $tasks = app(TacticalClient::class)->getAgentTasks($resolved['agent_id']);
        } catch (\Throwable $e) {
            Log::warning('[ChetDataSurface] Tactical tasks query failed', [
                'hostname' => $input['hostname'] ?? null,
                'error' => $e->getMessage(),
            ]);

            return ['error' => ErrorSummary::forModel('tactical_get_device_tasks', $e)];
        }

        $rows = $this->strictList($tasks);
        if ($rows === null) {
            Log::warning('[ChetDataSurface] Tactical tasks returned an unrecognised shape');

            return ['error' => 'Tactical returned the task list in an unrecognised shape, so it could not be read. This is not a "no tasks" answer.'];
        }

        $mapped = array_map(
            fn (array $task): array => $this->mapDeviceTask($task),
            array_slice($rows, 0, $limit),
        );

        return [
            'device' => $this->mapDeviceSnapshot($resolved['tactical_asset']),
            'count' => count($mapped),
            'tasks' => $mapped,
        ];
    }

    /**
     * Only the fields named here are passed on. A field Tactical adds later stays
     * out until it is added to a list.
     *
     * @return array<string, mixed>
     */
    private function mapDeviceTask(array $task): array
    {
        $row = $this->scalarFields($task, self::DEVICE_TASK_FIELDS);

        $actions = $task['actions'] ?? null;
        if (is_array($actions)) {
            $row['actions_count'] = count($actions);
            $row['actions'] = array_map($this->mapDeviceTaskAction(...), array_values($actions));
        }

        $result = $task['task_result'] ?? null;
        if (is_array($result)) {
            $row['task_result'] = $this->scalarFields($result, self::DEVICE_TASK_RESULT_FIELDS);
            foreach (['stdout', 'stderr'] as $stream) {
                if (array_key_exists($stream, $result)) {
                    $row['task_result'][$stream.'_withheld'] = ! in_array($result[$stream], [null, ''], true);
                }
            }
        }

        return $row;
    }

    /**
     * The command and the script arguments show the same marks tactical_get_task
     * shows for them.
     *
     * @return array<string, mixed>
     */
    private function mapDeviceTaskAction(mixed $action): array
    {
        $type = is_array($action) && is_string($action['type'] ?? null) ? mb_strtolower($action['type']) : null;

        if ($type === 'cmd') {
            return ['type' => 'cmd'] + $this->scalarFields($action, ['shell', 'timeout']) + [
                'command' => self::TASK_COMMAND_WITHHELD,
            ];
        }

        if ($type === 'script') {
            return ['type' => 'script'] + $this->scalarFields($action, ['script', 'name', 'timeout']) + [
                'script_args' => self::TASK_SCRIPT_ARGS_WITHHELD,
                'script_args_count' => is_array($action['script_args'] ?? null) ? count($action['script_args']) : null,
                'env_vars_count' => is_array($action['env_vars'] ?? null) ? count($action['env_vars']) : null,
            ];
        }

        return ['type' => 'unrecognised', 'details_withheld' => true];
    }

    /**
     * The named fields that are present and hold a single value or null.
     *
     * @param  array<int, string>  $fields
     * @return array<string, mixed>
     */
    private function scalarFields(array $row, array $fields): array
    {
        return array_filter(
            array_intersect_key($row, array_flip($fields)),
            fn (mixed $value): bool => $value === null || is_scalar($value),
        );
    }

    private function getEndpointInsight(array $input, int $clientId): array
    {
        $resolved = $this->resolvedFromInput($input, $clientId);
        if (isset($resolved['error'])) {
            return $resolved;
        }

        return [
            'device' => $this->mapDeviceSnapshot($resolved['tactical_asset']),
            'insight' => $this->mapEndpointInsight(
                app(TacticalInsightService::class)->forAsset($resolved['asset'], live: true),
            ),
        ];
    }

    private function listScripts(array $input): array
    {
        $limit = $this->limit($input, default: 25, max: 100);
        $queryText = trim((string) ($input['query'] ?? ''));
        $category = trim((string) ($input['category'] ?? ''));

        $query = TacticalScript::query()->where('hidden', false);

        if ($queryText !== '') {
            $like = '%'.mb_strtolower($queryText).'%';
            $query->where(function (Builder $scriptQuery) use ($like) {
                $scriptQuery
                    ->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(category, "")) LIKE ?', [$like]);
            });
        }

        if ($category !== '') {
            $query->whereRaw('LOWER(COALESCE(category, "")) = ?', [mb_strtolower($category)]);
        }

        $scripts = $query
            ->orderByRaw('LOWER(name)')
            ->limit($limit)
            ->get()
            ->map(fn (TacticalScript $script): array => $this->mapScript($script))
            ->values()
            ->all();

        return [
            'count' => count($scripts),
            'scripts' => $scripts,
        ];
    }

    private function getScript(array $input): array
    {
        $scriptId = $this->positiveInt($input['script_id'] ?? null);
        if ($scriptId === null) {
            return ['error' => 'script_id is required'];
        }

        $script = TacticalScript::where('hidden', false)
            ->where(function (Builder $query) use ($scriptId) {
                $query
                    ->where('id', $scriptId)
                    ->orWhere('tactical_script_id', $scriptId);
            })
            ->first();

        if (! $script) {
            return ['error' => "Tactical script {$scriptId} was not found"];
        }

        return $this->mapScript($script);
    }

    private function listRecentActions(array $input, int $clientId): array
    {
        $limit = $this->limit($input, default: 10, max: 50);
        $hostname = trim((string) ($input['hostname'] ?? ''));

        $query = TacticalActionLog::query();

        // No device named: PSA-local audit rows on this client's assets (no vendor read,
        // so no Tactical mapping is needed). A device named: the same resolver as every
        // device read, mapping and site checks included.
        if ($hostname !== '' || ($input['asset_id'] ?? null) !== null) {
            $resolved = $this->resolvedFromInput($input, $clientId);
            if (isset($resolved['error'])) {
                return $resolved;
            }

            // The device's history includes every asset merged into it (#8646); the
            // resolver above did the client and site checks on the device itself.
            $query->whereIn('asset_id', $resolved['asset']->tacticalHistoryAssetIds());
        } else {
            // The client's live assets plus every asset merged into them (#8646): a
            // merged duplicate is soft-deleted, so this query alone would miss its rows.
            $assetIds = Asset::tacticalHistoryAssetIdsFor(Asset::where('client_id', $clientId)->pluck('id')->all());
            $query->whereIn('asset_id', $assetIds);
        }

        $actions = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (TacticalActionLog $log): array => $this->mapActionLog($log))
            ->values()
            ->all();

        return [
            'count' => count($actions),
            'actions' => $actions,
        ];
    }

    private function listClientsSites(array $input, ?int $clientId = null): array
    {
        $limit = $this->limit($input, default: 50, max: 100);

        // Card 6abdcac2: a client_id is a filter, never ignored. Unmapped or ambiguous
        // is an error, not an empty list.
        if ($clientId !== null) {
            $site = $this->clientSiteKey($clientId);
            if (is_array($site)) {
                return $site;
            }

            return [
                'count' => 1,
                'mappings' => [[
                    'client_id' => $clientId,
                    'client_name' => Client::whereKey($clientId)->value('name'),
                    'tactical_site_id' => $site,
                ]],
                'match' => 'psa_client_mapping',
            ];
        }

        $mappings = Client::whereNotNull('tactical_site_id')
            ->where('tactical_site_id', '!=', '')
            ->orderByRaw('LOWER(name)')
            ->limit($limit)
            ->get(['id', 'name', 'tactical_site_id'])
            ->map(fn (Client $client): array => [
                'client_id' => $client->id,
                'client_name' => $client->name,
                'tactical_site_id' => $client->tactical_site_id,
            ])
            ->values()
            ->all();

        return [
            'count' => count($mappings),
            'mappings' => $mappings,
        ];
    }

    private function listPolicies(array $input): array
    {
        $limit = $this->limit($input, default: 50, max: 100);

        try {
            $policies = app(TacticalClient::class)->getPolicies();
        } catch (\Throwable $e) {
            Log::warning('[ChetDataSurface] Tactical policies query failed', ['error' => $e->getMessage()]);

            return ['error' => ErrorSummary::forModel('tactical_list_policies', $e)];
        }

        $mapped = array_map(
            fn (array $policy): array => $this->redactSensitiveKeys($policy),
            array_slice($this->listPayload($policies), 0, $limit),
        );

        return [
            'count' => count($mapped),
            'policies' => $mapped,
        ];
    }

    private function listUrlActions(array $input): array
    {
        $limit = $this->limit($input, default: 50, max: 100);

        try {
            $urlActions = app(TacticalClient::class)->getUrlActions();
        } catch (\Throwable $e) {
            Log::warning('[ChetDataSurface] Tactical URL actions query failed', ['error' => $e->getMessage()]);

            return ['error' => ErrorSummary::forModel('tactical_list_url_actions', $e)];
        }

        $mapped = array_map(
            fn (array $urlAction): array => $this->redactSensitiveKeys($urlAction),
            array_slice($this->listPayload($urlActions), 0, $limit),
        );

        return [
            'count' => count($mapped),
            'url_actions' => $mapped,
        ];
    }

    private function listAlertTemplates(array $input): array
    {
        $limit = $this->limit($input, default: 50, max: 100);

        try {
            $templates = app(TacticalClient::class)->getAlertTemplates();
        } catch (\Throwable $e) {
            Log::warning('[ChetDataSurface] Tactical alert templates query failed', ['error' => $e->getMessage()]);

            return ['error' => ErrorSummary::forModel('tactical_list_alert_templates', $e)];
        }

        $mapped = array_map(
            fn (array $template): array => $this->redactSensitiveKeys($template),
            array_slice($this->listPayload($templates), 0, $limit),
        );

        return [
            'count' => count($mapped),
            'alert_templates' => $mapped,
        ];
    }

    /**
     * Custom field DEFINITIONS only. Each row is projected to CUSTOM_FIELD_KEYS;
     * defaults, options and every other key are dropped. A 200 body whose
     * top-level JSON value is not a list of objects (getCustomFields() returns
     * null for anything but a JSON array whose every element is a JSON object)
     * is an error, never an empty list (C-56); a genuine [] is an empty list.
     * A failure reports the HTTP status and exception class only, never vendor
     * text.
     */
    private function listCustomFields(): array
    {
        try {
            $rows = app(TacticalClient::class)->getCustomFields();
        } catch (\Throwable $e) {
            $status = $e instanceof TacticalClientException ? $e->statusCode() : null;
            Log::warning('[ChetDataSurface] Tactical custom fields query failed', [
                'status' => $status,
                'class' => $e::class,
            ]);

            return [
                'error' => 'Tactical custom fields query failed',
                'status' => $status,
                'class' => class_basename($e),
            ];
        }

        if ($rows === null) {
            Log::warning('[ChetDataSurface] Tactical custom fields response was not a list of objects');

            return ['error' => 'Tactical custom fields response was not a list of objects'];
        }

        $fields = array_map(
            fn (array $row): array => array_combine(
                self::CUSTOM_FIELD_KEYS,
                array_map(fn (string $key): mixed => $row[$key] ?? null, self::CUSTOM_FIELD_KEYS),
            ),
            $rows,
        );

        return [
            'count' => count($fields),
            'custom_fields' => $fields,
        ];
    }

    /**
     * Tactical's own audit log for [from, to). The server only filters by whole days
     * back from its own clock, so the window is cut here. Rows are walked newest first
     * by id (unique, so a page boundary cannot split a tie) until the total is read or
     * a whole page is older than the window. A page past the end repeats the last page
     * (Django get_page), so an empty page is never the signal to stop. Pages whose ids do
     * not fall are an error: see auditIdsFall(). A row saved while the walk runs can be
     * missed. One saved between Tactical's count and its fetch of the last page can also
     * push the oldest row out of that page (Django cuts the page to the count). Neither
     * shows here, so complete can still be true.
     */
    private function listAuditLog(array $input, ?int $clientId): array
    {
        $request = $this->logRequest($input, $clientId, [
            'action' => self::AUDIT_ACTIONS,
            'object_type' => self::AUDIT_OBJECT_TYPES,
        ]);
        if (isset($request['error'])) {
            return $request;
        }
        ['from' => $from, 'to' => $to, 'now' => $startedAt, 'agent_id' => $agentId, 'filters' => $filters] = $request;

        $body = ['timeFilter' => (int) ceil($from->diffInSeconds($startedAt, true) / 86400) + 1];
        if ($agentId !== null) {
            $body['agentFilter'] = [$agentId];
            $filters['agent_id'] = $agentId;
        }
        if (isset($filters['action'])) {
            $body['actionFilter'] = [$filters['action']];
        }
        if (isset($filters['object_type'])) {
            $body['objectFilter'] = [$filters['object_type']];
        }

        $limit = $this->limit($input, default: self::LOG_DEFAULT_LIMIT, max: self::LOG_MAX_LIMIT);
        $matched = [];
        $incomplete = [];
        $previousIds = [];

        for ($page = 1; ; $page++) {
            $budget = self::AUDIT_TIME_CAP_S - $startedAt->diffInSeconds(CarbonImmutable::now(), true);
            if ($page > self::AUDIT_PAGE_CAP || $budget < self::AUDIT_PAGE_TIMEOUT_MIN_S) {
                $incomplete[] = $page > self::AUDIT_PAGE_CAP ? 'page_cap' : 'time_cap';
                break;
            }

            $body['pagination'] = ['sortBy' => 'id', 'descending' => true, 'rowsPerPage' => self::AUDIT_PAGE_SIZE, 'page' => $page];
            try {
                $answer = app(TacticalClient::class)->getAuditLogPage($body, (float) min(self::AUDIT_PAGE_TIMEOUT_S, $budget));
            } catch (\Throwable $e) {
                return $this->logQueryFailed('audit', $e);
            }
            if ($answer === null) {
                return $this->logShapeError('audit');
            }

            $expected = max(0, min(self::AUDIT_PAGE_SIZE, $answer['total'] - ($page - 1) * self::AUDIT_PAGE_SIZE));
            if ($page > 1 && $expected === 0) {
                break; // The total fell while this read was paging, and by the new total no row is left past the pages read.
            }
            $rows = $this->readableLogRows($answer['audit_logs'], self::AUDIT_ROW_KEYS, $filters);
            if ($rows === null || count($rows) !== $expected) {
                return $this->logShapeError('audit');
            }
            $ids = array_map(fn (array $entry): int => $entry[1]['id'], $rows);
            if (! $this->auditIdsFall($ids, $previousIds)) {
                Log::warning('[ChetDataSurface] Tactical audit log row ids did not fall from row to row and page to page');

                return ['error' => 'The row ids in Tactical\'s audit log answer did not fall from row to row and page to page, so rows could have been missed. No rows are returned. This also happens when '.self::AUDIT_PAGE_SIZE.' or more new rows arrive between two pages; if so, trying again can work.'];
            }
            $previousIds = $ids;

            $reachedWindowStart = $rows !== [];
            foreach ($rows as [$at, $row]) {
                $reachedWindowStart = $reachedWindowStart && $at->lessThan($from);
                if ($at->greaterThanOrEqualTo($from) && $at->lessThan($to)) {
                    // Keyed by id: a row written during the walk pushes others onto the next page.
                    $matched[$row['id']] = [$at, $row];
                }
            }

            if (count($matched) > $limit) {
                $incomplete[] = 'limit';
                break;
            }
            if ($reachedWindowStart || $page * self::AUDIT_PAGE_SIZE >= $answer['total']) {
                break;
            }
        }

        return $this->logAnswer($request, array_map(
            fn (array $entry): array => $this->mapAuditRow(...$entry),
            array_slice(array_values($matched), 0, $limit),
        ), $incomplete, $limit);
    }

    /**
     * Whether a page continues a walk by falling id:
     *  - inside a page, every id is lower than the one before it;
     *  - a page starts lower than the page before it started;
     *  - every id is one of the page before's own ids, or lower than all of them.
     *
     * The repeats are legitimate: rows written between two requests go on top and push
     * the same number of already-read rows onto the next page. They only push rows down,
     * so they do not make the next page start past an unread row. (What a row saved during
     * the walk can still do is in listAuditLog().) Anything else is a rise, or the same page served
     * again, and rows could be missed. 100 or more rows written between two requests look
     * like that too, and are an error.
     *
     * @param  list<int>  $ids
     * @param  list<int>  $previousIds
     */
    private function auditIdsFall(array $ids, array $previousIds): bool
    {
        for ($i = 1; $i < count($ids); $i++) {
            if ($ids[$i] >= $ids[$i - 1]) {
                return false;
            }
        }
        if ($ids === [] || $previousIds === []) {
            return true;
        }

        $unread = array_diff($ids, $previousIds);

        return $ids[0] < $previousIds[0] && ($unread === [] || max($unread) < min($previousIds));
    }

    /**
     * Tactical's own debug log for [from, to). The server has no time filter and no
     * paging: it answers its newest DEBUG_SERVER_CAP rows, so a full answer that does
     * not reach past `from` cannot show the whole window. It sorts by entry_time only
     * (order_by("-entry_time")), so equal times are legitimate in any id order; a row newer
     * than the row before it is an error, because what the answer reaches back to, and
     * which rows are the newest, could then not be known.
     *
     * A row names its agent only by hostname (DebugLogSerializer: source="agent.hostname"),
     * so a device read checks every row against the name the device sync copied from that
     * same Tactical field, tactical_assets.hostname. Neither side changes its case, so the
     * check is exact. Whether another agent shares the name is asked without regard to
     * case, which can only refuse more.
     */
    private function listDebugLog(array $input, ?int $clientId): array
    {
        $request = $this->logRequest($input, $clientId, [
            'log_type' => self::DEBUG_LOG_TYPES,
            'log_level' => self::DEBUG_LOG_LEVELS,
        ]);
        if (isset($request['error'])) {
            return $request;
        }
        ['from' => $from, 'to' => $to, 'agent_id' => $agentId, 'agent_name' => $agentName, 'filters' => $filters] = $request;

        if ($agentId !== null && trim((string) $agentName) === '') {
            return ['error' => 'The PSA holds no Tactical name for this device, so rows in the debug log could not be checked against it. The log was not read. Run the Tactical device sync, then retry.'];
        }
        if ($agentId !== null && $this->agentNameIsShared($agentId, $agentName)) {
            return ['error' => 'Another Tactical device the PSA knows of has the same name as this one, or a name the PSA treats as the same (for example, one that differs only in upper and lower case). Debug log rows carry only a name, so the log was not read.'];
        }

        $body = array_filter([
            'agentFilter' => $agentId,
            'logTypeFilter' => $filters['log_type'] ?? null,
            'logLevelFilter' => $filters['log_level'] ?? null,
        ], fn (?string $value): bool => $value !== null);

        try {
            $answer = app(TacticalClient::class)->getDebugLog($body);
        } catch (\Throwable $e) {
            return $this->logQueryFailed('debug', $e);
        }

        $rows = $answer === null ? null : $this->readableLogRows($answer, self::DEBUG_ROW_KEYS, $filters);
        if ($rows === null) {
            return $this->logShapeError('debug');
        }
        foreach ($agentId === null ? [] : $rows as [, $row]) {
            if (($row['agent'] ?? null) !== $agentName) {
                Log::warning('[ChetDataSurface] Tactical debug log answer held a row without the name of the device asked for');

                return ['error' => 'Tactical returned a debug log row that does not carry this device\'s name, so no rows are returned. If the device was renamed in Tactical, run the Tactical device sync, then retry.'];
            }
        }

        for ($i = 1; $i < count($rows); $i++) {
            if ($rows[$i][0]->greaterThan($rows[$i - 1][0])) {
                Log::warning('[ChetDataSurface] Tactical debug log rows were not newest first');

                return ['error' => 'Tactical\'s debug log answer was not newest first, so rows could have been missed. No rows are returned.'];
            }
        }

        $limit = $this->limit($input, default: self::LOG_DEFAULT_LIMIT, max: self::LOG_MAX_LIMIT);
        $reachesPastFrom = false;
        $matched = [];
        foreach ($rows as [$at, $row]) {
            $reachesPastFrom = $reachesPastFrom || $at->lessThan($from);
            if ($at->greaterThanOrEqualTo($from) && $at->lessThan($to)) {
                $matched[] = [$at, $row];
            }
        }

        $incomplete = [];
        if (count($rows) >= self::DEBUG_SERVER_CAP && ! $reachesPastFrom) {
            $incomplete[] = 'server_cap';
        }
        if (count($matched) > $limit) {
            $incomplete[] = 'limit';
        }

        return $this->logAnswer($request, array_map(
            fn (array $entry): array => $this->mapDebugRow(...$entry),
            array_slice($matched, 0, $limit),
        ), $incomplete, $limit);
    }

    /** Every other synced agent counts, of any client and with or without a PSA asset. */
    private function agentNameIsShared(string $agentId, string $name): bool
    {
        return TacticalAsset::query()
            ->where('agent_id', '!=', $agentId)
            ->where(fn (Builder $query) => $query
                ->where('hostname', $name)
                ->orWhereRaw('LOWER(hostname) = ?', [mb_strtolower($name)]))
            ->exists();
    }

    /**
     * The checked inputs of a log read, or an error. Everything here is decided before
     * Tactical is called.
     *
     * @param  array<string, list<string>>  $choices  Filter input name => accepted values.
     * @return array{error: string}|array{from: CarbonImmutable, to: CarbonImmutable, now: CarbonImmutable, agent_id: ?string, agent_name: ?string, filters: array<string, string>}
     */
    private function logRequest(array $input, ?int $clientId, array $choices): array
    {
        $from = $this->zonedTime($input['from'] ?? null);
        $to = $this->zonedTime($input['to'] ?? null);
        if ($from === null || $to === null) {
            return ['error' => ($from === null ? 'from' : 'to').' is required and must be an ISO 8601 date and time with a zone, for example 2026-01-31T20:00:00Z.'];
        }

        $now = CarbonImmutable::now('UTC');
        if ($to->lessThanOrEqualTo($from)) {
            return ['error' => 'to must be after from.'];
        }
        if ($to->greaterThan($from->addDays(self::LOG_MAX_WINDOW_DAYS))) {
            return ['error' => 'The window from from to to can be at most '.self::LOG_MAX_WINDOW_DAYS.' days.'];
        }
        if ($from->lessThan($now->subDays(self::LOG_MAX_AGE_DAYS))) {
            return ['error' => 'from can be at most '.self::LOG_MAX_AGE_DAYS.' days back.'];
        }
        if ($from->greaterThanOrEqualTo($now)) {
            return ['error' => 'from is in the future.'];
        }

        $filters = [];
        foreach ($choices as $name => $accepted) {
            if (! array_key_exists($name, $input)) {
                continue;
            }
            $value = $input[$name];
            if ($value === null || $value === '') {
                // Only an omitted key means no filter. Over MCP the framework turns "" into null.
                return ['error' => "{$name} was given but is empty. Pass one of: ".implode(', ', $accepted).". Or omit {$name} to read every {$name}."];
            }
            if (! in_array($value, $accepted, true)) {
                return ['error' => $name.' must be one of: '.implode(', ', $accepted).'.'];
            }
            $filters[$name] = $value;
        }

        $agentId = null;
        $agentName = null;
        if (array_key_exists('asset_id', $input)) {
            $assetId = $input['asset_id'];
            if ($assetId === null || $assetId === '') {
                // Only an omitted key means the whole log.
                return ['error' => 'asset_id was given but is empty. Pass a PSA asset ID together with client_id, or omit both to read every client\'s rows.'];
            }
            if ($clientId === null) {
                return ['error' => 'client_id is required with asset_id.'];
            }
            $resolved = $this->resolvedFromInput(['asset_id' => $assetId], $clientId);
            if (isset($resolved['error'])) {
                return $resolved;
            }
            $agentId = $resolved['agent_id'];
            $agentName = $resolved['tactical_asset']->hostname;
        } elseif ($clientId !== null) {
            return ['error' => 'client_id is used only with asset_id: this tool does not read the log for a whole client. Add asset_id, or omit client_id to read every client\'s rows.'];
        }

        // A window still open is read up to now, so complete never covers time that has not passed.
        return ['from' => $from, 'to' => $to->min($now), 'now' => $now, 'agent_id' => $agentId, 'agent_name' => $agentName, 'filters' => $filters];
    }

    /** An ISO 8601 date and time that names its zone, in UTC; anything else is null, never a guess. */
    private function zonedTime(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value)
            || preg_match('/\A(\d{4})-(\d{2})-(\d{2})T(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d(?:\.\d{1,6})?)?(?:Z|[+-](?:[01]\d|2[0-3]):?[0-5]\d)\z/', $value, $m) !== 1
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return CarbonImmutable::parse($value)->utc();
    }

    /**
     * Each row with its entry_time read, or null when any row is not what the source
     * says: a key missing, an id or time that cannot be read, or a row the filters we
     * sent should have kept out (a filter the server ignored).
     *
     * @param  list<array<array-key, mixed>>  $rows
     * @param  list<string>  $keys
     * @param  array<string, string>  $filters
     * @return list<array{0: CarbonImmutable, 1: array<array-key, mixed>}>|null
     */
    private function readableLogRows(array $rows, array $keys, array $filters): ?array
    {
        $readable = [];
        foreach ($rows as $row) {
            $at = $this->zonedTime($row['entry_time'] ?? null);
            if ($at === null || ! is_int($row['id'] ?? null) || array_diff_key(array_flip($keys), $row) !== []) {
                return null;
            }
            foreach ($filters as $key => $wanted) {
                if ($row[$key] !== $wanted) {
                    return null;
                }
            }
            $readable[] = [$at, $row];
        }

        return $readable;
    }

    /**
     * The only audit row keys that leave this class. Three things come from before_value
     * and after_value: object_id, the integer id held in them, which is Tactical's own id
     * and not a PSA id; the names of the fields that differ; and whether they held
     * anything. Nothing else in them leaves, and debug_info and ip_address are not read.
     *
     * A failed login repeats the typed name in message, so both texts are replaced there.
     *
     * @param  array<array-key, mixed>  $row
     * @return array<string, mixed>
     */
    private function mapAuditRow(CarbonImmutable $at, array $row): array
    {
        $before = $row['before_value'];
        $after = $row['after_value'];
        $failedLogin = $row['action'] === self::FAILED_LOGIN_ACTION;
        $objectId = (is_array($after) ? $after['id'] ?? null : null) ?? (is_array($before) ? $before['id'] ?? null : null);

        return [
            'id' => $row['id'],
            'entry_time' => $at->format('Y-m-d\TH:i:s.u\Z'),
            'username' => $failedLogin
                ? self::FAILED_LOGIN_USERNAME
                : $this->logText('Tactical audit username', $row['username'], 255),
            'agent' => $this->logText('Tactical agent name', $row['agent'], 255),
            'action' => $this->logCode($row['action']),
            'object_type' => $this->logCode($row['object_type']),
            'object_id' => is_int($objectId) ? $objectId : null,
            'changed_fields' => $this->changedFieldNames($before, $after),
            'message' => match (true) {
                $failedLogin => $this->failedLoginMessage($row['message']),
                $row['action'] === 'url_action' => self::URL_ACTION_MESSAGE,
                default => $this->logText('Tactical audit message', $row['message'], 500),
            },
            'details_withheld' => ! in_array($before, [null, '', []], true) || ! in_array($after, [null, '', []], true),
        ];
    }

    /** Our sentence for the known ending of a failed login's message; never any of its text. */
    private function failedLoginMessage(mixed $message): ?string
    {
        if (! is_string($message) || trim($message) === '') {
            return null;
        }
        foreach (self::FAILED_LOGIN_MESSAGES as $ending => $sentence) {
            if (str_ends_with($message, $ending)) {
                return $sentence;
            }
        }

        return self::FAILED_LOGIN_MESSAGE_UNKNOWN;
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return array<string, mixed>
     */
    private function mapDebugRow(CarbonImmutable $at, array $row): array
    {
        return [
            'id' => $row['id'],
            'entry_time' => $at->format('Y-m-d\TH:i:s.u\Z'),
            'agent' => $this->logText('Tactical agent name', $row['agent'] ?? null, 255),
            'log_level' => $this->logCode($row['log_level']),
            'log_type' => $this->logCode($row['log_type']),
            'message' => $this->logText('Tactical debug message', $row['message'], 1000),
        ];
    }

    /**
     * One text from a log row. Compatibility characters are folded and invisible ones
     * removed first, because either can hide a secret from the patterns; then the WHOLE
     * text is redacted; only then is it cut to $maxChars. A cut made before redaction
     * can leave the start of a secret too short to be recognised, so a text too long to
     * check whole is withheld instead.
     *
     * ActionRedactor does not report a failed pattern: depending on which one failed it
     * returns an empty string or throws. Either one, or a text that is not valid UTF-8,
     * gives the withheld sentence. WikiRedactor withholds the whole text by itself.
     */
    private function logText(string $label, mixed $value, int $maxChars): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        if (! mb_check_encoding($value, 'UTF-8')) {
            return self::LOG_TEXT_UNCHECKED;
        }
        if (mb_strlen($value, 'UTF-8') > self::LOG_TEXT_MAX) {
            return self::LOG_TEXT_TOO_LONG;
        }

        $visible = preg_replace(self::LOG_INVISIBLE, '', $this->promptFence->normalizeUntrusted($value));
        $pieces = preg_split(self::LOG_INVISIBLE, $value, -1, PREG_SPLIT_NO_EMPTY);
        if ($visible === null || $pieces === false) {
            return self::LOG_TEXT_UNCHECKED;
        }
        if (mb_strlen($visible, 'UTF-8') > self::LOG_TEXT_MAX) {
            return self::LOG_TEXT_TOO_LONG; // Folding can lengthen a text.
        }
        if (trim($visible) === '') {
            return null;
        }

        try {
            $redacted = $this->actionRedactor->redactCommandString($visible);
            // Removing a character that stood between two others joins them, and that can
            // hide a secret too ("x" + "password=..."). So where it joined anything, the
            // text is also checked with a space there, and withheld if that shows a secret.
            if (preg_match('/\S\x00\S/u', implode("\0", $pieces)) !== 0) {
                $spaced = $this->promptFence->normalizeUntrusted(implode(' ', $pieces));
                if ($this->actionRedactor->redactCommandString($spaced) !== $spaced) {
                    return self::LOG_TEXT_UNCHECKED;
                }
            }
        } catch (\Throwable) {
            return self::LOG_TEXT_UNCHECKED;
        }

        return trim($redacted) === ''
            ? self::LOG_TEXT_UNCHECKED
            : $this->textSanitizer->sanitizeNullable($label, $redacted, $maxChars);
    }

    /** One of the source's code words, as sent; anything that is not a code word is dropped. */
    private function logCode(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A[a-z0-9_]{1,100}\z/i', $value) === 1 ? $value : null;
    }

    /**
     * Names of the top-level fields that differ between two objects; never a value.
     *
     * @return list<string>
     */
    private function changedFieldNames(mixed $before, mixed $after): array
    {
        if (! is_array($before) || ! is_array($after)) {
            return [];
        }

        $names = [];
        foreach (array_keys($before + $after) as $name) {
            $same = array_key_exists($name, $before) && array_key_exists($name, $after) && $before[$name] === $after[$name];
            // Model field names only: a key of any other form could itself be data.
            if (! $same && is_string($name) && preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $name) === 1) {
                $names[] = $name;
            }
        }

        return array_slice($names, 0, self::CHANGED_FIELDS_MAX);
    }

    /**
     * @param  array{from: CarbonImmutable, to: CarbonImmutable}  $request
     * @param  list<array<string, mixed>>  $entries
     * @param  list<string>  $incomplete
     * @return array<string, mixed>
     */
    private function logAnswer(array $request, array $entries, array $incomplete, int $limit): array
    {
        $why = [
            'page_cap' => 'Paging stopped at its limit of '.self::AUDIT_PAGE_CAP.' pages of '.self::AUDIT_PAGE_SIZE.' rows, so older rows in the window may not have been read.',
            'time_cap' => 'Paging stopped at its limit of '.self::AUDIT_TIME_CAP_S.' seconds, so older rows in the window may not have been read.',
            'limit' => 'More rows matched than limit; only the newest are returned. '.($limit < self::LOG_MAX_LIMIT
                ? 'Narrow the window or raise limit (at most '.self::LOG_MAX_LIMIT.').'
                : 'Narrow the window; limit is already at its maximum of '.self::LOG_MAX_LIMIT.'.'),
            'server_cap' => 'Tactical only gives its newest '.self::DEBUG_SERVER_CAP.' matching rows, and they do not reach back past the start of the window.',
        ];

        return [
            'count' => count($entries),
            'from' => $request['from']->format('Y-m-d\TH:i:s.u\Z'),
            'to' => $request['to']->format('Y-m-d\TH:i:s.u\Z'),
            'complete' => $incomplete === [],
            'incomplete_reasons' => $incomplete,
            'note' => $incomplete === []
                ? self::LOG_EMPTY_NOTE
                : 'INCOMPLETE: rows in this window may be missing. '.implode(' ', array_map(fn (string $reason): string => $why[$reason], $incomplete)),
            'entries' => $entries,
        ];
    }

    /** Status and class only, as listCustomFields(): never vendor text. */
    private function logQueryFailed(string $log, \Throwable $e): array
    {
        $status = $e instanceof TacticalClientException ? $e->statusCode() : null;
        Log::warning("[ChetDataSurface] Tactical {$log} log query failed", ['status' => $status, 'class' => $e::class]);

        return ['error' => "Tactical {$log} log query failed", 'status' => $status, 'class' => class_basename($e)];
    }

    /** A wrong shape, an unreadable row, a row our filters should have kept out, or a wrong row count. */
    private function logShapeError(string $log): array
    {
        Log::warning("[ChetDataSurface] Tactical {$log} log answer was not what this read expects");

        return ['error' => "Tactical's {$log} log answer did not have the form or the rows this read expects, so it was not used. This does not mean the log is empty."
            .($log === 'audit' ? ' A row deleted while Tactical was counting can also cause this; if so, trying again can work.' : '')];
    }

    private function getCoreSettings(): array
    {
        try {
            $settings = app(TacticalClient::class)->getCoreSettings();
        } catch (\Throwable $e) {
            Log::warning('[ChetDataSurface] Tactical core settings query failed', ['error' => $e->getMessage()]);

            return ['error' => ErrorSummary::forModel('tactical_get_core_settings', $e)];
        }

        return ['settings' => $this->redactSensitiveKeys($settings)];
    }

    private function healthCheck(): array
    {
        return [
            'configured' => TacticalConfig::isConfigured(),
            'healthy' => app(TacticalClient::class)->isHealthy(),
        ];
    }

    private function diagnoseDevice(array $input, int $clientId): array
    {
        $resolved = $this->resolvedFromInput($input, $clientId);
        if (isset($resolved['error'])) {
            return $resolved;
        }

        $patches = $this->getDevicePatches($input, $clientId);
        if (isset($patches['error'])) {
            $patches = ['error' => $patches['error'], 'count' => 0, 'patches' => []];
        }

        $tasks = $this->getDeviceTasks($input, $clientId);
        if (isset($tasks['error'])) {
            $tasks = ['error' => $tasks['error'], 'count' => 0, 'tasks' => []];
        }

        $recentActions = $this->listRecentActions($input, $clientId);
        if (isset($recentActions['error'])) {
            $recentActions = ['error' => $recentActions['error'], 'count' => 0, 'actions' => []];
        }

        return [
            'device' => $this->mapDeviceSnapshot($resolved['tactical_asset']),
            'insight' => $this->mapEndpointInsight(
                app(TacticalInsightService::class)->forAsset($resolved['asset'], live: true),
            ),
            // A failed sub-read keeps its error beside the empty list, so it never
            // reads as a clean 0 rows (C-56).
            'patches' => [
                'count' => $patches['count'] ?? 0,
                'patches' => $patches['patches'] ?? [],
            ] + (isset($patches['error']) ? ['error' => $patches['error']] : []),
            'tasks' => [
                'count' => $tasks['count'] ?? 0,
                'tasks' => $tasks['tasks'] ?? [],
            ] + (isset($tasks['error']) ? ['error' => $tasks['error']] : []),
            'recent_actions' => [
                'count' => $recentActions['count'] ?? 0,
                'actions' => $recentActions['actions'] ?? [],
            ] + (isset($recentActions['error']) ? ['error' => $recentActions['error']] : []),
        ];
    }

    private function limit(array $input, int $default, int $max): int
    {
        $limit = $this->positiveInt($input['limit'] ?? null) ?? $default;

        return min(max($limit, 1), $max);
    }

    private function positiveInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_numeric($value) && (int) $value > 0) {
            return (int) $value;
        }

        return null;
    }

    /**
     * Strict read of a per-agent list endpoint (C-56). Both producers return a bare
     * serializer list (tacticalrmm@1e786d37: winupdate/views.py GetWinUpdates.get ->
     * WinUpdateSerializer(many=True).data; autotasks/views.py GetAddAutoTasks.get ->
     * TaskSerializer(many=True).data). Anything else (an object, a wrapped envelope, a
     * non-object row) is null, which the caller reports as an error, never as [].
     *
     * @param  array<mixed>  $payload
     * @return array<int, array<string, mixed>>|null
     */
    private function strictList(array $payload): ?array
    {
        if (! array_is_list($payload)) {
            return null;
        }
        foreach ($payload as $row) {
            if (! is_array($row) || ($row !== [] && array_is_list($row))) {
                return null;
            }
        }

        return $payload;
    }

    /**
     * @param  array<mixed>  $payload
     * @return array<int, array<string, mixed>>
     */
    private function listPayload(array $payload): array
    {
        if (array_is_list($payload)) {
            return array_values(array_filter($payload, 'is_array'));
        }

        foreach (['results', 'data', 'items'] as $key) {
            if (isset($payload[$key]) && is_array($payload[$key])) {
                return $this->listPayload($payload[$key]);
            }
        }

        return [];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapDeviceSnapshot(TacticalAsset $asset): array
    {
        return [
            'asset_id' => $asset->asset_id,
            'hostname' => $asset->hostname ?? $asset->asset?->hostname,
            'status' => $asset->status,
            'os' => $asset->os,
            'platform' => $asset->platform(),
            'os_version' => $asset->os_version,
            'public_ip' => $asset->public_ip,
            'local_ips' => $asset->local_ips,
            'last_user' => $this->textSanitizer->sanitizeNullable(
                'Tactical last user',
                $asset->last_user,
                200,
                ['None', '-'],
            ),
            'cpu' => $asset->cpu,
            'make_model' => $asset->make_model,
            'disk_summary' => $asset->disk_summary,
            'ram_gb' => $asset->ram_gb !== null ? (float) $asset->ram_gb : null,
            'serial_number' => $asset->serial_number,
            'agent_version' => $asset->agent_version,
            'client_name' => $asset->client_name,
            'site_name' => $asset->site_name,
            'needs_reboot' => (bool) $asset->needs_reboot,
            'has_patches_pending' => (bool) $asset->has_patches_pending,
            'checks_failing' => $asset->checks_failing,
            // Snapshot passing is ALWAYS null (psa-0pb9m R2): the column's only
            // historical producer was Tactical's summary aggregate, which counts
            // a never-reporting check as passing — never evidence. Emitting null
            // (not the stored residue) makes the snapshot structurally unable to
            // claim verified/all-passing; only the live per-check read can.
            'checks_passing' => null,
            'checks_total' => $asset->checks_total,
            // psa-0pb9m: zero checks must read UNMONITORED, all-failing must
            // read unverified, and a snapshot can never read verified —
            // never a clean-looking count.
            'checks_coverage' => TacticalFieldMap::checksCoverage($asset->checks_total, $asset->checks_failing, null),
            'checks_summary' => TacticalFieldMap::checksSummaryLine($asset->checks_total, $asset->checks_failing, null),
            'last_seen_at' => $asset->last_seen_at?->toIso8601String(),
            'synced_at' => $asset->synced_at?->toIso8601String(),
            // Per-row staleness (psa-47vxh idiom): the daily sync missed a
            // cycle (or never stamped this row) — snapshot state is last-known,
            // not current truth.
            'stale' => $asset->synced_at === null
                || $asset->synced_at->lt(now()->subHours(self::SNAPSHOT_STALE_AFTER_HOURS)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapScript(TacticalScript $script): array
    {
        return [
            'id' => $script->id,
            'tactical_script_id' => $script->tactical_script_id,
            'name' => $script->name,
            'description' => $this->textSanitizer->sanitizeNullable('Tactical script description', $script->description, 1000),
            'shell' => $script->shell,
            'category' => $script->category,
            'default_timeout' => $script->default_timeout,
            'supported_platforms' => $script->supported_platforms,
            'synced_at' => $script->synced_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapEndpointInsight(EndpointInsight $insight): array
    {
        return [
            'linked' => $insight->linked,
            'hostname' => $insight->hostname,
            'status' => $insight->status,
            'status_state' => $insight->statusState->value,
            'last_seen_at' => $insight->lastSeen?->toIso8601String(),
            'uptime' => $insight->uptime,
            // A snapshot status has no timestamp of its own on the insight
            // (freshAsOf can read now() on a mixed read), so its recency cannot be
            // bounded here. Only a live status can qualify uptime; a snapshot
            // status stays unverified but is still shown.
            ...TacticalFieldMap::uptimeProvenance(
                $insight->statusState === SignalState::Live ? $insight->status : null,
                $insight->lastSeen?->toIso8601String(),
                $insight->uptime,
            ),
            'agent_status' => $insight->status,
            'cpu' => $insight->cpu,
            'ram_gb' => $insight->ramGb,
            'disk_summary' => $insight->diskSummary,
            'disk_volumes' => $insight->diskVolumes,
            'needs_reboot' => $insight->needsReboot,
            'low_disk' => $insight->lowDisk,
            'long_offline' => $insight->longOffline,
            'stale' => $insight->stale,
            'maintenance' => $insight->maintenance,
            'user_logged_in' => $insight->userLoggedIn,
            'checks_state' => $insight->checksState->value,
            'checks_failing' => $insight->checksFailing,
            'checks_passing' => $insight->checksPassing,
            'checks_total' => $insight->checksTotal,
            // Per-signal freshness for CHECKS (psa-47vxh idiom): fresh_as_of is
            // the freshest signal overall and can read now() while the checks
            // are only a snapshot — these stamp the checks signal itself.
            'checks_as_of' => $insight->checksAsOf?->toIso8601String(),
            'checks_stale' => $insight->checksStale,
            // psa-0pb9m: coverage travels with the counts so zero-checks reads
            // UNMONITORED, all-failing reads unverified, and verified requires
            // explicit passing evidence at this boundary too.
            'checks_coverage' => $insight->checksCoverage(),
            'coverage_note' => self::COVERAGE_NOTE,
            'open_alerts' => $insight->openAlerts,
            'open_alerts_list' => array_map(fn (array $alert): array => [
                'title' => $this->textSanitizer->sanitizeNullable('Tactical alert title', $alert['title'] ?? null, 300),
                'severity' => $alert['severity'] ?? null,
                'source' => $alert['source'] ?? null,
            ], $insight->openAlertList),
            'pending_patch_count' => $insight->pendingPatchCount,
            'has_pending_patches' => $insight->hasPendingPatches,
            'recent_actions' => $insight->recentActions,
            'failing_checks' => array_map(fn (FailingCheck $check): array => [
                'name' => $check->name,
                'status' => $check->status,
                'retcode' => $check->retcode,
                'stdout_withheld' => $this->hasText($check->stdout),
            ], $insight->failingChecks),
            'fresh_as_of' => $insight->freshAsOf?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapActionLog(TacticalActionLog $log): array
    {
        return [
            'id' => $log->id,
            'action' => $log->action_key,
            'actor' => $log->actor_label,
            'result_status' => $log->result_status,
            'retcode' => $log->retcode,
            'ticket_id' => $log->ticket_id,
            'target_label' => $this->textSanitizer->sanitizeNullable('Tactical action target', $log->target_label, 300),
            'message_withheld' => $this->hasText($log->message),
            'output_withheld' => $this->hasText($log->output),
            'created_at' => $log->created_at?->toIso8601String(),
        ];
    }

    private function hasText(mixed $value): bool
    {
        return ! in_array($value, [null, ''], true);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function redactSensitiveKeys(array $row): array
    {
        $safe = [];

        foreach ($row as $key => $value) {
            if ($this->isSensitiveResponseKey((string) $key)) {
                continue;
            }

            if (is_array($value)) {
                $safe[$key] = array_is_list($value)
                    ? array_map(fn (mixed $item): mixed => is_array($item) ? $this->redactSensitiveKeys($item) : $item, $value)
                    : $this->redactSensitiveKeys($value);

                continue;
            }

            $safe[$key] = $value;
        }

        return $safe;
    }

    private function isSensitiveResponseKey(string $key): bool
    {
        $normalized = mb_strtolower(str_replace(['-', ' '], '_', $key));

        if (in_array($normalized, [
            'api_key',
            'apikey',
            'authorization',
            'auth_header',
            'headers',
            'rest_headers',
            'rest_body',
            'body',
            'password',
            'passwd',
            'secret',
            'token',
            'private_key',
            'client_secret',
            'webhook_secret',
        ], true)) {
            return true;
        }

        foreach (['secret', 'password', 'passwd', 'token', 'authorization', 'api_key', 'apikey', 'rest_header', 'rest_body'] as $needle) {
            if (str_contains($normalized, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function getDevice(array $input, int $clientId): array
    {
        $resolved = $this->resolvedFromInput($input, $clientId);
        if (isset($resolved['error'])) {
            return $resolved;
        }

        $hostname = (string) ($input['hostname'] ?? '');

        try {
            $agent = app(TacticalClient::class)->getAgent($resolved['agent_id']);
        } catch (\Throwable $e) {
            Log::warning('[ChetDataSurface] Tactical device query failed', ['hostname' => $hostname, 'error' => $e->getMessage()]);

            return ['error' => ErrorSummary::forModel('tactical_get_device', $e)];
        }

        // getAgent `checks` is a SUMMARY DICT ({total, passing, failing,
        // warning, info, …}) — TacticalFieldMap::checksFromAgentSummary owns
        // the shape (failing = failing+warning+info; vendor passing caveats
        // documented there). Absent dict stays unknown, never clean
        // (psa-0pb9m). tactical_get_device_checks is the authoritative
        // per-check read.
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
            'logged_in_user' => $this->textSanitizer->sanitizeNullable(
                'Tactical logged in user',
                $agent['logged_in_username'] ?? null,
                200,
                ['None'],
            ),
            'needs_reboot' => $agent['needs_reboot'] ?? false,
            'uptime' => TacticalFieldMap::uptimeFromBootTime($agent['boot_time'] ?? null),
            'boot_time' => $agent['boot_time'] ?? null,
            ...TacticalFieldMap::uptimeProvenance(
                $agent['status'] ?? null,
                $agent['last_seen'] ?? null,
                TacticalFieldMap::uptimeFromBootTime($agent['boot_time'] ?? null),
            ),
            'checks_total' => $checks['total'],
            'checks_failing' => $checks['failing'],
            'checks_passing' => $checks['passing'],
            'checks_coverage' => TacticalFieldMap::checksCoverage($checks['total'], $checks['failing'], $checks['passing']),
            'checks_summary' => TacticalFieldMap::checksSummaryLine($checks['total'], $checks['failing'], $checks['passing']),
        ];
    }

    private function getDeviceChecks(array $input, int $clientId): array
    {
        $resolved = $this->resolvedFromInput($input, $clientId);
        if (isset($resolved['error'])) {
            return $resolved;
        }

        $hostname = (string) ($input['hostname'] ?? '');

        try {
            $checks = app(TacticalClient::class)->getAgentChecks($resolved['agent_id']);
        } catch (\Throwable $e) {
            Log::warning('[ChetDataSurface] Tactical checks query failed', ['hostname' => $hostname, 'error' => $e->getMessage()]);

            return ['error' => ErrorSummary::forModel('tactical_get_device_checks', $e)];
        }

        // psa-0pb9m: envelope instead of a bare list — the coverage verdict and
        // per-check platform-mismatch reason travel WITH the rows, so a check
        // that can never pass on this platform is identifiable at this surface.
        // Counts and coverage are computed over the FULL check set BEFORE the
        // 50-row display slice, so the envelope always describes the whole
        // device (revise: a truncated read must not misstate coverage).
        $platform = $resolved['tactical_asset']->platform();
        $allRows = array_values(array_filter($checks, 'is_array'));
        $counts = TacticalFieldMap::checksSummary($allRows);
        $rows = array_slice($allRows, 0, 50);

        $mapped = array_map(function (array $check) use ($platform): array {
            $mismatch = TacticalPlatform::checkScriptMismatch($check, $platform);

            return [
                ...$this->checkSettings($check),
                'name' => $check['name'] ?? $check['readable_desc'] ?? 'Unknown',
                'check_type' => isset($check['check_type']) && is_scalar($check['check_type'])
                    ? (string) $check['check_type']
                    : null,
                'status' => $check['check_result']['status'] ?? $check['status'] ?? 'unknown',
                'retcode' => $check['check_result']['retcode'] ?? null,
                // When this check last actually ran (vendor CheckResult.last_run,
                // checks/models.py) — null means it has NEVER reported. The
                // per-check "checked-at" stamp for live reads (psa-47vxh idiom).
                'last_run' => isset($check['check_result']['last_run']) && is_scalar($check['check_result']['last_run'])
                    ? (string) $check['check_result']['last_run']
                    : null,
                'stdout_withheld' => $this->hasText($check['check_result']['stdout'] ?? null),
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
            'coverage_note' => self::COVERAGE_NOTE,
            'checks' => $mapped,
        ];
    }

    /**
     * How a check is set up (checks/models.py). A value that is missing or of
     * another type is 'unknown', never null, 0 or false.
     *
     * @param  array<string, mixed>  $check
     * @return array<string, mixed>
     */
    private function checkSettings(array $check): array
    {
        $id = fn (mixed $value): int|string => is_int($value) && $value > 0 ? $value : 'unknown';
        $flag = fn (string $key): bool|string => is_bool($check[$key] ?? null) ? $check[$key] : 'unknown';
        $isNull = fn (string $key): bool => array_key_exists($key, $check) && $check[$key] === null;
        $interval = $check['run_interval'] ?? null;
        $severity = $check['alert_severity'] ?? null;

        return [
            'check_id' => $id($check['id'] ?? null),
            'policy_id' => $isNull('policy') ? null : $id($check['policy'] ?? null),
            'run_interval' => is_int($interval) && $interval >= 0 ? $interval : 'unknown',
            'alert_severity' => $isNull('alert_severity') ? null : (in_array($severity, ['info', 'warning', 'error'], true) ? $severity : 'unknown'),
            'email_alert' => $flag('email_alert'),
            'text_alert' => $flag('text_alert'),
            'dashboard_alert' => $flag('dashboard_alert'),
        ];
    }

    private function getDeviceNetwork(array $input, int $clientId): array
    {
        $resolved = $this->resolvedFromInput($input, $clientId);
        if (isset($resolved['error'])) {
            return $resolved;
        }

        $hostname = (string) ($input['hostname'] ?? '');

        try {
            $agent = app(TacticalClient::class)->getAgent($resolved['agent_id']);
        } catch (\Throwable $e) {
            Log::warning('[ChetDataSurface] Tactical network query failed', ['hostname' => $hostname, 'error' => $e->getMessage()]);

            return ['error' => ErrorSummary::forModel('tactical_get_device_network', $e)];
        }

        return TacticalFieldMap::mapNetwork($agent);
    }

    private function getDeviceSoftware(array $input, int $clientId): array
    {
        $resolved = $this->resolvedFromInput($input, $clientId);
        if (isset($resolved['error'])) {
            return $resolved;
        }

        $hostname = (string) ($input['hostname'] ?? '');

        try {
            $payload = app(TacticalClient::class)->getSoftware($resolved['agent_id']);
        } catch (\Throwable $e) {
            Log::warning('[ChetDataSurface] Tactical software query failed', ['hostname' => $hostname, 'error' => $e->getMessage()]);

            return ['error' => ErrorSummary::forModel('tactical_get_device_software', $e)];
        }

        // The inventory rows arrive wrapped as {id, agent, software: [...]}.
        $software = TacticalFieldMap::softwareRows($payload);

        usort($software, fn ($a, $b) => strcasecmp($a['name'] ?? '', $b['name'] ?? ''));

        // psa-843: this list used to be a bare array cut at 50 AFTER an
        // alphabetical sort, with no marker and no total. On a machine with
        // more than 50 packages it simply stopped mid-alphabet, so a package
        // below the cut read as NOT INSTALLED — a wrong answer, not a short
        // one. Same shape as getDeviceChecks() under psa-0pb9m: total counted
        // over the FULL set BEFORE the slice, an explicit truncated flag, and
        // a caller-settable limit so the rest is actually reachable.
        $total = count($software);
        $limit = TacticalFieldMap::listLimit($input['limit'] ?? null, 50, 500);
        $rows = array_slice($software, 0, $limit);

        return TacticalFieldMap::listEnvelope('software', array_map(fn ($softwareRow) => [
            'name' => $this->textSanitizer->sanitizeNullable('Tactical software name', $softwareRow['name'] ?? null, 200) ?? 'Unknown',
            'version' => $softwareRow['version'] ?? null,
            'publisher' => $this->textSanitizer->sanitizeNullable('Tactical software publisher', $softwareRow['publisher'] ?? null, 200),
        ], $rows), $total, $limit, 'installed software');
    }

    private function getDeviceServices(array $input, int $clientId): array
    {
        $resolved = $this->resolvedFromInput($input, $clientId);
        if (isset($resolved['error'])) {
            return $resolved;
        }

        $hostname = (string) ($input['hostname'] ?? '');

        try {
            $agent = app(TacticalClient::class)->getAgent($resolved['agent_id']);
        } catch (\Throwable $e) {
            Log::warning('[ChetDataSurface] Tactical services query failed', ['hostname' => $hostname, 'error' => $e->getMessage()]);

            return ['error' => ErrorSummary::forModel('tactical_get_device_services', $e)];
        }

        $services = collect($agent['services'] ?? []);
        $filter = isset($input['filter']) ? trim((string) $input['filter']) : '';

        if ($filter !== '') {
            $filterLower = mb_strtolower($filter);
            $services = $services->filter(function ($service) use ($filterLower) {
                if ($filterLower === 'running') {
                    return mb_strtolower($service['status'] ?? '') === 'running';
                }

                if ($filterLower === 'stopped') {
                    return mb_strtolower($service['status'] ?? '') === 'stopped';
                }

                return str_contains(mb_strtolower($service['display_name'] ?? $service['name'] ?? ''), $filterLower)
                    || str_contains(mb_strtolower($service['name'] ?? ''), $filterLower);
            });
        }

        // psa-843: same unmarked hard cap as the software read. The total is
        // counted AFTER the filter (it describes the answer to the question
        // asked) but BEFORE the slice, so an absent service is never mistaken
        // for a service that is not on the box.
        $total = $services->count();
        $limit = TacticalFieldMap::listLimit($input['limit'] ?? null, 50, 500);

        return TacticalFieldMap::listEnvelope('services', $services->take($limit)->map(fn ($service) => [
            'name' => $this->textSanitizer->sanitizeNullable('Tactical service name', $service['name'] ?? null, 200),
            'display_name' => $this->textSanitizer->sanitizeNullable('Tactical service display name', $service['display_name'] ?? null, 200),
            'status' => $service['status'] ?? null,
            'start_type' => $service['start_type'] ?? null,
        ])->values()->toArray(), $total, $limit, $filter === '' ? 'services' : "services matching '{$filter}'");
    }

    private function getDeviceDisks(array $input, int $clientId): array
    {
        $resolved = $this->resolvedFromInput($input, $clientId);
        if (isset($resolved['error'])) {
            return $resolved;
        }

        $hostname = (string) ($input['hostname'] ?? '');

        try {
            $agent = app(TacticalClient::class)->getAgent($resolved['agent_id']);
        } catch (\Throwable $e) {
            Log::warning('[ChetDataSurface] Tactical disks query failed', ['hostname' => $hostname, 'error' => $e->getMessage()]);

            return ['error' => ErrorSummary::forModel('tactical_get_device_disks', $e)];
        }

        // psa-843: physical_disks and wmi_disk carried the same unmarked cap
        // (10). So does the VOLUME list, which the issue did not name — its cap
        // lives inside TacticalFieldMap::mapDiskVolumes. All three are bounded
        // by the caller's limit here and all three carry a pre-cut total, so a
        // volume below the cut is neither silently dropped nor unreachable.
        // The mapper's own default is unchanged, so the UI panels that share it
        // keep the list they have always had.
        $limit = TacticalFieldMap::listLimit($input['limit'] ?? null, 10, 100);
        $physical = collect($agent['physical_disks'] ?? []);
        $wmi = collect($agent['wmi_detail']['disk'] ?? []);
        $rawVolumes = is_array($agent['disks'] ?? null) ? $agent['disks'] : [];
        $anyTruncated = $physical->count() > $limit
            || $wmi->count() > $limit
            || count($rawVolumes) > $limit;

        return [
            'volumes' => TacticalFieldMap::mapDiskVolumes($rawVolumes, includeFilesystemType: true, limit: $limit),
            'volumes_total' => count($rawVolumes),
            'volumes_truncated' => count($rawVolumes) > $limit,
            'limit' => $limit,
            'physical_disks_total' => $physical->count(),
            'physical_disks_truncated' => $physical->count() > $limit,
            'wmi_disk_total' => $wmi->count(),
            'wmi_disk_truncated' => $wmi->count() > $limit,
            'truncation_note' => $anyTruncated ? TacticalFieldMap::disksTruncationNote() : null,
            'physical_disks' => $physical->take($limit)->map(fn ($disk) => [
                'model' => $disk['caption'] ?? $disk['model'] ?? null,
                'size_gb' => isset($disk['size']) ? round($disk['size'] / 1073741824, 1) : null,
                'interface' => $disk['interface_type'] ?? null,
                'status' => $disk['status'] ?? null,
            ])->values()->toArray(),
            'wmi_disk' => $wmi->take($limit)->map(fn ($disk) => [
                'caption' => $disk['Caption'] ?? null,
                'size_gb' => isset($disk['Size']) ? round($disk['Size'] / 1073741824, 1) : null,
                'free_gb' => isset($disk['FreeSpace']) ? round($disk['FreeSpace'] / 1073741824, 1) : null,
            ])->values()->toArray(),
        ];
    }
}
