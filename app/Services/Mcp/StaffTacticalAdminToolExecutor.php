<?php

namespace App\Services\Mcp;

use App\Enums\TechnicianRunState;
use App\Enums\TechnicianTier;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Setting;
use App\Models\TacticalScript;
use App\Models\TechnicianActionLog;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Rules\SafeTacticalWebUrl;
use App\Services\Tactical\Actions\ActionRedactor;
use App\Services\Tactical\TacticalCheckPlatformGuard;
use App\Services\Tactical\TacticalClient;
use App\Services\Tactical\TacticalClientException;
use App\Services\Tactical\TacticalDeviceSyncService;
use App\Services\Tactical\TacticalPlatform;
use App\Services\Tactical\TacticalProvisioningService;
use App\Services\Tactical\TacticalScriptSyncService;
use App\Services\Technician\TechnicianApprovalResult;
use App\Support\CometConfig;
use App\Support\ControlDConfig;
use App\Support\HuntressConfig;
use App\Support\ServosityConfig;
use App\Support\TacticalConfig;
use App\Support\TechnicianConfig;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class StaffTacticalAdminToolExecutor
{
    private const DIRECT_DEDUP_HOURS = 24;

    private const URL_ACTION_NAME = 'PSA Ticket Webhook';

    private const ALERT_TEMPLATE_NAME = 'PSA Auto-Ticket';

    /** Most characters of a Tactical response body kept in a failure message. */
    private const FAILURE_BODY_EXCERPT_MAX = 300;

    /**
     * Words that withhold a whole failure body: one of them anywhere in it,
     * in any case and also inside a longer word (hotkey, monkey, author).
     */
    private const FAILURE_BODY_WITHHOLD_WORDS = [
        'key', 'token', 'password', 'passwd', 'pwd', 'secret', 'authorization', 'credential',
        'cookie', 'bearer', 'session', 'auth', 'signature',
    ];

    /** @var array<int, string> */
    private const CLIENT_SCOPED_TOOLS = [
        'tactical_create_client_site',
        'tactical_provision_client_site',
        'tactical_set_agent_custom_field',
        'tactical_get_or_create_installer',
        'tactical_generate_installer',
        'tactical_sync_devices_now',
        'tactical_assign_automation_policy',
        'tactical_list_agent_tasks',
        'tactical_create_agent_task',
        'tactical_run_agent_task',
        'tactical_run_policy_task_on_agent',
        'tactical_stage_run_policy_task_all',
        'tactical_create_patch_policy',
        'tactical_update_patch_policy',
        'tactical_delete_patch_policy',
        'tactical_reset_patch_policies',
        'tactical_stage_reset_patch_policies',
        'tactical_remove_agent',
        'tactical_stage_remove_agent',
        'tactical_set_client_custom_field',
        'tactical_stage_set_client_custom_field',
        'tactical_get_client_custom_field',
    ];

    /** @var array<int, string> */
    private const UPSTREAM_IDENTIFIER_KEYS = [
        'agent_id',
        'upstream_agent_id',
        'tactical_agent_id',
        'tactical_client_id',
        'tactical_site_id',
        'upstream_client_id',
        'upstream_site_id',
        'client_name',
        'site_name',
        'tactical_client_name',
        'tactical_site_name',
        'field_id',
        'url_action_id',
        'alert_template_id',
        'template_id',
        'upstream_url_action_id',
        'upstream_alert_template_id',
        'policy',
        'policy_pk',
        'upstream_policy_id',
        'tactical_policy_id',
        'task',
        'task_pk',
        'upstream_task_id',
        'tactical_task_id',
        'assigned_check',
        'check',
        'check_id',
        'upstream_check_id',
        'tactical_check_id',
        'custom_field',
        'custom_field_id',
        'patch_policy_id',
        'patch_policy_pk',
        'winupdatepolicy',
        'upstream_patch_policy_id',
        'tactical_patch_policy_id',
        'script',
        'script_pk',
        'script_guid',
        'upstream_script_id',
        'tactical_script_id',
        'client',
        'site',
    ];

    /** @var array<string, int> */
    private const COOLDOWNS = [
        'tactical_create_client_site' => 0,
        'tactical_provision_client_site' => 0,
        'tactical_set_agent_custom_field' => 0,
        'tactical_upsert_url_action' => 0,
        'tactical_upsert_alert_template' => 0,
        'tactical_set_default_alert_template' => 0,
        // No installer cooldown per Jeeves's 2026-09-22 ruling (zAYpGMFJ):
        // independent token mints are additive; a timer only blocks recovery of lost delivery.
        // Keep explicit zeroes: installer lookups index these keys directly; deleting them would error.
        'tactical_get_or_create_installer' => 0,
        'tactical_generate_installer' => 0,
        'tactical_sync_devices_now' => 0,
        'tactical_sync_scripts_now' => 0,
        'tactical_provision_alert_ticketing' => 0,
        'tactical_create_patch_policy' => 0,
        'tactical_update_patch_policy' => 0,
        'tactical_delete_patch_policy' => 0,
        'tactical_reset_patch_policies' => 0,
        'tactical_stage_reset_patch_policies' => 0,
        'tactical_create_script' => 0,
        'tactical_update_script' => 0,
        'tactical_delete_script' => 0,
        'tactical_create_automation_policy' => 0,
        'tactical_update_automation_policy' => 0,
        'tactical_delete_automation_policy' => 0,
        'tactical_assign_automation_policy' => 0,
        'tactical_create_check' => 0,
        'tactical_create_agent_task' => 0,
        'tactical_create_policy_task' => 0,
        'tactical_update_task' => 0,
        'tactical_delete_task' => 0,
        'tactical_run_agent_task' => 0,
        'tactical_run_policy_task_on_agent' => 0,
        'tactical_run_policy_task_all' => 0,
        'tactical_stage_run_policy_task_all' => 0,
        'tactical_remove_agent' => 0,
        'tactical_stage_remove_agent' => 0,
        'tactical_set_client_custom_field' => 0,
        'tactical_stage_set_client_custom_field' => 0,
    ];

    /** @var array<string, int> */
    private const CUSTOM_FIELD_ALLOWLIST = [
        'comet_install_token' => CometConfig::TACTICAL_TOKEN_FIELD_ID,
        'servosity_one_url' => ServosityConfig::TACTICAL_SERVOSITY_ONE_URL_FIELD_ID,
        'servosity_screenconnect_url' => ServosityConfig::TACTICAL_SERVOSITY_SC_URL_FIELD_ID,
        'servosity_credential_user' => ServosityConfig::TACTICAL_SERVOSITY_CRED_USER_FIELD_ID,
        'servosity_credential_password' => ServosityConfig::TACTICAL_SERVOSITY_CRED_PASS_FIELD_ID,
    ];

    /**
     * CLIENT-model custom fields this executor may write, keyed by PSA-facing name.
     *
     * Separate from CUSTOM_FIELD_ALLOWLIST by construction, not by accident:
     * that constant is AGENT-model only, and Tactical's custom field id space is
     * per-model, so agent field 27 and client field 27 are different fields. A
     * shared allowlist would let an agent key resolve to a client id and write to
     * whatever happens to sit there.
     *
     * The value is the SETTING NAME holding the id, not the id: see
     * ControlDConfig::TACTICAL_CLIENT_ORG_FIELD_SETTING for why a client field id
     * is instance state rather than a constant. An unset setting is a refusal.
     *
     * @var array<string, string>
     */
    private const CLIENT_CUSTOM_FIELD_ALLOWLIST = [
        'controld_org_id' => ControlDConfig::TACTICAL_CLIENT_ORG_FIELD_SETTING,
        // For the Huntress deploy scripts to pass to the installer (they derive it
        // from the client name until switched), so a client rename cannot make
        // Huntress create a duplicate organization.
        'huntress_org_key' => HuntressConfig::TACTICAL_CLIENT_ORG_KEY_FIELD_SETTING,
    ];

    /**
     * The keys of CLIENT_CUSTOM_FIELD_ALLOWLIST whose value may be read back, with
     * the name the field has in Tactical. controld_org_id is left out: its value is
     * a code that enrols devices.
     *
     * @var array<string, string>
     */
    private const CLIENT_CUSTOM_FIELD_READABLE = [
        'huntress_org_key' => HuntressConfig::TACTICAL_CLIENT_ORG_KEY_FIELD_NAME,
    ];

    /** @var array<string, string> */
    private const STAGED_TO_DIRECT = [
        'tactical_stage_reset_patch_policies' => 'tactical_reset_patch_policies',
        'tactical_stage_run_policy_task_all' => 'tactical_run_policy_task_all',
        // tactical_remove_agent is STAGED-ONLY BY CONSTRUCTION. It is advertised
        // and granted under its canonical name like any other stageable verb, but
        // the canonical name has NO immediate implementation: execute() answers it
        // with a refusal that names the staged grant, so there is no code path from
        // an immediate grant to deleteAgent(). It is also listed in
        // McpToolModes::IMMEDIATE_REQUIRES_EXPLICIT_GRANT so a legacy full-surface
        // token resolves it to staged rather than inheriting immediate trust.
        // Upstream this call UNINSTALLS the RMM agent from the machine; re-enrolment
        // mints a new agent id and nothing about it is undoable from the API side.
        'tactical_stage_remove_agent' => 'tactical_remove_agent',
        // Immediate execution requires an explicit grant in McpToolModes; staged
        // callers retain cockpit approval and its pinned upstream target. Both
        // lanes share the guarded write because this field fans out client-wide.
        'tactical_stage_set_client_custom_field' => 'tactical_set_client_custom_field',
    ];

    /** @var array<int, string> */
    private const PATCH_APPROVAL_VALUES = ['manual', 'approve', 'ignore', 'inherit'];

    /** @var array<int, string> */
    private const PATCH_FREQUENCIES = ['daily', 'monthly', 'inherit'];

    /** @var array<int, string> */
    private const PATCH_REBOOT_VALUES = ['never', 'required', 'always', 'inherit'];

    /** @var array<int, string> */
    private const SCRIPT_SHELLS = ['powershell', 'cmd', 'python', 'shell', 'nushell', 'deno'];

    private const SCRIPT_BODY_AUDIT_PLACEHOLDER = '[script body withheld]';

    private const TASK_COMMAND_AUDIT_PLACEHOLDER = '[task command withheld]';

    private const TASK_SCRIPT_ARGS_AUDIT_PLACEHOLDER = '[task script args withheld]';

    private const POLICY_TASK_RESULT_NOTE = 'This is a policy task. Tactical keeps its results per device, not on the task. For the last result on one device, use tactical_get_device_tasks for that device.';

    private const POLICY_DESC_PLACEHOLDER = '[policy description withheld]';

    /**
     * The write tools hiddenValueError() checks, and whether each changes a
     * record that exists (true) or creates one (false).
     *
     * @var array<string, bool>
     */
    private const HIDDEN_VALUE_GUARDED_TOOLS = [
        'tactical_create_script' => false,
        'tactical_update_script' => true,
        'tactical_create_check' => false,
        'tactical_update_check' => true,
        'tactical_create_agent_task' => false,
        'tactical_create_policy_task' => false,
        'tactical_update_task' => true,
        'tactical_create_automation_policy' => false,
        'tactical_update_automation_policy' => true,
    ];

    /** Where the read tools cut a script description. */
    private const SCRIPT_DESCRIPTION_READ_LIMIT = 1000;

    private const SCRIPT_TEXT_FIELDS = ['name', 'description', 'category', 'syntax', 'filename', 'script_body', 'args', 'supported_platforms', 'env_vars'];

    private const TASK_TEXT_FIELDS = ['name', 'run_time_date', 'expire_date', 'actions'];

    /**
     * The arguments of those tools that hiddenValueError() checks.
     *
     * @var array<string, array<int, string>>
     */
    private const HIDDEN_VALUE_CHECKED_FIELDS = [
        'tactical_create_script' => self::SCRIPT_TEXT_FIELDS,
        'tactical_update_script' => self::SCRIPT_TEXT_FIELDS,
        'tactical_create_check' => ['name', 'script_args', 'env_vars'],
        'tactical_update_check' => ['script_args'],
        'tactical_create_agent_task' => self::TASK_TEXT_FIELDS,
        'tactical_create_policy_task' => self::TASK_TEXT_FIELDS,
        'tactical_update_task' => self::TASK_TEXT_FIELDS,
        'tactical_create_automation_policy' => ['name', 'desc'],
        'tactical_update_automation_policy' => ['name', 'desc'],
    ];

    private const TASK_RUN_ALL_CONFIRMATION = 'run policy task for all affected agents';

    /** @var array<int, string> */
    private const TASK_TYPES = ['daily', 'weekly', 'monthly', 'monthlydow', 'checkfailure', 'manual', 'runonce', 'onboarding'];

    /** @var array<int, string> */
    private const TASK_ALERT_SEVERITIES = ['info', 'warning', 'error'];

    /** The arguments tactical_update_check and tactical_delete_check both take: the reason, and those that name the check and its device or policy. */
    private const CHECK_SELECTOR_FIELDS = ['reason', 'check_id', 'client_id', 'policy_id', 'asset_id', 'hostname', 'confirm_policy_name', 'confirm_hostname'];

    private const CHECK_EDITABLE_FIELDS = ['script_args', 'run_interval', 'alert_severity', 'email_alert', 'text_alert', 'dashboard_alert', ...self::CHECK_RETURN_CODE_FIELDS];

    private const CHECK_RETURN_CODE_FIELDS = ['success_return_codes', 'info_return_codes', 'warning_return_codes'];

    /** The check types whose own alert_severity Tactical reads; for the others it reads the severity of the result. */
    private const CHECK_TYPES_WITH_SEVERITY = ['ping', 'winsvc', 'eventlog'];

    /** The severities TacticalAlertService knows; info and informational are one level there. */
    private const ALERT_LEVEL_NAMES = ['error' => 'error', 'warning' => 'warning', 'info' => 'info', 'informational' => 'info'];

    /** @var array<int, string> */
    private const TASK_SUPPORTED_PLATFORMS = ['windows', 'linux', 'darwin'];

    public function __construct(
        private readonly TacticalClient $client,
        private readonly TacticalDeviceSyncService $deviceSync,
        private readonly TacticalScriptSyncService $scriptSync,
        private readonly TacticalProvisioningService $provisioning,
        private readonly ActionRedactor $redactor,
    ) {}

    /** @return array<int, array<string, mixed>> */
    public static function definitions(): array
    {
        return [
            self::createClientSiteTool(),
            self::provisionClientSiteTool(),
            self::setAgentCustomFieldTool(),
            self::upsertUrlActionTool(),
            self::upsertAlertTemplateTool(),
            self::setDefaultAlertTemplateTool(),
            self::getOrCreateInstallerTool(),
            self::generateInstallerTool(),
            self::syncDevicesTool(),
            self::syncScriptsTool(),
            self::provisionAlertTicketingTool(),
            self::listScriptsTool(),
            self::createScriptTool(),
            self::getScriptDetailTool(),
            self::updateScriptTool(),
            self::deleteScriptTool(),
            self::downloadScriptTool(),
            self::listAutomationPoliciesTool(),
            self::createAutomationPolicyTool(),
            self::getAutomationPolicyTool(),
            self::updateAutomationPolicyTool(),
            self::deleteAutomationPolicyTool(),
            self::getAutomationPolicyRelatedTool(),
            self::assignAutomationPolicyTool(),
            self::createCheckTool(),
            self::updateCheckTool(),
            self::deleteCheckTool(),
            self::getAlertSettingsTool(),
            self::listTasksTool(),
            self::listAgentTasksTool(),
            self::listPolicyTasksTool(),
            self::createAgentTaskTool(),
            self::createPolicyTaskTool(),
            self::getTaskTool(),
            self::updateTaskTool(),
            self::deleteTaskTool(),
            self::runAgentTaskTool(),
            self::runPolicyTaskOnAgentTool(),
            self::runPolicyTaskAllTool(),
            self::stageRunPolicyTaskAllTool(),
            self::createPatchPolicyTool(),
            self::updatePatchPolicyTool(),
            self::deletePatchPolicyTool(),
            self::resetPatchPoliciesTool(),
            self::stageResetPatchPoliciesTool(),
            self::removeAgentTool(),
            self::stageRemoveAgentTool(),
            self::setClientCustomFieldTool(),
            self::stageSetClientCustomFieldTool(),
            self::getClientCustomFieldTool(),
        ];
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

    public static function requiresClient(string $toolName): bool
    {
        return in_array($toolName, self::CLIENT_SCOPED_TOOLS, true);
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

    /** @return array<string, mixed> */
    public function execute(string $name, array $arguments, ?int $clientId, string $actorLabel, ?string $tokenLabel = null): array
    {
        if (! TacticalConfig::isEnabled()) {
            return ['error' => 'Tactical RMM is disabled or not configured'];
        }

        if (isset(self::STAGED_TO_DIRECT[$name])) {
            $staged = match ($name) {
                'tactical_stage_reset_patch_policies' => $this->stagePatchPolicyReset($arguments, (int) $clientId, $actorLabel, $tokenLabel),
                'tactical_stage_run_policy_task_all' => $this->stagePolicyTaskRunAll($arguments, (int) $clientId, $actorLabel, $tokenLabel),
                'tactical_stage_remove_agent' => $this->stageAgentRemoval($arguments, (int) $clientId, $actorLabel, $tokenLabel),
                'tactical_stage_set_client_custom_field' => $this->stageClientCustomField($arguments, (int) $clientId, $actorLabel, $tokenLabel),
                default => ['error' => "Unknown Tactical staged admin tool: {$name}"],
            };
            // Same outcome recording as the PSA/Assistant executors: a returned
            // ['error' => ...] here is a failure, not a pending outcome.
            TicketToolActivityContext::current()?->finish($staged);

            return $staged;
        }

        $result = match ($name) {
            'tactical_create_client_site', 'tactical_provision_client_site' => $this->createClientSite($name, $arguments, (int) $clientId, $actorLabel),
            'tactical_set_agent_custom_field' => $this->setAgentCustomField($arguments, (int) $clientId, $actorLabel),
            'tactical_upsert_url_action' => $this->upsertUrlAction($arguments, $actorLabel),
            'tactical_upsert_alert_template' => $this->upsertAlertTemplate($arguments, $actorLabel),
            'tactical_set_default_alert_template' => $this->setDefaultAlertTemplate($arguments, $actorLabel),
            'tactical_get_or_create_installer', 'tactical_generate_installer' => $this->getInstaller($name, $arguments, (int) $clientId, $actorLabel),
            'tactical_sync_devices_now' => $this->syncDevices($arguments, (int) $clientId, $actorLabel),
            'tactical_sync_scripts_now' => $this->syncScripts($arguments, $actorLabel),
            'tactical_provision_alert_ticketing' => $this->provisionAlertTicketing($arguments, $actorLabel),
            'tactical_list_global_scripts' => $this->listScripts($arguments, $actorLabel),
            'tactical_create_script' => $this->createScript($arguments, $actorLabel),
            'tactical_get_script_detail' => $this->getScriptDetail($arguments, $actorLabel),
            'tactical_update_script' => $this->updateScript($arguments, $actorLabel),
            'tactical_delete_script' => $this->deleteScript($arguments, $actorLabel),
            'tactical_download_script' => $this->downloadScript($arguments, $actorLabel),
            'tactical_list_automation_policies' => $this->listAutomationPolicies($arguments, $actorLabel),
            'tactical_create_automation_policy' => $this->createAutomationPolicy($arguments, $actorLabel),
            'tactical_get_automation_policy' => $this->getAutomationPolicy($arguments, $actorLabel),
            'tactical_update_automation_policy' => $this->updateAutomationPolicy($arguments, $actorLabel),
            'tactical_delete_automation_policy' => $this->deleteAutomationPolicy($arguments, $actorLabel),
            'tactical_get_automation_policy_related' => $this->getAutomationPolicyRelated($arguments, $actorLabel),
            'tactical_assign_automation_policy' => $this->assignAutomationPolicy($arguments, (int) $clientId, $actorLabel),
            'tactical_create_check' => $this->createCheck($arguments, $clientId, $actorLabel),
            'tactical_update_check' => $this->updateCheck($arguments, $clientId, $actorLabel),
            'tactical_delete_check' => $this->deleteCheck($arguments, $clientId, $actorLabel),
            'tactical_get_alert_settings' => $this->getAlertSettings($arguments, $actorLabel),
            'tactical_list_tasks' => $this->listTasks($arguments, $actorLabel),
            'tactical_list_agent_tasks' => $this->listAgentTasks($arguments, (int) $clientId, $actorLabel),
            'tactical_list_policy_tasks' => $this->listPolicyTasks($arguments, $actorLabel),
            'tactical_create_agent_task' => $this->createAgentTask($arguments, (int) $clientId, $actorLabel),
            'tactical_create_policy_task' => $this->createPolicyTask($arguments, $actorLabel),
            'tactical_get_task' => $this->getTask($arguments, $actorLabel),
            'tactical_update_task' => $this->updateTask($arguments, $actorLabel),
            'tactical_delete_task' => $this->deleteTask($arguments, $actorLabel),
            'tactical_run_agent_task' => $this->runAgentTask($arguments, (int) $clientId, $actorLabel),
            'tactical_run_policy_task_on_agent' => $this->runPolicyTaskOnAgent($arguments, (int) $clientId, $actorLabel),
            'tactical_run_policy_task_all' => $this->runPolicyTaskAll($arguments, $actorLabel),
            'tactical_create_patch_policy' => $this->createPatchPolicy($arguments, (int) $clientId, $actorLabel),
            'tactical_update_patch_policy' => $this->updatePatchPolicy($arguments, (int) $clientId, $actorLabel),
            'tactical_delete_patch_policy' => $this->deletePatchPolicy($arguments, (int) $clientId, $actorLabel),
            'tactical_reset_patch_policies' => $this->resetPatchPolicies($arguments, (int) $clientId, $actorLabel),
            'tactical_remove_agent' => $this->immediateAgentRemovalRefused($arguments, $clientId, $actorLabel),
            'tactical_set_client_custom_field' => $this->immediateClientCustomField($arguments, $clientId, $actorLabel),
            'tactical_get_client_custom_field' => $this->getClientCustomField($arguments, (int) $clientId, $actorLabel),
            default => ['error' => "Unknown Tactical admin tool: {$name}"],
        };
        TicketToolActivityContext::current()?->finish($result);

        return $result;
    }

    /** @return array<string, mixed> */
    private function createClientSite(string $tool, array $arguments, int $clientId, string $actorLabel): array
    {
        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $client = Client::find($clientId);
        if (! $client) {
            $this->auditAttempt($tool, 'rejected', $clientId, $this->contentHash($tool, $clientId, 'client', $arguments), 'Client not found.', $actorLabel);

            return ['error' => 'Client not found'];
        }

        if (is_string($client->tactical_site_id) && trim($client->tactical_site_id) !== '') {
            $contentHash = $this->contentHash($tool, $clientId, 'client', ['already_mapped' => $client->tactical_site_id]);
            $this->auditAttempt($tool, 'executed', $clientId, $contentHash, "Client already mapped to Tactical site {$client->tactical_site_id}; no upstream call made.", $actorLabel);

            return [
                'success' => true,
                'idempotent' => true,
                'tactical_site_id' => $client->tactical_site_id,
                'message' => 'Client already has a Tactical site mapping.',
            ];
        }

        $workstationPolicyId = $this->positiveInteger($arguments['workstation_policy_id'] ?? null);
        $serverPolicyId = $this->positiveInteger($arguments['server_policy_id'] ?? null);
        if (array_key_exists('workstation_policy_id', $arguments) && $workstationPolicyId === null) {
            $this->auditAttempt($tool, 'rejected', $clientId, $this->contentHash($tool, $clientId, 'client', $arguments), 'workstation_policy_id must be a positive integer if supplied.', $actorLabel);

            return ['error' => 'workstation_policy_id must be a positive integer if supplied'];
        }
        if (array_key_exists('server_policy_id', $arguments) && $serverPolicyId === null) {
            $this->auditAttempt($tool, 'rejected', $clientId, $this->contentHash($tool, $clientId, 'client', $arguments), 'server_policy_id must be a positive integer if supplied.', $actorLabel);

            return ['error' => 'server_policy_id must be a positive integer if supplied'];
        }

        $params = [
            'client_name' => $client->name,
            'site_name' => 'Main',
            'workstation_policy_id' => $workstationPolicyId,
            'server_policy_id' => $serverPolicyId,
        ];
        $contentHash = $this->contentHash($tool, $clientId, 'client', $params);
        if ($this->alreadyExecuted($tool, $clientId, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, "Duplicate {$tool} suppressed before upstream call.", $actorLabel);

            return [
                'success' => true,
                'idempotent' => true,
                'message' => 'Already executed identical Tactical admin action recently; no upstream call was made.',
            ];
        }
        if ($this->cooldownActive($tool, $clientId, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, "{$tool} cooldown active; upstream call refused.", $actorLabel);

            return ['error' => "{$tool} cooldown active for this client; no upstream call was made."];
        }

        try {
            $policyError = $this->policyIdsError($workstationPolicyId, $serverPolicyId);
            if ($policyError !== null) {
                $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $policyError, $actorLabel);

                return ['error' => $policyError];
            }

            $existing = collect($this->client->getClients())
                ->first(fn (array $candidate): bool => strcasecmp((string) ($candidate['name'] ?? ''), (string) $client->name) === 0);

            if ($existing !== null) {
                $siteName = trim((string) ($existing['sites'][0]['name'] ?? 'Main')) ?: 'Main';
                $siteKey = $this->siteKey((string) $client->name, $siteName);
                if ($error = $this->siteKeyCollision($siteKey, $client->id)) {
                    $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $error, $actorLabel);

                    return ['error' => $error];
                }

                $client->update(['tactical_site_id' => $siteKey]);
                $this->auditAttempt($tool, 'executed', $clientId, $contentHash, "Linked PSA client #{$client->id} to existing Tactical site {$siteKey}.", $actorLabel);

                return [
                    'success' => true,
                    'idempotent' => true,
                    'tactical_site_id' => $siteKey,
                    'message' => 'Linked to existing Tactical client/site.',
                ];
            }

            $created = $this->client->createClient((string) $client->name, 'Main', $workstationPolicyId, $serverPolicyId);
            $siteKey = $this->siteKey((string) ($created['client_name'] ?? $client->name), (string) ($created['site_name'] ?? 'Main'));
            if ($error = $this->siteKeyCollision($siteKey, $client->id)) {
                $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $error, $actorLabel);

                return ['error' => $error];
            }

            $client->update(['tactical_site_id' => $siteKey]);
            $this->auditAttempt($tool, 'executed', $clientId, $contentHash, "Created Tactical client/site {$siteKey} and linked PSA client #{$client->id}.", $actorLabel);

            return [
                'success' => true,
                'tactical_site_id' => $siteKey,
                'message' => 'Tactical client/site created and linked.',
            ];
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical client-site provisioning');
            $this->auditAttempt($tool, 'error', $clientId, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }
    }

    /** @return array<string, mixed> */
    private function setAgentCustomField(array $arguments, int $clientId, string $actorLabel): array
    {
        $tool = 'tactical_set_agent_custom_field';
        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $fieldKey = mb_strtolower(trim((string) ($arguments['field_key'] ?? '')));
        $fieldId = self::CUSTOM_FIELD_ALLOWLIST[$fieldKey] ?? null;
        $value = array_key_exists('value', $arguments) && is_scalar($arguments['value'])
            ? (string) $arguments['value']
            : null;

        $params = ['field_key' => $fieldKey, 'asset_id' => $arguments['asset_id'] ?? null, 'hostname' => $arguments['hostname'] ?? null];
        $contentHash = $this->contentHash($tool, $clientId, 'asset-field', $params);

        if ($fieldId === null) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, 'field_key is not an allowlisted PSA-owned Tactical custom field.', $actorLabel);

            return ['error' => 'field_key is not an allowlisted PSA-owned Tactical custom field'];
        }
        if ($value === null) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, 'value is required.', $actorLabel);

            return ['error' => 'value is required'];
        }

        $asset = $this->resolveAsset($arguments, $clientId);
        if (is_array($asset)) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $asset['error'], $actorLabel);

            return ['error' => $asset['error']];
        }

        if ($error = $this->linkedAgentError($asset)) {
            $this->auditAttempt($tool, 'rejected', $clientId, $this->contentHash($tool, $clientId, (string) $asset->id, $params), $error, $actorLabel);

            return ['error' => $error];
        }

        $contentHash = $this->contentHash($tool, $clientId, (string) $asset->id, $params);
        if ($this->alreadyExecuted($tool, $clientId, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Duplicate custom-field write suppressed before upstream call.', $actorLabel);

            return [
                'success' => true,
                'idempotent' => true,
                'message' => 'Already executed identical Tactical custom-field write recently; no upstream call was made.',
            ];
        }
        if ($this->cooldownActive($tool, $clientId, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Custom-field write cooldown active; upstream call refused.', $actorLabel);

            return ['error' => 'tactical_set_agent_custom_field cooldown active for this client; no upstream call was made.'];
        }

        try {
            $this->client->setAgentCustomField((string) $asset->tacticalAsset->agent_id, $fieldId, $value);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical custom-field write');
            $this->auditAttempt($tool, 'error', $clientId, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $this->auditAttempt($tool, 'executed', $clientId, $contentHash, "Set PSA-owned Tactical custom field {$fieldKey} for asset #{$asset->id}.", $actorLabel);

        return [
            'success' => true,
            'asset_id' => $asset->id,
            'field_key' => $fieldKey,
            'message' => 'Tactical custom field updated.',
        ];
    }

    /** @return array<string, mixed> */
    private function upsertUrlAction(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_upsert_url_action';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $contentHash = $this->contentHash($tool, null, 'url-action', ['name' => self::URL_ACTION_NAME]);
        if ($this->alreadyExecuted($tool, null, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Duplicate PSA URL action upsert suppressed before upstream call.', $actorLabel);

            return [
                'success' => true,
                'idempotent' => true,
                'message' => 'Already executed identical Tactical URL action upsert recently; no upstream call was made.',
            ];
        }
        if ($this->cooldownActive($tool, null, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'URL action upsert cooldown active; upstream call refused.', $actorLabel);

            return ['error' => 'tactical_upsert_url_action cooldown active; no upstream call was made.'];
        }

        $body = $this->buildUrlActionBody($this->webhookKey());

        try {
            $storedId = TacticalConfig::urlActionId();
            if ($storedId !== null) {
                $existing = $this->findById($this->client->getUrlActions(), $storedId);
                if ($existing !== null && ($existing['name'] ?? null) !== self::URL_ACTION_NAME) {
                    $message = 'Stored Tactical URL action id is not PSA-owned; refused to clobber it.';
                    $this->auditAttempt($tool, 'blocked', null, $contentHash, $message, $actorLabel);

                    return ['error' => $message];
                }

                if ($existing !== null) {
                    $this->client->updateUrlAction($storedId, $body);
                    $newId = $storedId;
                } else {
                    $this->client->createUrlAction($body);
                    $newId = $this->findHighestIdByName($this->client->getUrlActions(), self::URL_ACTION_NAME, 'Tactical URLAction');
                }
            } else {
                $this->client->createUrlAction($body);
                $newId = $this->findHighestIdByName($this->client->getUrlActions(), self::URL_ACTION_NAME, 'Tactical URLAction');
            }
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical URL action upsert');
            $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        Setting::setValue('tactical_url_action_id', (string) $newId);
        $this->auditAttempt($tool, 'executed', null, $contentHash, "Upserted PSA-owned Tactical URL action id {$newId}.", $actorLabel);

        return [
            'success' => true,
            'url_action_id' => $newId,
            'message' => 'PSA Tactical URL action upserted.',
        ];
    }

    /** @return array<string, mixed> */
    private function upsertAlertTemplate(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_upsert_alert_template';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $urlActionId = TacticalConfig::urlActionId();
        $contentHash = $this->contentHash($tool, null, 'alert-template', ['name' => self::ALERT_TEMPLATE_NAME, 'url_action_id' => $urlActionId]);
        if ($urlActionId === null) {
            $this->auditAttempt($tool, 'rejected', null, $contentHash, 'Tactical URL action is not provisioned yet.', $actorLabel);

            return ['error' => 'Tactical URL action is not provisioned yet; run tactical_upsert_url_action first'];
        }
        if ($this->alreadyExecuted($tool, null, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Duplicate PSA alert template upsert suppressed before upstream call.', $actorLabel);

            return [
                'success' => true,
                'idempotent' => true,
                'message' => 'Already executed identical Tactical alert template upsert recently; no upstream call was made.',
            ];
        }
        if ($this->cooldownActive($tool, null, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Alert template upsert cooldown active; upstream call refused.', $actorLabel);

            return ['error' => 'tactical_upsert_alert_template cooldown active; no upstream call was made.'];
        }

        $body = $this->buildAlertTemplateBody($urlActionId);

        try {
            $storedId = TacticalConfig::alertTemplateId();
            if ($storedId !== null) {
                $existing = $this->findById($this->client->getAlertTemplates(), $storedId);
                if ($existing !== null && ($existing['name'] ?? null) !== self::ALERT_TEMPLATE_NAME) {
                    $message = 'Stored Tactical alert template id is not PSA-owned; refused to clobber it.';
                    $this->auditAttempt($tool, 'blocked', null, $contentHash, $message, $actorLabel);

                    return ['error' => $message];
                }

                if ($existing !== null) {
                    $this->client->updateAlertTemplate($storedId, $body);
                    $newId = $storedId;
                } else {
                    $this->client->createAlertTemplate($body);
                    $newId = $this->findHighestIdByName($this->client->getAlertTemplates(), self::ALERT_TEMPLATE_NAME, 'Tactical AlertTemplate');
                }
            } else {
                $this->client->createAlertTemplate($body);
                $newId = $this->findHighestIdByName($this->client->getAlertTemplates(), self::ALERT_TEMPLATE_NAME, 'Tactical AlertTemplate');
            }
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical alert template upsert');
            $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        Setting::setValue('tactical_alert_template_id', (string) $newId);
        $this->auditAttempt($tool, 'executed', null, $contentHash, "Upserted PSA-owned Tactical alert template id {$newId}.", $actorLabel);

        return [
            'success' => true,
            'alert_template_id' => $newId,
            'message' => 'PSA Tactical alert template upserted.',
        ];
    }

    /** @return array<string, mixed> */
    private function setDefaultAlertTemplate(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_set_default_alert_template';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $targetId = TacticalConfig::alertTemplateId();
        $contentHash = $this->contentHash($tool, null, 'core-default-alert-template', ['alert_template_id' => $targetId]);
        if ($targetId === null) {
            $this->auditAttempt($tool, 'rejected', null, $contentHash, 'Tactical alert template is not provisioned yet.', $actorLabel);

            return ['error' => 'Tactical alert template is not provisioned yet; run tactical_upsert_alert_template first'];
        }
        if ($this->alreadyExecuted($tool, null, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Duplicate default alert-template set suppressed before upstream call.', $actorLabel);

            return [
                'success' => true,
                'idempotent' => true,
                'message' => 'Already set this Tactical default alert template recently; no upstream call was made.',
            ];
        }
        if ($this->cooldownActive($tool, null, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Default alert-template cooldown active; upstream call refused.', $actorLabel);

            return ['error' => 'tactical_set_default_alert_template cooldown active; no upstream call was made.'];
        }

        try {
            $coreSettings = $this->client->getCoreSettings();
            $currentDefault = $coreSettings['alert_template'] ?? null;
            if ($currentDefault !== null && $currentDefault !== '' && (int) $currentDefault > 0 && (int) $currentDefault !== $targetId) {
                Setting::setValue('tactical_prior_default_alert_template_id', (string) $currentDefault);
                $message = "refused to clobber existing Tactical default alert template id {$currentDefault}; PSA template id {$targetId} was left unassigned.";
                $this->auditAttempt($tool, 'blocked', null, $contentHash, $message, $actorLabel);

                return ['error' => $message];
            }

            $this->client->setDefaultAlertTemplate($targetId);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical default alert-template update');
            $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $this->auditAttempt($tool, 'executed', null, $contentHash, "Set Tactical global default alert template to PSA template id {$targetId}.", $actorLabel);

        return [
            'success' => true,
            'alert_template_id' => $targetId,
            'message' => 'Tactical default alert template set to the PSA-owned template.',
        ];
    }

    /** @return array<string, mixed> */
    private function getInstaller(string $tool, array $arguments, int $clientId, string $actorLabel): array
    {
        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $client = Client::find($clientId);
        $platform = $this->installerPlatform($arguments['platform'] ?? null);
        $contentHash = $this->contentHash($tool, $clientId, 'installer', ['platform' => $platform]);

        if (! $client) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, 'Client not found.', $actorLabel);

            return ['error' => 'Client not found'];
        }
        if (! is_string($client->tactical_site_id) || trim($client->tactical_site_id) === '') {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, 'Client has no Tactical site mapping.', $actorLabel);

            return ['error' => 'Client has no Tactical site mapping'];
        }
        if ($platform === null) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, 'platform must be one of: windows, mac, linux.', $actorLabel);

            return ['error' => 'platform must be one of: windows, mac, linux'];
        }
        if ($this->cooldownActive($tool, $clientId, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Installer generation cooldown active; upstream call refused.', $actorLabel);

            return ['error' => "{$tool} cooldown active for this client; no upstream call was made."];
        }

        $installer = $this->client->getInstallerInfo((string) $client->tactical_site_id, $platform);
        if ($installer === null) {
            $this->auditAttempt($tool, 'error', $clientId, $contentHash, 'Tactical did not return installer information.', $actorLabel);

            return ['error' => 'Tactical did not return installer information'];
        }

        if (! Validator::make(['u' => $installer->downloadUrl], ['u' => [new SafeTacticalWebUrl]])->passes()) {
            $this->auditAttempt($tool, 'error', $clientId, $contentHash, 'Tactical installer URL failed safety validation.', $actorLabel);

            return ['error' => 'Tactical installer URL failed safety validation'];
        }

        // #841: the download URL alone is the bare agent binary and does not
        // install. The registering command comes back beside it as
        // InstallerInfo::$installScript and is returned here under the SAME
        // contract as the URL — once, never audited, never logged (it carries a
        // live --auth enrolment token). SafeTacticalWebUrl validates a URL and
        // cannot speak to a command string; TacticalClient::installerCommand()
        // is what rejects an unusable one, and a null there is reported rather
        // than papered over, because a caller who is told only to download is
        // exactly the failure this fixes.
        $installCommand = $installer->hasScript() ? $installer->installScript : null;

        $this->auditAttempt($tool, 'executed', $clientId, $contentHash, "Generated {$platform} installer for PSA client #{$client->id}; signed URL"
            .($installCommand !== null ? ' and install command' : '')
            .' returned but not retained.', $actorLabel);

        return [
            'success' => true,
            'platform' => $platform,
            'download_url' => $installer->downloadUrl,
            'install_command' => $installCommand,
            'requires_install_command' => $installCommand !== null,
            'instructions' => $installer->instructions,
            'message' => $installCommand !== null
                ? 'Signed installer URL and install command generated. Both are returned once and not retained in audits. '
                    .'The download alone does NOT register the device — the recipient must run install_command as well.'
                : 'Signed installer URL generated. It is returned once and not retained in audits. '
                    .'Tactical returned no usable install command, so this download will NOT register the device on its own.',
        ];
    }

    /** @return array<string, mixed> */
    private function syncDevices(array $arguments, int $clientId, string $actorLabel): array
    {
        $tool = 'tactical_sync_devices_now';
        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $client = Client::find($clientId);
        $contentHash = $this->contentHash($tool, $clientId, 'device-sync', ['client_id' => $clientId]);
        if (! $client) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, 'Client not found.', $actorLabel);

            return ['error' => 'Client not found'];
        }
        if (! is_string($client->tactical_site_id) || trim($client->tactical_site_id) === '') {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, 'Client has no Tactical site mapping.', $actorLabel);

            return ['error' => 'Client has no Tactical site mapping'];
        }
        if ($this->alreadyExecuted($tool, $clientId, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Duplicate Tactical device sync suppressed before upstream call.', $actorLabel);

            return [
                'success' => true,
                'idempotent' => true,
                'message' => 'Already synced Tactical devices for this client recently; no upstream call was made.',
            ];
        }
        if ($this->cooldownActive($tool, $clientId, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Device sync cooldown active; upstream call refused.', $actorLabel);

            return ['error' => 'tactical_sync_devices_now cooldown active for this client; no upstream call was made.'];
        }

        $result = $this->deviceSync->syncDevices($clientId);
        $status = $result->errors > 0 ? 'error' : 'executed';
        $this->auditAttempt($tool, $status, $clientId, $contentHash, 'Tactical device sync complete: '.$result->summary().'.', $actorLabel);

        // Skips are not errors, but a caller told only "0 created" cannot tell
        // a quiet fleet from agents the sync refused to create assets for. The
        // counts, reasons and the (capped) retired-asset list ride both returns.
        // assets_skipped_reasons.soft_deleted_conflict counts skipped devices;
        // assets_skipped_retired_total counts the distinct retired assets, and
        // assets_skipped_retired_truncated says the list holds fewer of them.
        // The reasons map is an object even when empty: json_encode would
        // otherwise emit [] for no skips and {...} for some.
        $retired = $result->details['assets_skipped_retired'] ?? [];
        $retiredTotal = max(count($retired), (int) ($result->details['assets_skipped_retired_total'] ?? 0));
        $skips = [
            'assets_skipped' => (int) ($result->details['assets_skipped'] ?? 0),
            'assets_skipped_reasons' => (object) ($result->details['assets_skipped_reasons'] ?? []),
            'assets_skipped_retired' => $retired,
            'assets_skipped_retired_total' => $retiredTotal,
            'assets_skipped_retired_truncated' => $retiredTotal > count($retired),
        ];

        if ($result->errors > 0) {
            return [
                'error' => $result->summary(),
                'errors' => $result->errorMessages,
            ] + $skips;
        }

        return [
            'success' => true,
            'summary' => $result->summary(),
            'created' => $result->created,
            'updated' => $result->updated,
            'deactivated' => $result->deactivated,
        ] + $skips;
    }

    /** @return array<string, mixed> */
    private function syncScripts(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_sync_scripts_now';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $contentHash = $this->contentHash($tool, null, 'script-sync', ['catalog' => 'visible']);
        if ($this->alreadyExecuted($tool, null, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Duplicate Tactical script sync suppressed before upstream call.', $actorLabel);

            return [
                'success' => true,
                'idempotent' => true,
                'message' => 'Already synced Tactical scripts recently; no upstream call was made.',
            ];
        }
        if ($this->cooldownActive($tool, null, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Script sync cooldown active; upstream call refused.', $actorLabel);

            return ['error' => 'tactical_sync_scripts_now cooldown active; no upstream call was made.'];
        }

        $stats = $this->scriptSync->syncScripts();
        $this->auditAttempt($tool, 'executed', null, $contentHash, 'Tactical script catalog sync complete.', $actorLabel);

        return [
            'success' => true,
            'stats' => $stats,
            'message' => 'Tactical script catalog synced.',
        ];
    }

    /** @return array<string, mixed> */
    private function listScripts(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_list_global_scripts';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $showCommunity = $this->optionalBoolean($arguments['show_community'] ?? null, default: true);
        $showHidden = $this->optionalBoolean($arguments['show_hidden'] ?? null, default: false);
        if ($showCommunity === null || $showHidden === null) {
            $contentHash = $this->contentHash($tool, null, 'scripts', $arguments);
            $this->auditAttempt($tool, 'rejected', null, $contentHash, 'show_community and show_hidden must be booleans when supplied.', $actorLabel);

            return ['error' => 'show_community and show_hidden must be booleans when supplied'];
        }

        $contentHash = $this->contentHash($tool, null, 'scripts', [
            'show_community' => $showCommunity,
            'show_hidden' => $showHidden,
        ]);

        try {
            $scripts = $this->client->getScripts($showCommunity, $showHidden);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical script list');
            $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $mapped = array_values(array_map(fn (array $script): array => $this->mapScriptForResponse($script), array_filter($scripts, 'is_array')));
        $this->auditAttempt($tool, 'executed', null, $contentHash, 'Listed Tactical script metadata from the global script catalog.', $actorLabel);

        return [
            'success' => true,
            'count' => count($mapped),
            'scripts' => $mapped,
        ];
    }

    /** @return array<string, mixed> */
    private function createScript(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_create_script';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $body = $this->scriptBody($arguments, requireCreate: true);
        $contentHash = $this->contentHash($tool, null, 'script-create', $body['body'] ?? $arguments);
        if (isset($body['error'])) {
            $this->auditAttempt($tool, 'rejected', null, $contentHash, $body['error'], $actorLabel);

            return ['error' => $body['error']];
        }

        if ($this->alreadyExecuted($tool, null, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Duplicate Tactical script create suppressed before upstream call.', $actorLabel);

            return ['success' => true, 'idempotent' => true, 'message' => 'Already created an identical Tactical script recently; no upstream call was made.'];
        }
        if ($this->cooldownActive($tool, null, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Tactical script create cooldown active; upstream call refused.', $actorLabel);

            return ['error' => 'tactical_create_script cooldown active; no upstream call was made.'];
        }

        try {
            $result = $this->client->createScript($body['body']);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical script create');
            $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $scriptName = (string) ($body['body']['name'] ?? 'script');
        $this->auditAttempt($tool, 'executed', null, $contentHash, "Created Tactical global script '{$scriptName}' without retaining script body.", $actorLabel);

        return [
            'success' => true,
            'message' => is_scalar($result) ? (string) $result : 'Tactical script created.',
            'script_name' => $scriptName,
        ];
    }

    /** @return array<string, mixed> */
    private function getScriptDetail(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_get_script_detail';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $resolved = $this->resolvedScript($arguments, $tool, $actorLabel);
        if (isset($resolved['error'])) {
            return ['error' => $resolved['error']];
        }

        $contentHash = $this->contentHash($tool, null, 'script-'.$resolved['script_id'], ['detail' => true]);
        try {
            $script = $this->client->getScriptDetail((int) $resolved['script_id']);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical script detail');
            $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $this->auditAttempt($tool, 'executed', null, $contentHash, "Read Tactical script detail for '{$resolved['script_name']}' with script body withheld.", $actorLabel);

        return ['success' => true] + $this->mapScriptForResponse($script, includeBodyPlaceholder: true);
    }

    /** @return array<string, mixed> */
    private function updateScript(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_update_script';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $resolved = $this->resolvedScript($arguments, $tool, $actorLabel);
        if (isset($resolved['error'])) {
            return ['error' => $resolved['error']];
        }

        if (! $this->scriptIsProtected($resolved['script']) && ($message = $this->hiddenValueError($tool, $arguments))) {
            $this->auditAttempt($tool, 'rejected', null, $this->contentHash($tool, null, 'script-'.$resolved['script_id'], $arguments), $message, $actorLabel);

            return ['error' => $message];
        }

        $body = $this->scriptBody($arguments, requireCreate: false, script: $resolved['script']);
        $contentHash = $this->contentHash($tool, null, 'script-'.$resolved['script_id'], $body['body'] ?? $arguments);
        if (isset($body['error'])) {
            $this->auditAttempt($tool, 'rejected', null, $contentHash, $body['error'], $actorLabel);

            return ['error' => $body['error']];
        }
        if (($body['body'] ?? []) === []) {
            $this->auditAttempt($tool, 'rejected', null, $contentHash, 'At least one script field is required.', $actorLabel);

            return ['error' => 'At least one script field is required'];
        }
        if ($this->alreadyExecuted($tool, null, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Duplicate Tactical script update suppressed; no script update was sent.', $actorLabel);

            return ['success' => true, 'idempotent' => true, 'message' => 'Already updated this Tactical script recently; no script update was sent.'];
        }
        if ($this->cooldownActive($tool, null, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Tactical script update cooldown active; no script update was sent.', $actorLabel);

            return ['error' => 'tactical_update_script cooldown active; no script update was sent.'];
        }

        try {
            $result = $this->client->updateScript((int) $resolved['script_id'], $body['body']);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical script update');
            $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $this->auditAttempt($tool, 'executed', null, $contentHash, "Updated Tactical global script '{$resolved['script_name']}' without retaining script body.", $actorLabel);

        return [
            'success' => true,
            'script_name' => $resolved['script_name'],
            'message' => is_scalar($result) ? (string) $result : 'Tactical script updated.',
        ];
    }

    /** @return array<string, mixed> */
    private function deleteScript(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_delete_script';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $resolved = $this->resolvedScript($arguments, $tool, $actorLabel);
        if (isset($resolved['error'])) {
            return ['error' => $resolved['error']];
        }

        $contentHash = $this->contentHash($tool, null, 'script-'.$resolved['script_id'], ['delete' => true]);
        if ($this->scriptIsProtected($resolved['script'])) {
            $message = 'builtin/community scripts cannot be deleted.';
            $this->auditAttempt($tool, 'rejected', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $typed = trim((string) ($arguments['confirm_script_name'] ?? ''));
        if (strcasecmp($typed, (string) $resolved['script_name']) !== 0) {
            $message = 'The typed script name does not match this Tactical script.';
            $this->auditAttempt($tool, 'rejected', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        if ($this->alreadyExecuted($tool, null, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Duplicate Tactical script delete suppressed; no script delete was sent.', $actorLabel);

            return ['success' => true, 'idempotent' => true, 'message' => 'Already deleted this Tactical script recently; no script delete was sent.'];
        }
        if ($this->cooldownActive($tool, null, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Tactical script delete cooldown active; no script delete was sent.', $actorLabel);

            return ['error' => 'tactical_delete_script cooldown active; no script delete was sent.'];
        }

        try {
            $result = $this->client->deleteScript((int) $resolved['script_id']);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical script delete');
            $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $this->auditAttempt($tool, 'executed', null, $contentHash, "Deleted Tactical global script '{$resolved['script_name']}'.", $actorLabel);

        return [
            'success' => true,
            'script_name' => $resolved['script_name'],
            'message' => is_scalar($result) ? (string) $result : 'Tactical script deleted.',
        ];
    }

    /** @return array<string, mixed> */
    private function downloadScript(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_download_script';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $resolved = $this->resolvedScript($arguments, $tool, $actorLabel);
        if (isset($resolved['error'])) {
            return ['error' => $resolved['error']];
        }

        $contentHash = $this->contentHash($tool, null, 'script-'.$resolved['script_id'], [
            'with_snippets' => $arguments['with_snippets'] ?? true,
        ]);

        $typed = trim((string) ($arguments['confirm_script_name'] ?? ''));
        if (strcasecmp($typed, (string) $resolved['script_name']) !== 0) {
            $message = 'The typed script name does not match this Tactical script; typed script name confirmation is required before reading script body.';
            $this->auditAttempt($tool, 'rejected', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $withSnippets = $this->optionalBoolean($arguments['with_snippets'] ?? null, default: true);
        if ($withSnippets === null) {
            $message = 'with_snippets must be a boolean when supplied.';
            $this->auditAttempt($tool, 'rejected', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        try {
            $download = $this->client->downloadScript((int) $resolved['script_id'], $withSnippets);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical script download');
            $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $code = is_string($download['code'] ?? null) ? $download['code'] : '';
        $filename = is_string($download['filename'] ?? null) ? $download['filename'] : $resolved['script_name'];
        $this->auditAttempt($tool, 'executed', null, $contentHash, "Downloaded Tactical script body for '{$resolved['script_name']}' ({$filename}, ".mb_strlen($code).' bytes) without audit retention.', $actorLabel);

        return [
            'success' => true,
            'script_name' => $resolved['script_name'],
            'filename' => $filename,
            'with_snippets' => $withSnippets,
            'code' => $code,
            'code_length' => mb_strlen($code),
        ];
    }

    /** @return array<string, mixed> */
    private function listAutomationPolicies(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_list_automation_policies';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $contentHash = $this->contentHash($tool, null, 'automation-policies', ['list' => true]);
        try {
            $policies = $this->client->getPolicies();
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical automation policy list');
            $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $mapped = array_values(array_map(fn (array $policy): array => $this->mapAutomationPolicyForResponse($policy), array_filter($policies, 'is_array')));
        $this->auditAttempt($tool, 'executed', null, $contentHash, 'Listed Tactical automation policy metadata.', $actorLabel);

        return [
            'success' => true,
            'count' => count($mapped),
            'policies' => $mapped,
        ];
    }

    /** @return array<string, mixed> */
    private function createAutomationPolicy(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_create_automation_policy';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $body = $this->automationPolicyBody($arguments, requireCreate: true);
        $contentHash = $this->contentHash($tool, null, 'automation-policy-create', $body['body'] ?? $arguments);
        if (isset($body['error'])) {
            $this->auditAttempt($tool, 'rejected', null, $contentHash, $body['error'], $actorLabel);

            return ['error' => $body['error']];
        }

        if (isset($body['copy_policy_id'])) {
            try {
                $copyPolicy = $this->policyById((int) $body['copy_policy_id']);
            } catch (TacticalClientException $e) {
                $message = $this->tacticalFailureMessage($e, 'Tactical automation policy lookup');
                $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

                return ['error' => $message];
            }

            if ($copyPolicy === null) {
                $message = "copy_id policy {$body['copy_policy_id']} was not found in Tactical getPolicies; no automation policy was created.";
                $this->auditAttempt($tool, 'rejected', null, $contentHash, $message, $actorLabel);

                return ['error' => $message];
            }
        }

        if ($this->alreadyExecuted($tool, null, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Duplicate automation-policy create suppressed; no automation-policy create was sent.', $actorLabel);

            return ['success' => true, 'idempotent' => true, 'message' => 'Already created an identical Tactical automation policy recently; no automation-policy create was sent.'];
        }
        if ($this->cooldownActive($tool, null, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Automation-policy create cooldown active; no automation-policy create was sent.', $actorLabel);

            return ['error' => 'tactical_create_automation_policy cooldown active; no automation-policy create was sent.'];
        }

        try {
            $result = $this->client->createAutomationPolicy($body['body']);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical automation policy create');
            $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $policyName = (string) ($body['body']['name'] ?? 'policy');
        $this->auditAttempt($tool, 'executed', null, $contentHash, "Created Tactical automation policy '{$policyName}'.", $actorLabel);

        return [
            'success' => true,
            'policy_name' => $policyName,
            'message' => is_scalar($result) ? (string) $result : 'Tactical automation policy created.',
        ];
    }

    /** @return array<string, mixed> */
    private function getAutomationPolicy(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_get_automation_policy';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $resolved = $this->resolvedAutomationPolicy($arguments, $tool, $actorLabel);
        if (isset($resolved['error'])) {
            return ['error' => $resolved['error']];
        }

        $contentHash = $this->contentHash($tool, null, 'automation-policy-'.$resolved['policy_id'], ['detail' => true]);
        try {
            $policy = $this->client->getAutomationPolicy((int) $resolved['policy_id']);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical automation policy detail');
            $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $this->auditAttempt($tool, 'executed', null, $contentHash, "Read Tactical automation policy '{$resolved['policy_name']}'.", $actorLabel);

        return ['success' => true, 'policy' => $this->mapAutomationPolicyForResponse($policy)];
    }

    /** @return array<string, mixed> */
    private function updateAutomationPolicy(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_update_automation_policy';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $body = $this->automationPolicyBody($arguments, requireCreate: false);
        $policyId = $this->positiveInteger($arguments['policy_id'] ?? null);
        $contentHash = $this->contentHash($tool, null, 'automation-policy-'.($policyId ?? 'unknown'), $body['body'] ?? $arguments);
        if (isset($body['error'])) {
            $this->auditAttempt($tool, 'rejected', null, $contentHash, $body['error'], $actorLabel);

            return ['error' => $body['error']];
        }

        $resolved = $this->resolvedAutomationPolicy($arguments, $tool, $actorLabel);
        if (isset($resolved['error'])) {
            return ['error' => $resolved['error']];
        }
        $contentHash = $this->contentHash($tool, null, 'automation-policy-'.$resolved['policy_id'], $body['body'] ?? $arguments);

        if (($body['body'] ?? []) === []) {
            $this->auditAttempt($tool, 'rejected', null, $contentHash, 'At least one automation policy field is required.', $actorLabel);

            return ['error' => 'At least one automation policy field is required'];
        }

        if ($this->alreadyExecuted($tool, null, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Duplicate automation-policy update suppressed; no automation-policy update was sent.', $actorLabel);

            return ['success' => true, 'idempotent' => true, 'message' => 'Already updated this Tactical automation policy recently; no automation-policy update was sent.'];
        }
        if ($this->cooldownActive($tool, null, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Automation-policy update cooldown active; no automation-policy update was sent.', $actorLabel);

            return ['error' => 'tactical_update_automation_policy cooldown active; no automation-policy update was sent.'];
        }

        try {
            $result = $this->client->updateAutomationPolicy((int) $resolved['policy_id'], $body['body']);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical automation policy update');
            $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $this->auditAttempt($tool, 'executed', null, $contentHash, "Updated Tactical automation policy '{$resolved['policy_name']}'.", $actorLabel);

        return [
            'success' => true,
            'policy_id' => $resolved['policy_id'],
            'policy_name' => $resolved['policy_name'],
            'message' => is_scalar($result) ? (string) $result : 'Tactical automation policy updated.',
        ];
    }

    /** @return array<string, mixed> */
    private function deleteAutomationPolicy(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_delete_automation_policy';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $resolved = $this->resolvedAutomationPolicy($arguments, $tool, $actorLabel);
        if (isset($resolved['error'])) {
            return ['error' => $resolved['error']];
        }

        $contentHash = $this->contentHash($tool, null, 'automation-policy-'.$resolved['policy_id'], ['delete' => true]);
        $typed = trim((string) ($arguments['confirm_policy_name'] ?? ''));
        if (strcasecmp($typed, (string) $resolved['policy_name']) !== 0) {
            $this->auditAttempt($tool, 'rejected', null, $contentHash, 'The typed policy name does not match this Tactical automation policy.', $actorLabel);

            return ['error' => 'The typed policy name does not match this Tactical automation policy.'];
        }

        if ($this->alreadyExecuted($tool, null, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Duplicate automation-policy delete suppressed; no automation-policy delete was sent.', $actorLabel);

            return ['success' => true, 'idempotent' => true, 'message' => 'Already deleted this Tactical automation policy recently; no automation-policy delete was sent.'];
        }
        if ($this->cooldownActive($tool, null, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Automation-policy delete cooldown active; no automation-policy delete was sent.', $actorLabel);

            return ['error' => 'tactical_delete_automation_policy cooldown active; no automation-policy delete was sent.'];
        }

        try {
            $result = $this->client->deleteAutomationPolicy((int) $resolved['policy_id']);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical automation policy delete');
            $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $this->auditAttempt($tool, 'executed', null, $contentHash, "Deleted Tactical automation policy '{$resolved['policy_name']}'.", $actorLabel);

        return [
            'success' => true,
            'policy_id' => $resolved['policy_id'],
            'policy_name' => $resolved['policy_name'],
            'message' => is_scalar($result) ? (string) $result : 'Tactical automation policy deleted.',
        ];
    }

    /** @return array<string, mixed> */
    private function getAutomationPolicyRelated(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_get_automation_policy_related';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $resolved = $this->resolvedAutomationPolicy($arguments, $tool, $actorLabel);
        if (isset($resolved['error'])) {
            return ['error' => $resolved['error']];
        }

        $contentHash = $this->contentHash($tool, null, 'automation-policy-'.$resolved['policy_id'], ['related' => true]);
        try {
            $related = $this->client->getAutomationPolicyRelated((int) $resolved['policy_id']);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical automation policy related');
            $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $this->auditAttempt($tool, 'executed', null, $contentHash, "Read related Tactical objects for automation policy '{$resolved['policy_name']}'.", $actorLabel);

        return [
            'success' => true,
            'policy' => $this->mapAutomationPolicyForResponse($resolved['policy']),
            'related' => $this->redactor->redactParams($related),
        ];
    }

    /** @return array<string, mixed> */
    private function assignAutomationPolicy(array $arguments, int $clientId, string $actorLabel): array
    {
        $tool = 'tactical_assign_automation_policy';
        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $unsupported = $this->unsupportedAutomationPolicyAssignmentFields($arguments);
        if ($unsupported !== []) {
            $message = 'Unsupported automation policy assignment fields: '.implode(', ', $unsupported).'.';
            $this->auditAttempt($tool, 'rejected', $clientId, $this->contentHash($tool, $clientId, 'policy-assignment', $arguments), $message, $actorLabel);

            return ['error' => $message];
        }

        $resolved = $this->resolvedAutomationPolicy($arguments, $tool, $actorLabel, $clientId);
        if (isset($resolved['error'])) {
            return ['error' => $resolved['error']];
        }

        $prepared = $this->automationPolicyAssignment($arguments, $clientId, (int) $resolved['policy_id']);
        $contentHash = $this->contentHash($tool, $clientId, $prepared['target_key'] ?? 'policy-assignment', $prepared['body'] ?? $arguments);
        if (isset($prepared['error'])) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $prepared['error'], $actorLabel);

            return ['error' => $prepared['error']];
        }

        if ($this->alreadyExecuted($tool, $clientId, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Duplicate automation-policy assignment suppressed; no assignment was sent.', $actorLabel);

            return ['success' => true, 'idempotent' => true, 'message' => 'Already assigned this Tactical automation policy recently; no assignment was sent.'];
        }
        if ($this->cooldownActiveForContent($tool, $clientId, $contentHash, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Automation-policy assignment cooldown active; no assignment was sent.', $actorLabel);

            return ['error' => 'tactical_assign_automation_policy cooldown active for this client; no assignment was sent.'];
        }

        try {
            $result = match ($prepared['target_type']) {
                'client' => $this->client->updateClientPolicies((int) $prepared['target_id'], $prepared['body']),
                'site' => $this->client->updateSitePolicies((int) $prepared['target_id'], $prepared['body']),
                'agent' => $this->client->updateAgentPolicy((string) $prepared['target_id'], $prepared['body']),
            };
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical automation policy assignment');
            $this->auditAttempt($tool, 'error', $clientId, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $this->auditAttempt($tool, 'executed', $clientId, $contentHash, "Assigned Tactical automation policy '{$resolved['policy_name']}' to {$prepared['label']}.", $actorLabel);

        return [
            'success' => true,
            'policy_id' => $resolved['policy_id'],
            'policy_name' => $resolved['policy_name'],
            'target_type' => $prepared['target_type'],
            'target_label' => $prepared['label'],
            'message' => is_scalar($result) ? (string) $result : 'Tactical automation policy assigned.',
        ];
    }

    /** @return array<string, mixed> */
    private function listTasks(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_list_tasks';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $contentHash = $this->contentHash($tool, null, 'tasks', ['list' => true]);
        try {
            $tasks = $this->client->getTasks();
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical task list');
            $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $mapped = $this->mapTasksForResponse($tasks);
        $this->auditAttempt($tool, 'executed', null, $contentHash, 'Listed Tactical automated task metadata.', $actorLabel);

        return ['success' => true, 'count' => count($mapped), 'tasks' => $mapped];
    }

    /** @return array<string, mixed> */
    private function listAgentTasks(array $arguments, int $clientId, string $actorLabel): array
    {
        $tool = 'tactical_list_agent_tasks';
        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $asset = $this->resolveAsset($arguments, $clientId);
        $contentHash = $this->contentHash($tool, $clientId, 'agent-tasks', [
            'asset_id' => $asset instanceof Asset ? $asset->id : null,
            'hostname' => $arguments['hostname'] ?? null,
        ]);
        if (is_array($asset)) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $asset['error'], $actorLabel);

            return ['error' => $asset['error']];
        }
        if ($error = $this->linkedAgentError($asset)) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $error, $actorLabel);

            return ['error' => $error];
        }

        try {
            $tasks = $this->client->getAgentTasks((string) $asset->tacticalAsset->agent_id);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical agent task list');
            $this->auditAttempt($tool, 'error', $clientId, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $mapped = $this->mapTasksForResponse($tasks);
        $this->auditAttempt($tool, 'executed', $clientId, $contentHash, 'Listed Tactical tasks for agent '.$this->targetHostname($asset).'.', $actorLabel);

        return ['success' => true, 'asset_id' => $asset->id, 'hostname' => $this->targetHostname($asset), 'count' => count($mapped), 'tasks' => $mapped];
    }

    /** @return array<string, mixed> */
    private function listPolicyTasks(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_list_policy_tasks';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $resolvedPolicy = $this->resolvedAutomationPolicy($arguments, $tool, $actorLabel);
        if (isset($resolvedPolicy['error'])) {
            return ['error' => $resolvedPolicy['error']];
        }

        $contentHash = $this->contentHash($tool, null, 'policy-'.$resolvedPolicy['policy_id'].'-tasks', ['list' => true]);
        try {
            $tasks = $this->client->getPolicyTasks((int) $resolvedPolicy['policy_id']);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical policy task list');
            $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $mapped = $this->mapTasksForResponse($tasks);
        $this->auditAttempt($tool, 'executed', null, $contentHash, "Listed Tactical tasks for automation policy '{$resolvedPolicy['policy_name']}'.", $actorLabel);

        return ['success' => true, 'policy_id' => $resolvedPolicy['policy_id'], 'policy_name' => $resolvedPolicy['policy_name'], 'count' => count($mapped), 'tasks' => $mapped];
    }

    /** @return array<string, mixed> */
    private function createCheck(array $arguments, ?int $clientId, string $actorLabel): array
    {
        $tool = 'tactical_create_check';
        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $body = $this->checkBody($arguments);
        $contentHash = $this->contentHash($tool, $clientId, 'check-create', $body['body'] ?? $arguments);
        if (isset($body['error'])) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $body['error'], $actorLabel);

            return ['error' => $body['error']];
        }

        $target = $this->checkTarget($arguments, $clientId, $tool, $actorLabel);
        if (isset($target['error'])) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $target['error'], $actorLabel);

            return ['error' => $target['error']];
        }

        if (($target['target_type'] ?? null) === 'policy' && ! $this->policyNameConfirmed($arguments, (string) ($target['policy_name'] ?? ''))) {
            $message = 'The typed policy name does not match this Tactical automation policy.';
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        if (($target['target_type'] ?? null) === 'agent' && ! $this->targetHostnameConfirmed($arguments, (string) ($target['hostname'] ?? ''))) {
            $message = 'The typed hostname does not match this PSA-derived Tactical agent.';
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $resolvedScript = $this->resolvedScript($arguments, $tool, $actorLabel);
        if (isset($resolvedScript['error'])) {
            return ['error' => $resolvedScript['error']];
        }

        // psa-0pb9m platform guard (revise: FAIL CLOSED, PRE-WRITE): a script
        // check whose script cannot run on the target platform fails on 100%
        // of executions forever — it manufactures broken coverage, not
        // monitoring. These pre-checks produce the audited, surface-friendly
        // refusals; the mandatory boundary (TacticalCheckPlatformGuard) is
        // enforced at the TacticalClient transport seam — every POST that
        // resolves to checks/, not just createCheck() — so no caller path
        // can bypass it (psa-0pb9m R5).
        $scriptRow = is_array($resolvedScript['script'] ?? null) ? $resolvedScript['script'] : [];
        $scriptShell = is_scalar($scriptRow['shell'] ?? null) ? (string) $scriptRow['shell'] : null;
        $scriptPlatforms = is_array($scriptRow['supported_platforms'] ?? null) ? $scriptRow['supported_platforms'] : null;
        $platformNote = null;

        // A vendor row with NO usable platform signal (no shell, no
        // supported_platforms) is UNKNOWN, not unconstrained — refused here,
        // before any compatibility math or membership read (psa-0pb9m R4
        // A4/S6: scriptIncompatibility() answers null and
        // incompatiblePlatforms() would otherwise have widened to [] — "no
        // membership proof required" — turning absent metadata back into
        // proof one layer below the boundary that just removed it).
        if (! TacticalCheckPlatformGuard::hasUsablePlatformSignal($scriptShell, $scriptPlatforms)) {
            $message = "Refusing to create this check: the Tactical getScripts row for script '{$resolvedScript['script_name']}' "
                ."(id {$resolvedScript['script_id']}) carries neither a shell nor any supported_platforms, so its platform "
                .'compatibility could not be verified — absence of metadata is not compatibility (psa-0pb9m). '
                .'Re-run tactical:sync-scripts, or verify the script in Tactical.';
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        if (($target['target_type'] ?? null) === 'agent') {
            // Unknown platform fails CLOSED: guessing here is how the original
            // wrong-platform always-failing check shipped. The remedy is a
            // device sync, not an override.
            if (($target['platform'] ?? null) === null) {
                $message = "Refusing to create this check: the platform of '{$target['hostname']}' is unknown to the PSA "
                    .'(no synced platform on the local snapshot). Run tactical:sync-devices to resolve it, then retry — '
                    .'creating a check against an unknown platform is how a wrong-platform always-failing check ships (psa-0pb9m).';
                $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $message, $actorLabel);

                return ['error' => $message];
            }

            $incompatibility = TacticalPlatform::scriptIncompatibility(
                $target['platform'] ?? null,
                $scriptShell,
                $scriptPlatforms,
            );

            if ($incompatibility !== null) {
                $message = "Refusing to create this check: {$incompatibility}. "
                    ."It would fail on every run on '{$target['hostname']}' and register as broken coverage "
                    .'(an always-failing check reads as monitored while verifying nothing — psa-0pb9m). '
                    .'Use a script compatible with the agent platform instead.';
                $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $message, $actorLabel);

                return ['error' => $message];
            }
        } elseif (($target['target_type'] ?? null) === 'policy') {
            // A non-empty supported_platforms is the vendor's own declaration
            // and is final both ways inside scriptIncompatibility — the same
            // reading the agent branch above gives it. A script that is not
            // delivery-scoped simply stays on the membership-proof path with
            // the blocked set as computed; re-deriving the shell's own
            // constraints with the declared list withheld would refuse on a
            // policy what the same script is allowed to do per agent, naming
            // a remedy (declare supported_platforms) the operator has already
            // applied (psa-0pb9m). The client-boundary guard derives the same
            // set.
            $blockedPlatforms = TacticalCheckPlatformGuard::incompatiblePlatforms($scriptShell, $scriptPlatforms);
            $deliveryScoped = TacticalCheckPlatformGuard::isPolicyDeliveryScoped($scriptShell, $scriptPlatforms);

            if ($blockedPlatforms !== [] && $deliveryScoped) {
                // A script whose DECLARED supported_platforms are all real
                // vendor platform tokens its own shell can run on is delivery-
                // scoped by Tactical itself: policy script checks reach a
                // member agent only when is_supported_script(supported_
                // platforms) says so, so members on undeclared platforms —
                // current or added later — never receive the check
                // (automation/models.py + agents/models.py, read at the
                // deployed v1.5.1 server 2026-08-25). No membership proof is
                // needed on a mixed-platform policy (Charlie's ruling,
                // 2026-08-25). A shell-only script gets no such scoping
                // (empty supported_platforms delivers everywhere), and a
                // script declaring an unknown/mis-cased token or a platform
                // its own shell cannot run on is not protected either — those
                // all stay on the proof path below.
                $platformNote = "Platform-scoped script on a policy: script '{$resolvedScript['script_name']}' declares "
                    .'supported_platforms, and Tactical delivers a policy script check only to member agents on a declared '
                    .'platform — members on '.implode('/', $blockedPlatforms).' (current or added later) never receive it, '
                    .'so no policy membership proof is required.';
            } elseif ($blockedPlatforms !== []) {
                // SERVER-DERIVED membership proof, before any write (psa-0pb9m
                // R2): a caller-assertable acknowledgement was an AI-settable
                // claim, not evidence — the policy's CURRENT member agents are
                // enumerated live from Tactical and every one must be on a
                // compatible platform. The client-boundary guard re-asserts
                // the same proof; this pre-check produces the audited,
                // surface-friendly refusal.
                $proof = TacticalCheckPlatformGuard::provePolicyMembership($this->client, (int) $target['target_id'], $blockedPlatforms);

                if (! $proof['proven']) {
                    $message = "Refusing to create this policy check before any write: script '{$resolvedScript['script_name']}' cannot run on "
                        .implode('/', $blockedPlatforms).' agents, and '.$proof['reason']
                        .' A check that cannot run on a member fails on every run there — broken-coverage noise, the original psa-0pb9m defect. '
                        .'There is no override: declare the script\'s supported_platforms in Tactical (delivery is then scoped to those '
                        .'platforms per member), make the policy cover only compatible platforms, or target the compatible agents directly.';
                    $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $message, $actorLabel);

                    return ['error' => $message];
                }

                $platformNote = 'Platform-bound script allowed by server-derived membership proof: the script cannot run on '
                    .implode('/', $blockedPlatforms)." agents, and policy '{$target['policy_name']}' currently has {$proof['members_checked']} member agent(s), "
                    .'every one on a compatible platform (verified against Tactical at write time; agents added to the policy later are not covered by this proof).';
            }
        }

        $payload = $target['body'];
        $payload['check_type'] = $body['body']['check_type'];
        $payload['script'] = (int) $resolvedScript['script_id'];
        foreach ($body['body'] as $key => $value) {
            if ($key !== 'check_type') {
                $payload[$key] = $value;
            }
        }

        $targetKey = (string) ($target['target_key'] ?? 'check-create');
        $targetClientId = ($target['target_type'] ?? null) === 'agent' ? $clientId : null;
        $contentHash = $this->contentHash($tool, $targetClientId, $targetKey, $payload);
        if ($this->alreadyExecuted($tool, $targetClientId, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', $targetClientId, $contentHash, 'Duplicate Tactical check create suppressed; no check create was sent.', $actorLabel);

            return ['success' => true, 'idempotent' => true, 'message' => 'Already created an identical Tactical check recently; no check create was sent.'];
        }
        if ($this->cooldownActive($tool, $targetClientId, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', $targetClientId, $contentHash, 'Tactical check create cooldown active; no check create was sent.', $actorLabel);

            return ['error' => 'tactical_create_check cooldown active; no check create was sent.'];
        }

        try {
            // The client-boundary guard resolves script metadata itself
            // (synced catalog, then a live getScripts read) — this call passes
            // no claim, and none is acceptable (psa-0pb9m R3: a caller-supplied
            // metadata array is assertion, not evidence).
            $result = $this->client->createCheck($payload);
            $checkId = $this->createdCheckId($target, $payload);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical check create');
            $this->auditAttempt($tool, 'error', $targetClientId, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $checkName = (string) ($payload['name'] ?? $resolvedScript['script_name']);
        $this->auditAttempt($tool, 'executed', $targetClientId, $contentHash, "Created Tactical script check '{$checkName}' for {$target['label']} using script '{$resolvedScript['script_name']}'.".($platformNote !== null ? ' '.$platformNote : ''), $actorLabel);

        $response = [
            'success' => true,
            'check_id' => $checkId,
            'target_type' => $target['target_type'],
            'target_id' => $target['target_id'],
            'script_name' => $resolvedScript['script_name'],
            'message' => is_scalar($result) ? (string) $result : 'Tactical check created.',
        ];

        if ($platformNote !== null) {
            $response['platform_note'] = $platformNote;
        }

        return $response;
    }

    /**
     * PUT checks/{id}/ keeps every field that is not sent (checks/views.py), so
     * only the given fields go out. Whether there is anything to change is decided
     * from the check as Tactical holds it now, never from an earlier call.
     *
     * @return array<string, mixed>
     */
    private function updateCheck(array $arguments, ?int $clientId, string $actorLabel): array
    {
        $tool = 'tactical_update_check';
        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel, ['check_id']);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $body = $this->checkChangeBody($arguments);
        $resolved = isset($body['error']) ? $body : $this->resolvedCheck($tool, $arguments, $clientId, $actorLabel);
        if (! isset($resolved['error']) && ($error = $this->checkTypeError($resolved['check'], $body['body']))) {
            $resolved['error'] = $error;
        }
        $targetClientId = array_key_exists('client_id', $resolved) ? $resolved['client_id'] : $clientId;
        $contentHash = $this->contentHash($tool, $targetClientId, 'check-'.($resolved['check_id'] ?? 'unknown'), $body['body'] ?? $arguments);
        if (isset($resolved['error'])) {
            $this->auditAttempt($tool, $resolved['status'] ?? 'rejected', $targetClientId, $contentHash, $resolved['error'], $actorLabel);

            return ['error' => $resolved['error']];
        }

        $body = $body['body'];
        $checkId = $resolved['check_id'];
        $label = $resolved['label'];
        if ($this->differingCheckFields($resolved['check'], $body) === []) {
            $this->auditAttempt($tool, 'blocked', $targetClientId, $contentHash, "{$label} already has these values; no edit was sent.", $actorLabel);

            return [
                'success' => true,
                'idempotent' => true,
                'message' => 'The check already has these values in Tactical; no edit was sent.',
                'check' => $this->mapCheckForResponse($resolved['check']),
            ] + $this->returnCodesBeforeAndAfter($body, $resolved['check'], $resolved['check']);
        }

        $answered = true;
        try {
            $this->client->put("checks/{$checkId}/", $body);
        } catch (TacticalClientException $e) {
            if ($this->refusedByTactical($e)) {
                $message = $this->tacticalFailureMessage($e, 'Tactical check edit');
                $this->auditAttempt($tool, 'error', $targetClientId, $contentHash, $message, $actorLabel);

                return ['error' => $message];
            }
            $answered = false;
        }

        $after = $this->liveChecksOrNull($resolved['target'])[$checkId] ?? null;
        $differing = $after === null ? [] : $this->differingCheckFields($after, $body);
        $verified = $after !== null && $differing === [];
        $sent = $answered ? 'Tactical reported no error for the edit' : 'Tactical did not confirm the edit';
        $message = match (true) {
            $verified && $answered => 'Tactical check edited; the check was read back and has the values asked for.',
            $verified => "{$sent}. The check was read back and has the values asked for.",
            $after === null => "{$sent}, and the check could not be read back. It is not known whether the edit was made. Read the check before trying again.",
            default => "{$sent}. When the check was read back, it did not have the value asked for in: ".implode(', ', $differing).'. Read the check again before trying again.',
        };

        $fields = implode(', ', array_map(
            fn (string $field): string => $field.($field === 'script_args' ? ' ('.count($body[$field]).', withheld)' : '='.json_encode($body[$field])),
            array_keys($body),
        ));
        $this->auditAttempt($tool, $verified ? 'executed' : 'executed_unverified', $targetClientId, $contentHash, "{$label}, asked for {$fields}. {$message}", $actorLabel);

        return array_filter([
            'error' => $verified || $answered ? null : $message,
            'success' => $verified,
            'verified' => $verified,
            'message' => $message,
            'differing_fields' => $differing === [] ? null : $differing,
            'check' => $after === null ? null : $this->mapCheckForResponse($after),
        ], fn (mixed $value): bool => $value !== null) + $this->returnCodesBeforeAndAfter($body, $resolved['check'], $after);
    }

    /**
     * The lists of return codes named in the call, as read before and after the edit. When no
     * edit was needed, both are the one read.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>|null  $after
     * @return array{return_codes?: array<string, array{before: list<int>|string, after: list<int>|string}>}
     */
    private function returnCodesBeforeAndAfter(array $body, array $before, ?array $after): array
    {
        $codes = fn (mixed $list): array|string => is_array($list) && array_is_list($list) && array_filter($list, is_int(...)) === $list ? $list : 'unknown';
        $shown = [];
        foreach (array_intersect(self::CHECK_RETURN_CODE_FIELDS, array_keys($body)) as $field) {
            $shown[$field] = ['before' => $codes($before[$field] ?? null), 'after' => $codes($after[$field] ?? null)];
        }

        return $shown === [] ? [] : ['return_codes' => $shown];
    }

    /** @return array<string, mixed> */
    private function deleteCheck(array $arguments, ?int $clientId, string $actorLabel): array
    {
        $tool = 'tactical_delete_check';
        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel, ['check_id']);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $unsupported = array_diff(array_keys($arguments), self::CHECK_SELECTOR_FIELDS, ['confirm_check_name', 'confirm_task_count']);
        $resolved = $unsupported !== []
            ? ['error' => 'Not accepted by tactical_delete_check: '.implode(', ', $unsupported).'.']
            : $this->resolvedCheck($tool, $arguments, $clientId, $actorLabel);
        if (! isset($resolved['error'])) {
            $typed = $this->requiredString($arguments, 'confirm_check_name');
            if ($resolved['name'] === '') {
                $resolved['error'] = 'Tactical gave no name and no readable_desc that can be read for this check, so the typed name cannot be compared. Nothing was sent.';
            } elseif ($typed === null || strcasecmp($typed, $resolved['name']) !== 0) {
                $resolved['error'] = "The typed check name does not match this Tactical check. The name compared is the check's name in Tactical or, when that is empty or cannot be read, its readable_desc. Nothing was sent.";
            }
        }
        // on_delete=SET_NULL on AutomatedTask.assigned_check (autotasks/models.py).
        $tasks = $resolved['check']['assignedtasks'] ?? null;
        $taskCount = is_array($tasks) && array_is_list($tasks) ? count($tasks) : null;
        if (! isset($resolved['error'])) {
            $typedCount = $arguments['confirm_task_count'] ?? null;
            $countGiven = array_key_exists('confirm_task_count', $arguments);
            if ($taskCount === null) {
                $resolved['error'] = 'Tactical did not say readably how many tasks are assigned to this check. Nothing was sent.';
            } elseif (($countGiven || $taskCount > 0) && $typedCount !== $taskCount && $typedCount !== (string) $taskCount) {
                $resolved['error'] = $taskCount === 0
                    ? 'No tasks are assigned to this check. To delete the check, repeat the call with confirm_task_count 0 or without it. Nothing was sent.'
                    : "{$taskCount} task(s) are assigned to this check. Deleting it leaves them in Tactical without a check, so a task that runs when this check fails is no longer started by it. To delete the check, repeat the call with confirm_task_count {$taskCount}. Nothing was sent.";
            }
        }
        $targetClientId = array_key_exists('client_id', $resolved) ? $resolved['client_id'] : $clientId;
        $contentHash = $this->contentHash($tool, $targetClientId, 'check-'.($resolved['check_id'] ?? 'unknown'), ['delete' => true]);
        if (isset($resolved['error'])) {
            $this->auditAttempt($tool, $resolved['status'] ?? 'rejected', $targetClientId, $contentHash, $resolved['error'], $actorLabel);

            return ['error' => $resolved['error']];
        }

        $checkId = $resolved['check_id'];
        $answered = true;
        try {
            $this->client->delete("checks/{$checkId}/");
        } catch (TacticalClientException $e) {
            // A 404 says that the check is not there, which the read below settles.
            if ($this->refusedByTactical($e) && $e->statusCode() !== 404) {
                $message = $this->tacticalFailureMessage($e, 'Tactical check delete');
                $this->auditAttempt($tool, 'error', $targetClientId, $contentHash, $message, $actorLabel);

                return ['error' => $message];
            }
            $answered = false;
        }

        $gone = $this->checkIsGone($checkId, $this->liveChecksOrNull($resolved['target']));
        $sent = $answered ? 'Tactical reported no error for the delete' : 'Tactical did not confirm the delete';
        $message = match ($gone) {
            true => $answered ? 'Tactical check deleted; reading Tactical afterwards showed that it is gone.' : "{$sent}. Reading Tactical afterwards showed that the check is gone.",
            false => "{$sent}. Reading Tactical afterwards showed that the check was still there. Read the list again before trying again.",
            null => "{$sent}. It is not known whether the check is gone, because reading Tactical afterwards gave no clear answer. Read the list before trying again.",
        };

        $taskNote = $taskCount === 0
            ? ''
            : " Before the delete, {$taskCount} task(s) were assigned to this check. Deleting a check leaves its tasks in place without a check, so a task that runs when this check fails is no longer started by it.";
        $this->auditAttempt($tool, $gone === true ? 'executed' : 'executed_unverified', $targetClientId, $contentHash, "{$resolved['label']}. {$message}{$taskNote}", $actorLabel);

        return array_filter([
            'error' => $gone === true || $answered ? null : $message.$taskNote,
            'success' => $gone === true,
            'verified_gone' => $gone === true,
            'check_id' => $checkId,
            'check_name' => $this->redactor->redactString($resolved['name']),
            'assigned_tasks' => $taskCount,
            'message' => $message.$taskNote,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * What takes effect for a Tactical alert that reaches the PSA, read through
     * TacticalConfig and mapped to levels as TacticalAlertService does.
     *
     * @return array<string, mixed>
     */
    private function getAlertSettings(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_get_alert_settings';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $minimum = TacticalConfig::alertMinSeverity();
        $ticketMinimum = TacticalConfig::autoTicketMinSeverity();
        $storedMinimum = Setting::getValue('tactical_alert_min_severity');
        $storedAuto = Setting::getValue('tactical_auto_ticket');
        $storedTicketMinimum = Setting::getValue('tactical_auto_ticket_min_severity');

        $this->auditAttempt($tool, 'executed', null, $this->contentHash($tool, null, 'alert-settings', []), 'Read the PSA settings for Tactical alerts.', $actorLabel);

        return [
            'success' => true,
            'minimum_alert_severity' => [
                'value' => self::ALERT_LEVEL_NAMES[$minimum] ?? 'warning',
                'source' => $this->settingSource($storedMinimum, $storedMinimum === $minimum && isset(self::ALERT_LEVEL_NAMES[$minimum])),
            ],
            'auto_ticket' => [
                'value' => TacticalConfig::autoTicket() ? 'on' : 'off',
                'source' => $this->settingSource($storedAuto, $storedAuto !== ''),
            ],
            'auto_ticket_minimum_severity' => [
                'value' => self::ALERT_LEVEL_NAMES[$ticketMinimum] ?? 'error',
                'source' => $this->settingSource($storedTicketMinimum, strtolower(trim((string) $storedTicketMinimum)) === $ticketMinimum),
            ],
            'note' => 'An alert below minimum_alert_severity is dropped before the auto-ticket settings are looked at. auto_ticket_minimum_severity has no effect while auto_ticket is off.',
        ];
    }

    private function settingSource(?string $stored, bool $used): string
    {
        return match (true) {
            $stored === null => 'default (nothing is stored)',
            $used => 'stored',
            default => 'default (the stored value is empty or not a known one)',
        };
    }

    /**
     * The check named by check_id, found in the live list of the named agent or
     * policy, with the target confirmed. A policy's check must name that policy. An
     * agent's check must have no policy and name an agent; that agent's number is not
     * compared, because the PSA does not hold it. Sends nothing but reads.
     *
     * @return array{target?: array<string, mixed>, client_id?: ?int, check?: array<string, mixed>, check_id?: int, name?: string, label?: string, error?: string, status?: string}
     */
    private function resolvedCheck(string $tool, array $arguments, ?int $clientId, string $actorLabel): array
    {
        $checkId = $this->positiveInteger($arguments['check_id'] ?? null);
        if ($checkId === null) {
            return ['error' => 'check_id must be a positive integer.'];
        }

        $target = $this->checkTarget($arguments, $clientId, $tool, $actorLabel);
        if (isset($target['error'])) {
            return ['error' => $target['error']];
        }

        $isPolicy = $target['target_type'] === 'policy';
        if ($isPolicy && ! $this->policyNameConfirmed($arguments, $target['policy_name'])) {
            return ['error' => 'The typed policy name does not match this Tactical automation policy.'];
        }
        if (! $isPolicy && ! $this->targetHostnameConfirmed($arguments, $target['hostname'])) {
            return ['error' => 'The typed hostname does not match this PSA-derived Tactical agent.'];
        }

        try {
            $checks = $this->liveChecks($target);
        } catch (TacticalClientException $e) {
            return ['error' => $this->tacticalFailureMessage($e, 'Tactical check lookup').' No change was sent.', 'status' => 'error'];
        }
        if ($checks === null) {
            return ['error' => "The checks of {$target['label']} did not come back from Tactical as a readable list, so the check could not be verified. No change was sent."];
        }

        if ($checks === []) {
            return ['error' => "Tactical's answer for the checks of {$target['label']} was empty or could not be read, so check id {$checkId} could not be verified. No change was sent."];
        }

        $check = $checks[$checkId] ?? null;
        if ($check === null) {
            return ['error' => "Check id {$checkId} is not in the checks Tactical lists for {$target['label']}. No change was sent."];
        }

        // An agent's list holds its own checks and those its policies give it
        // (agents/models.py get_checks_with_policies). A check has either an agent
        // or a policy; the other one is null.
        $policyId = $this->positiveInteger($check['policy'] ?? null);
        if (! $isPolicy && $policyId !== null) {
            return ['error' => "Refused, and nothing was changed: check id {$checkId} comes from automation policy id {$policyId}, not from this agent. Changing or deleting it would do so on every device that gets it from the policy. If that is what you want, name the policy instead of the agent: policy_id and confirm_policy_name."];
        }
        $proved = $isPolicy
            ? $policyId === $target['target_id']
            : array_key_exists('policy', $check) && $check['policy'] === null && $this->positiveInteger($check['agent'] ?? null) !== null;
        if (! $proved) {
            return ['error' => "Tactical's answer does not show that check id {$checkId} belongs to {$target['label']} itself. No change was sent."];
        }

        $name = $this->checkName($check);

        return [
            'target' => $target,
            'client_id' => $isPolicy ? null : $clientId,
            'check' => $check,
            'check_id' => $checkId,
            'name' => $name,
            'label' => "Tactical check '{$name}' (id {$checkId}) of {$target['label']}",
        ];
    }

    /**
     * The checks of an agent or a policy by id, or null when the answer is not a
     * list in which every row has an id.
     *
     * @param  array<string, mixed>  $target
     * @return array<int, array<string, mixed>>|null
     */
    private function liveChecks(array $target): ?array
    {
        try {
            $rows = $target['target_type'] === 'policy'
                ? $this->client->getPolicyChecks((int) $target['target_id'])
                : $this->client->getAgentChecks((string) $target['target_id']);
        } catch (\TypeError) {
            // TacticalClient::get() declares an array, and a JSON text or number is none.
            return null;
        }
        if (! array_is_list($rows)) {
            return null;
        }

        $checks = [];
        foreach ($rows as $row) {
            $id = is_array($row) ? $this->checkId($row) : null;
            if ($id === null) {
                return null;
            }
            $checks[$id] = $row;
        }

        return $checks;
    }

    /**
     * @param  array<string, mixed>  $target
     * @return array<int, array<string, mixed>>|null
     */
    private function liveChecksOrNull(array $target): ?array
    {
        try {
            return $this->liveChecks($target);
        } catch (TacticalClientException) {
            return null;
        }
    }

    /**
     * TacticalClient::get() also answers [] for a body it cannot decode, so after an
     * empty list the check itself is read: a 404 means gone, its own row means still
     * there. Null means not known.
     *
     * @param  array<int, array<string, mixed>>|null  $checks
     */
    private function checkIsGone(int $checkId, ?array $checks): ?bool
    {
        if ($checks === null || $checks !== []) {
            return $checks === null ? null : ! isset($checks[$checkId]);
        }

        try {
            return $this->checkId($this->client->get("checks/{$checkId}/")) === $checkId ? false : null;
        } catch (TacticalClientException $e) {
            return $e->statusCode() === 404 ? true : null;
        } catch (\TypeError) {
            return null;
        }
    }

    /** An HTTP 4xx other than 408 (timeout): Tactical answered and did not do it. */
    private function refusedByTactical(TacticalClientException $e): bool
    {
        $status = $e->statusCode();

        return $status !== null && $status >= 400 && $status < 500 && $status !== 408;
    }

    /** @param array<string, mixed> $check */
    private function checkName(array $check): string
    {
        foreach (['name', 'readable_desc'] as $key) {
            if (is_string($check[$key] ?? null) && trim($check[$key]) !== '') {
                return trim($check[$key]);
            }
        }

        return '';
    }

    /** @return array{body?: array<string, mixed>, error?: string} */
    private function checkChangeBody(array $arguments): array
    {
        $unsupported = array_diff(array_keys($arguments), self::CHECK_SELECTOR_FIELDS, self::CHECK_EDITABLE_FIELDS);
        if ($unsupported !== []) {
            return ['error' => 'Not accepted by tactical_update_check: '.implode(', ', $unsupported).'. It changes only: '.implode(', ', self::CHECK_EDITABLE_FIELDS).'.'];
        }

        $body = [];
        foreach (array_intersect(self::CHECK_EDITABLE_FIELDS, array_keys($arguments)) as $field) {
            $value = $arguments[$field];
            [$body[$field], $expected] = match ($field) {
                'script_args' => [$this->listOfStrings($value), 'a list of strings'],
                'success_return_codes', 'info_return_codes', 'warning_return_codes' => [$this->returnCodeList($value, $field)['values'] ?? null, 'a list of non-negative integers'],
                'run_interval' => [$this->nonNegativeInteger($value), 'a whole number of seconds, 0 or more'],
                'alert_severity' => [$this->enumValue($value, self::TASK_ALERT_SEVERITIES), 'one of: '.implode(', ', self::TASK_ALERT_SEVERITIES)],
                default => [is_bool($value) ? $value : null, 'a boolean'],
            };
            if ($body[$field] === null) {
                return ['error' => "{$field} must be {$expected}."];
            }
        }

        return $body === []
            ? ['error' => 'At least one of these is required: '.implode(', ', self::CHECK_EDITABLE_FIELDS).'.']
            : ['body' => $body];
    }

    /**
     * Tactical reads a check's own alert_severity only for the types in
     * CHECK_TYPES_WITH_SEVERITY (alerts/models.py, agents/utils.py), and script_args
     * and the return codes only for a script check.
     *
     * @param  array<string, mixed>  $check
     * @param  array<string, mixed>  $body
     */
    private function checkTypeError(array $check, array $body): ?string
    {
        $type = $check['check_type'] ?? null;
        $scriptOnly = array_intersect(['script_args', ...self::CHECK_RETURN_CODE_FIELDS], array_keys($body));
        if ($scriptOnly !== [] && $type !== 'script') {
            return implode(', ', $scriptOnly).' can be changed only on a script check, and Tactical does not show this check as one. Nothing was sent.';
        }
        if (array_key_exists('alert_severity', $body) && ! in_array($type, self::CHECK_TYPES_WITH_SEVERITY, true)) {
            return 'alert_severity has an effect only on a ping, service or event log check, and Tactical does not show this check as one of these. For a script check Tactical takes the severity from the return code, and for a disk, CPU or memory check from the threshold that was passed. Nothing was sent.';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $check
     * @param  array<string, mixed>  $body
     * @return array<int, string>
     */
    private function differingCheckFields(array $check, array $body): array
    {
        return array_keys(array_filter(
            $body,
            fn (mixed $value, string $field): bool => ! array_key_exists($field, $check) || $check[$field] !== $value,
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    /**
     * A check type, interval, severity or alert switch of an unexpected type is shown as
     * 'unknown', never as off or as none, and so is the number of script arguments when they
     * are not a list. A check without a readable name has an empty name.
     *
     * @param  array<string, mixed>  $check
     * @return array<string, mixed>
     */
    private function mapCheckForResponse(array $check): array
    {
        $severity = array_key_exists('alert_severity', $check) ? $check['alert_severity'] : 'unknown';
        $args = $check['script_args'] ?? null;
        $mapped = [
            'check_id' => $this->checkId($check),
            'name' => $this->redactor->redactString($this->checkName($check)),
            'check_type' => is_string($check['check_type'] ?? null) ? $check['check_type'] : 'unknown',
            'run_interval' => is_int($check['run_interval'] ?? null) && $check['run_interval'] >= 0 ? $check['run_interval'] : 'unknown',
            'alert_severity' => $severity === null || in_array($severity, self::TASK_ALERT_SEVERITIES, true) ? $severity : 'unknown',
        ];
        foreach (['email_alert', 'text_alert', 'dashboard_alert'] as $flag) {
            $mapped[$flag] = is_bool($check[$flag] ?? null) ? $check[$flag] : 'unknown';
        }

        return $mapped + ['script_args_count' => is_array($args) && array_is_list($args) ? count($args) : 'unknown'];
    }

    /** @return array<string, mixed> */
    private function createAgentTask(array $arguments, int $clientId, string $actorLabel): array
    {
        $tool = 'tactical_create_agent_task';
        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $asset = $this->resolveAsset($arguments, $clientId);
        $contentHash = $this->contentHash($tool, $clientId, 'agent-task-create', $this->safeTaskHashParams($arguments));
        if (is_array($asset)) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $asset['error'], $actorLabel);

            return ['error' => $asset['error']];
        }
        if ($error = $this->linkedAgentError($asset)) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $error, $actorLabel);

            return ['error' => $error];
        }

        $body = $this->taskBody($arguments, requireCreate: true, nonBody: ['client_id', 'reason', 'asset_id', 'hostname']);
        if (isset($body['error'])) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $body['error'], $actorLabel);

            return ['error' => $body['error']];
        }

        $payload = ['agent' => (string) $asset->tacticalAsset->agent_id] + $body['body'];
        $contentHash = $this->contentHash($tool, $clientId, 'agent-'.$asset->id, $payload);
        if ($this->alreadyExecuted($tool, $clientId, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Duplicate agent task create suppressed; no task create was sent.', $actorLabel);

            return ['success' => true, 'idempotent' => true, 'message' => 'Already created an identical Tactical agent task recently; no task create was sent.'];
        }
        if ($this->cooldownActive($tool, $clientId, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Agent task create cooldown active; no task create was sent.', $actorLabel);

            return ['error' => 'tactical_create_agent_task cooldown active for this client; no task create was sent.'];
        }

        try {
            $result = $this->client->createTask($payload);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical agent task create');
            $this->auditAttempt($tool, 'error', $clientId, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $taskName = (string) ($payload['name'] ?? 'task');
        $this->auditAttempt($tool, 'executed', $clientId, $contentHash, "Created Tactical agent task '{$taskName}' for ".$this->targetHostname($asset).'.', $actorLabel);

        return ['success' => true, 'task_name' => $taskName, 'asset_id' => $asset->id, 'message' => is_scalar($result) ? (string) $result : 'Tactical agent task created.'];
    }

    /** @return array<string, mixed> */
    private function createPolicyTask(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_create_policy_task';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel, allowedUpstreamIdentifierKeys: ['assigned_check']);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $resolvedPolicy = $this->resolvedAutomationPolicy($arguments, $tool, $actorLabel);
        $contentHash = $this->contentHash($tool, null, 'policy-task-create', $this->safeTaskHashParams($arguments));
        if (isset($resolvedPolicy['error'])) {
            return ['error' => $resolvedPolicy['error']];
        }

        $body = $this->taskBody($arguments, requireCreate: true, nonBody: ['reason', 'policy_id'], allowAssignedCheck: true);
        if (isset($body['error'])) {
            $this->auditAttempt($tool, 'rejected', null, $contentHash, $body['error'], $actorLabel);

            return ['error' => $body['error']];
        }

        if (($body['body']['task_type'] ?? null) === 'checkfailure') {
            try {
                $check = $this->policyCheckById((int) $resolvedPolicy['policy_id'], (int) $body['body']['assigned_check']);
            } catch (TacticalClientException $e) {
                $message = $this->tacticalFailureMessage($e, 'Tactical policy check lookup');
                $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

                return ['error' => $message];
            }

            if ($check === null) {
                $message = "Check id {$body['body']['assigned_check']} was not found in Tactical policy {$resolvedPolicy['policy_id']} checks.";
                $this->auditAttempt($tool, 'rejected', null, $contentHash, $message, $actorLabel);

                return ['error' => $message];
            }
        }

        $payload = ['policy' => (int) $resolvedPolicy['policy_id']] + $body['body'];
        $contentHash = $this->contentHash($tool, null, 'policy-'.$resolvedPolicy['policy_id'], $payload);
        if ($this->alreadyExecuted($tool, null, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Duplicate policy task create suppressed; no task create was sent.', $actorLabel);

            return ['success' => true, 'idempotent' => true, 'message' => 'Already created an identical Tactical policy task recently; no task create was sent.'];
        }
        if ($this->cooldownActive($tool, null, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Policy task create cooldown active; no task create was sent.', $actorLabel);

            return ['error' => 'tactical_create_policy_task cooldown active; no task create was sent.'];
        }

        try {
            $result = $this->client->createTask($payload);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical policy task create');
            $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $taskName = (string) ($payload['name'] ?? 'task');
        $this->auditAttempt($tool, 'executed', null, $contentHash, "Created Tactical policy task '{$taskName}' for policy '{$resolvedPolicy['policy_name']}'.", $actorLabel);

        return ['success' => true, 'task_name' => $taskName, 'policy_id' => $resolvedPolicy['policy_id'], 'message' => is_scalar($result) ? (string) $result : 'Tactical policy task created.'];
    }

    /** @return array<string, mixed> */
    private function getTask(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_get_task';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $resolved = $this->resolvedTask($arguments, $tool, $actorLabel);
        if (isset($resolved['error'])) {
            return ['error' => $resolved['error']];
        }

        $contentHash = $this->contentHash($tool, null, 'task-'.$resolved['task_id'], ['detail' => true]);
        try {
            $task = $this->client->getTask((int) $resolved['task_id']);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical task detail');
            $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $this->auditAttempt($tool, 'executed', null, $contentHash, "Read Tactical task '{$resolved['task_name']}' with action payloads redacted.", $actorLabel);

        $response = ['success' => true, 'task' => $this->mapTaskForResponse($task)];
        if ($this->positiveInteger($task['policy'] ?? null) !== null) {
            $response['task_result_note'] = self::POLICY_TASK_RESULT_NOTE;
        }

        return $response;
    }

    /** @return array<string, mixed> */
    private function updateTask(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_update_task';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $body = $this->taskBody($arguments, requireCreate: false, nonBody: ['reason', 'task_id']);
        $taskId = $this->positiveInteger($arguments['task_id'] ?? null);
        $contentHash = $this->contentHash($tool, null, 'task-'.($taskId ?? 'unknown'), $body['body'] ?? $this->safeTaskHashParams($arguments));
        if (isset($body['error'])) {
            $this->auditAttempt($tool, 'rejected', null, $contentHash, $body['error'], $actorLabel);

            return ['error' => $body['error']];
        }

        if (($body['body'] ?? []) === []) {
            $this->auditAttempt($tool, 'rejected', null, $contentHash, 'At least one task field is required.', $actorLabel);

            return ['error' => 'At least one task field is required'];
        }

        $resolved = $this->resolvedTask($arguments, $tool, $actorLabel);
        if (isset($resolved['error'])) {
            return ['error' => $resolved['error']];
        }
        $contentHash = $this->contentHash($tool, null, 'task-'.$resolved['task_id'], $body['body']);

        if ($this->alreadyExecuted($tool, null, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Duplicate task update suppressed; no task update was sent.', $actorLabel);

            return ['success' => true, 'idempotent' => true, 'message' => 'Already updated this Tactical task recently; no task update was sent.'];
        }
        if ($this->cooldownActive($tool, null, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Task update cooldown active; no task update was sent.', $actorLabel);

            return ['error' => 'tactical_update_task cooldown active; no task update was sent.'];
        }

        try {
            $result = $this->client->updateTask((int) $resolved['task_id'], $body['body']);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical task update');
            $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $this->auditAttempt($tool, 'executed', null, $contentHash, "Updated Tactical task '{$resolved['task_name']}'.", $actorLabel);

        return ['success' => true, 'task_id' => $resolved['task_id'], 'task_name' => $resolved['task_name'], 'message' => is_scalar($result) ? (string) $result : 'Tactical task updated.'];
    }

    /** @return array<string, mixed> */
    private function deleteTask(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_delete_task';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $resolved = $this->resolvedTask($arguments, $tool, $actorLabel);
        if (isset($resolved['error'])) {
            return ['error' => $resolved['error']];
        }

        $contentHash = $this->contentHash($tool, null, 'task-'.$resolved['task_id'], ['delete' => true]);
        if (! $this->taskNameConfirmed($arguments, (string) $resolved['task_name'])) {
            $this->auditAttempt($tool, 'rejected', null, $contentHash, 'The typed task name does not match this Tactical task.', $actorLabel);

            return ['error' => 'The typed task name does not match this Tactical task.'];
        }

        if ($this->alreadyExecuted($tool, null, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Duplicate task delete suppressed; no task delete was sent.', $actorLabel);

            return ['success' => true, 'idempotent' => true, 'message' => 'Already deleted this Tactical task recently; no task delete was sent.'];
        }
        if ($this->cooldownActive($tool, null, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Task delete cooldown active; no task delete was sent.', $actorLabel);

            return ['error' => 'tactical_delete_task cooldown active; no task delete was sent.'];
        }

        try {
            $result = $this->client->deleteTask((int) $resolved['task_id']);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical task delete');
            $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $this->auditAttempt($tool, 'executed', null, $contentHash, "Deleted Tactical task '{$resolved['task_name']}'.", $actorLabel);

        return ['success' => true, 'task_id' => $resolved['task_id'], 'task_name' => $resolved['task_name'], 'message' => is_scalar($result) ? (string) $result : 'Tactical task deleted.'];
    }

    /** @return array<string, mixed> */
    private function runAgentTask(array $arguments, int $clientId, string $actorLabel): array
    {
        $tool = 'tactical_run_agent_task';
        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $agent = $this->resolvedAgentTask($arguments, $clientId, $tool, $actorLabel);
        if (isset($agent['error'])) {
            return ['error' => $agent['error']];
        }

        /** @var Asset $asset */
        $asset = $agent['asset'];
        $task = $agent['task'];
        $contentHash = $this->contentHash($tool, $clientId, 'agent-'.$asset->id.'-task-'.$agent['task_id'], ['run' => true]);
        if (! $this->hostnameConfirmed($arguments, $asset)) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, 'The typed hostname does not match this device.', $actorLabel);

            return ['error' => 'The typed hostname does not match this device.'];
        }
        if (! $this->taskNameConfirmed($arguments, (string) ($task['name'] ?? $agent['task_id']))) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, 'The typed task name does not match this Tactical task.', $actorLabel);

            return ['error' => 'The typed task name does not match this Tactical task.'];
        }

        if ($this->alreadyExecuted($tool, $clientId, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Duplicate agent task run suppressed; no task run was sent.', $actorLabel);

            return ['success' => true, 'idempotent' => true, 'message' => 'Already ran this Tactical agent task recently; no task run was sent.'];
        }
        if ($this->cooldownActive($tool, $clientId, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Agent task run cooldown active; no task run was sent.', $actorLabel);

            return ['error' => 'tactical_run_agent_task cooldown active for this client; no task run was sent.'];
        }

        try {
            $result = $this->client->runTask((int) $agent['task_id'], (string) $asset->tacticalAsset->agent_id);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical agent task run');
            $this->auditAttempt($tool, 'error', $clientId, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $taskName = (string) ($task['name'] ?? $agent['task_id']);
        $this->auditAttempt($tool, 'executed', $clientId, $contentHash, "Ran Tactical agent task '{$taskName}' on ".$this->targetHostname($asset).'.', $actorLabel);

        return ['success' => true, 'task_id' => $agent['task_id'], 'task_name' => $taskName, 'asset_id' => $asset->id, 'message' => is_scalar($result) ? (string) $result : 'Tactical agent task run requested.'];
    }

    /** @return array<string, mixed> */
    private function runPolicyTaskOnAgent(array $arguments, int $clientId, string $actorLabel): array
    {
        $tool = 'tactical_run_policy_task_on_agent';
        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $asset = $this->resolveAsset($arguments, $clientId);
        if (is_array($asset)) {
            $this->auditAttempt($tool, 'rejected', $clientId, $this->contentHash($tool, $clientId, 'policy-task-agent', $arguments), $asset['error'], $actorLabel);

            return ['error' => $asset['error']];
        }
        if ($error = $this->linkedAgentError($asset)) {
            $this->auditAttempt($tool, 'rejected', $clientId, $this->contentHash($tool, $clientId, 'policy-task-agent', $arguments), $error, $actorLabel);

            return ['error' => $error];
        }

        $resolved = $this->resolvedPolicyTask($arguments, $tool, $actorLabel, $clientId);
        if (isset($resolved['error'])) {
            return ['error' => $resolved['error']];
        }

        $contentHash = $this->contentHash($tool, $clientId, 'policy-'.$resolved['policy_id'].'-task-'.$resolved['task_id'].'-agent-'.$asset->id, ['run' => true]);
        if (! $this->hostnameConfirmed($arguments, $asset)) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, 'The typed hostname does not match this device.', $actorLabel);

            return ['error' => 'The typed hostname does not match this device.'];
        }
        if (! $this->taskNameConfirmed($arguments, (string) $resolved['task_name'])) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, 'The typed task name does not match this Tactical policy task.', $actorLabel);

            return ['error' => 'The typed task name does not match this Tactical policy task.'];
        }

        if ($this->alreadyExecuted($tool, $clientId, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Duplicate policy task single-agent run suppressed; no task run was sent.', $actorLabel);

            return ['success' => true, 'idempotent' => true, 'message' => 'Already ran this Tactical policy task on that agent recently; no task run was sent.'];
        }
        if ($this->cooldownActive($tool, $clientId, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Policy task single-agent run cooldown active; no task run was sent.', $actorLabel);

            return ['error' => 'tactical_run_policy_task_on_agent cooldown active for this client; no task run was sent.'];
        }

        try {
            $result = $this->client->runTask((int) $resolved['task_id'], (string) $asset->tacticalAsset->agent_id);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical policy task single-agent run');
            $this->auditAttempt($tool, 'error', $clientId, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $this->auditAttempt($tool, 'executed', $clientId, $contentHash, "Ran Tactical policy task '{$resolved['task_name']}' on ".$this->targetHostname($asset).'.', $actorLabel);

        return ['success' => true, 'policy_id' => $resolved['policy_id'], 'task_id' => $resolved['task_id'], 'task_name' => $resolved['task_name'], 'asset_id' => $asset->id, 'message' => is_scalar($result) ? (string) $result : 'Tactical policy task run requested for one agent.'];
    }

    /** @return array<string, mixed> */
    private function runPolicyTaskAll(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_run_policy_task_all';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        return $this->executePolicyTaskRunAll($tool, $arguments, null, $actorLabel);
    }

    /** @return array<string, mixed> */
    private function stagePolicyTaskRunAll(array $arguments, int $clientId, string $actorLabel, ?string $tokenLabel = null): array
    {
        $tool = 'tactical_stage_run_policy_task_all';
        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $client = Client::find($clientId);
        if (! $client) {
            $this->auditAttempt($tool, 'rejected', $clientId, $this->contentHash($tool, $clientId, 'policy-task-run-all', $arguments), 'Client not found.', $actorLabel);

            return ['error' => 'Client not found'];
        }

        $ticket = $this->ticketForClient($arguments['ticket_id'] ?? null, $clientId);
        if (is_array($ticket)) {
            $this->auditAttempt($tool, 'rejected', $clientId, $this->contentHash($tool, $clientId, 'policy-task-run-all', $arguments), $ticket['error'], $actorLabel);

            return ['error' => $ticket['error']];
        }

        $resolved = $this->resolvedPolicyTask($arguments, $tool, $actorLabel, $clientId);
        if (isset($resolved['error'])) {
            return ['error' => $resolved['error']];
        }

        $contentHash = $this->contentHash($tool, $clientId, 'policy-'.$resolved['policy_id'].'-task-'.$resolved['task_id'], ['run_all' => true]);
        if ($error = $this->policyTaskRunAllConfirmationError($arguments, $resolved)) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $error, $actorLabel);

            return ['error' => $error];
        }

        // The audit log is IMMUTABLE and stays authoritative ONLY for "was this exact
        // content already executed" (bd psa-k4s0 Root B). approveStagedRun's dispatch
        // calls executePolicyTaskRunAll with $directTool (not $run->action_type), so its
        // 'executed' audit rows are logged under the DIRECT tool name — reusing this same
        // $contentHash verbatim (see executePolicyTaskRunAll: `$run?->content_hash ?? ...`).
        // The lookup here must query the DIRECT name to ever find that row.
        if ($this->alreadyExecuted(self::STAGED_TO_DIRECT[$tool], $clientId, $contentHash)) {
            return [
                'success' => true,
                'idempotent' => true,
                'ticket_id' => $ticket->id,
                'ticket_display_id' => $ticket->display_id,
                'run_id' => $this->executedRunId(self::STAGED_TO_DIRECT[$tool], $clientId, $contentHash),
                'message' => 'Already executed identical action recently; no new proposal was staged.',
            ];
        }

        // "Still awaiting approval" is decided by the LIVE runs table ONLY, never the
        // audit log — a stale 'awaiting_approval' audit row survives an operator deny by
        // design and can never be used to infer that a run is still live (bd psa-k4s0
        // Root B). Checked before the cooldown so a legitimate identical re-send is
        // reported idempotent rather than refused as a cooldown hit.
        $liveAwaitingRun = $this->liveAwaitingRun($ticket->id, $tool, $contentHash);
        if ($liveAwaitingRun !== null) {
            return [
                'success' => true,
                'idempotent' => true,
                'ticket_id' => $ticket->id,
                'ticket_display_id' => $ticket->display_id,
                'run_id' => $liveAwaitingRun->id,
                'message' => 'Already staged; awaiting approval.',
            ];
        }
        if ($this->cooldownActive($tool, $clientId, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Policy task all-agents run proposal cooldown active.', $actorLabel);

            return ['error' => 'tactical_stage_run_policy_task_all cooldown active for this client; no proposal was staged.'];
        }

        $proposedContent = "Stage Tactical policy task '{$resolved['task_name']}' to run on ALL affected agents under policy '{$resolved['policy_name']}'.\nReason: ".$guard['reason'];
        $meta = [
            ...DraftedByToken::meta($actorLabel, $tokenLabel),
            'reasons' => [$guard['reason']],
            'direct_tool' => self::STAGED_TO_DIRECT[$tool],
            'redacted_params' => [
                'policy_id' => $resolved['policy_id'],
                'policy_name' => $resolved['policy_name'],
                'task_id' => $resolved['task_id'],
                'task_name' => $resolved['task_name'],
                'impact' => 'all affected agents under policy',
            ],
            'encrypted_payload' => Crypt::encryptString(json_encode([
                'direct_tool' => self::STAGED_TO_DIRECT[$tool],
                'client_id' => $clientId,
                'ticket_id' => $ticket->id,
                'arguments' => [
                    'policy_id' => $resolved['policy_id'],
                    'task_id' => $resolved['task_id'],
                    'confirm_policy_name' => $resolved['policy_name'],
                    'confirm_task_name' => $resolved['task_name'],
                    'confirm_run_all' => self::TASK_RUN_ALL_CONFIRMATION,
                    'reason' => $guard['reason'],
                ],
            ], JSON_THROW_ON_ERROR)),
        ];

        // Keyed on the DB's own idempotency invariant (technician_runs_idempotency:
        // ticket_id + action_type + content_hash is UNIQUE) — see liveAwaitingRun() above
        // for why "still awaiting" is never inferred from the audit log. firstOrCreate
        // (rather than a bare create()) closes the TOCTOU gap against that check and
        // revives a no-longer-live row (denied, etc.) instead of colliding with it.
        $run = TechnicianRun::firstOrCreate(
            [
                'ticket_id' => $ticket->id,
                'action_type' => $tool,
                'content_hash' => $contentHash,
            ],
            [
                'client_id' => $clientId,
                'state' => TechnicianRunState::AwaitingApproval,
                'proposed_content' => $proposedContent,
                'proposed_meta' => $meta,
                'confidence' => null,
                'tokens_used' => 0,
            ],
        );

        if (! $run->wasRecentlyCreated && $run->state !== TechnicianRunState::AwaitingApproval) {
            $run->update([
                'state' => TechnicianRunState::AwaitingApproval->value,
                'proposed_content' => $proposedContent,
                'proposed_meta' => $meta,
                'confidence' => null,
                'tokens_used' => 0,
            ]);
        } elseif (! $run->wasRecentlyCreated) {
            return [
                'success' => true,
                'idempotent' => true,
                'ticket_id' => $ticket->id,
                'ticket_display_id' => $ticket->display_id,
                'run_id' => $run->id,
                'message' => 'Already staged; awaiting approval.',
            ];
        }

        $this->auditAttempt($tool, 'awaiting_approval', $clientId, $contentHash, "MCP staged Tactical policy task '{$resolved['task_name']}' for all affected agents under '{$resolved['policy_name']}'.", $actorLabel, $run->id);

        return [
            'success' => true,
            'ticket_id' => $ticket->id,
            'ticket_display_id' => $ticket->display_id,
            'run_id' => $run->id,
            'message' => 'Staged for cockpit approval.',
        ];
    }

    /** @return array<string, mixed> */
    private function provisionAlertTicketing(array $arguments, string $actorLabel): array
    {
        $tool = 'tactical_provision_alert_ticketing';
        $guard = $this->baseGuard($tool, $arguments, null, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $contentHash = $this->contentHash($tool, null, 'alert-ticketing', ['provision' => true]);
        if ($this->alreadyExecuted($tool, null, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Duplicate Tactical alert-ticketing provisioning suppressed before upstream call.', $actorLabel);

            return [
                'success' => true,
                'idempotent' => true,
                'message' => 'Already provisioned Tactical alert ticketing recently; no upstream call was made.',
            ];
        }
        if ($this->cooldownActive($tool, null, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', null, $contentHash, 'Alert-ticketing provisioning cooldown active; upstream call refused.', $actorLabel);

            return ['error' => 'tactical_provision_alert_ticketing cooldown active; no upstream call was made.'];
        }

        try {
            $result = $this->provisioning->provision(TechnicianConfig::requiredAiActorUserId());
        } catch (\Throwable $e) {
            $message = str_contains($e->getMessage(), 'AI actor')
                ? $e->getMessage()
                : 'Tactical alert-ticketing provisioning failed.';
            $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $success = (bool) ($result['success'] ?? false);
        $summary = (string) ($result['message'] ?? ($success ? 'Tactical alert ticketing provisioned.' : 'Tactical alert ticketing provisioning failed.'));
        $this->auditAttempt($tool, $success ? 'executed' : 'error', null, $contentHash, $summary, $actorLabel);

        return $success ? $result : ['error' => $summary, 'success' => false];
    }

    /** @return array<string, mixed> */
    private function createPatchPolicy(array $arguments, int $clientId, string $actorLabel): array
    {
        $tool = 'tactical_create_patch_policy';
        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $policyId = $this->positiveInteger($arguments['policy_id'] ?? null);
        $body = $this->patchPolicyBody($arguments, includePolicy: true);
        $contentHash = $this->contentHash($tool, $clientId, 'patch-policy', ['policy_id' => $policyId, 'body' => $body['body'] ?? []]);

        if ($policyId === null) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, 'policy_id is required.', $actorLabel);

            return ['error' => 'policy_id is required'];
        }
        if (isset($body['error'])) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $body['error'], $actorLabel);

            return ['error' => $body['error']];
        }

        try {
            $policy = $this->policyById($policyId);
            if ($policy === null) {
                $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, "Policy id {$policyId} was not found in Tactical getPolicies; no patch policy was created.", $actorLabel);

                return ['error' => "Policy id {$policyId} was not found in Tactical getPolicies; no patch policy was created."];
            }
            if ($this->patchPolicyIdFromPolicy($policy) !== null) {
                $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, 'Policy already has a patch policy; use tactical_update_patch_policy.', $actorLabel);

                return ['error' => 'Policy already has a patch policy; use tactical_update_patch_policy'];
            }

            $payload = ['policy' => $policyId] + ($body['body'] ?? []);
            if ($this->alreadyExecuted($tool, $clientId, $contentHash)) {
                $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Duplicate patch-policy create suppressed; no patch-policy create was sent.', $actorLabel);

                return ['success' => true, 'idempotent' => true, 'message' => 'Already created an identical patch policy recently; no patch-policy create was sent.'];
            }
            if ($this->cooldownActive($tool, $clientId, self::COOLDOWNS[$tool])) {
                $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Patch-policy create cooldown active; no patch-policy create was sent.', $actorLabel);

                return ['error' => 'tactical_create_patch_policy cooldown active for this client; no patch-policy create was sent.'];
            }

            $this->client->createPatchPolicy($payload);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical patch-policy create');
            $this->auditAttempt($tool, 'error', $clientId, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $this->auditAttempt($tool, 'executed', $clientId, $contentHash, "Created Tactical patch policy for policy id {$policyId}.", $actorLabel);

        return ['success' => true, 'policy_id' => $policyId, 'message' => 'Tactical patch policy created.'];
    }

    /** @return array<string, mixed> */
    private function updatePatchPolicy(array $arguments, int $clientId, string $actorLabel): array
    {
        $tool = 'tactical_update_patch_policy';
        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $resolved = $this->resolvedPatchPolicy($arguments, $clientId, $tool, $actorLabel);
        if (isset($resolved['error'])) {
            return ['error' => $resolved['error']];
        }

        $body = $this->patchPolicyBody($arguments, includePolicy: false);
        $contentHash = $this->contentHash($tool, $clientId, 'patch-policy-'.$resolved['patch_policy_id'], $body['body'] ?? []);
        if (isset($body['error'])) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $body['error'], $actorLabel);

            return ['error' => $body['error']];
        }
        if (($body['body'] ?? []) === []) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, 'At least one patch policy field is required.', $actorLabel);

            return ['error' => 'At least one patch policy field is required'];
        }
        if ($this->alreadyExecuted($tool, $clientId, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Duplicate patch-policy update suppressed; no patch-policy update was sent.', $actorLabel);

            return ['success' => true, 'idempotent' => true, 'message' => 'Already updated this patch policy recently; no patch-policy update was sent.'];
        }
        if ($this->cooldownActive($tool, $clientId, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Patch-policy update cooldown active; no patch-policy update was sent.', $actorLabel);

            return ['error' => 'tactical_update_patch_policy cooldown active for this client; no patch-policy update was sent.'];
        }

        try {
            $this->client->updatePatchPolicy((int) $resolved['patch_policy_id'], $body['body']);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical patch-policy update');
            $this->auditAttempt($tool, 'error', $clientId, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $this->auditAttempt($tool, 'executed', $clientId, $contentHash, "Updated Tactical patch policy id {$resolved['patch_policy_id']} for policy {$resolved['policy_name']}.", $actorLabel);

        return ['success' => true, 'patch_policy_id' => $resolved['patch_policy_id'], 'message' => 'Tactical patch policy updated.'];
    }

    /** @return array<string, mixed> */
    private function deletePatchPolicy(array $arguments, int $clientId, string $actorLabel): array
    {
        $tool = 'tactical_delete_patch_policy';
        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $resolved = $this->resolvedPatchPolicy($arguments, $clientId, $tool, $actorLabel);
        if (isset($resolved['error'])) {
            return ['error' => $resolved['error']];
        }

        $typed = trim((string) ($arguments['confirm_policy_name'] ?? ''));
        if (strcasecmp($typed, (string) $resolved['policy_name']) !== 0) {
            $contentHash = $this->contentHash($tool, $clientId, 'patch-policy-'.$resolved['patch_policy_id'], ['policy_id' => $resolved['policy_id']]);
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, 'The typed policy name does not match this Tactical automation policy.', $actorLabel);

            return ['error' => 'The typed policy name does not match this Tactical automation policy.'];
        }

        $contentHash = $this->contentHash($tool, $clientId, 'patch-policy-'.$resolved['patch_policy_id'], ['policy_id' => $resolved['policy_id']]);
        if ($this->alreadyExecuted($tool, $clientId, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Duplicate patch-policy delete suppressed; no patch-policy delete was sent.', $actorLabel);

            return ['success' => true, 'idempotent' => true, 'message' => 'Already deleted this patch policy recently; no patch-policy delete was sent.'];
        }
        if ($this->cooldownActive($tool, $clientId, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Patch-policy delete cooldown active; no patch-policy delete was sent.', $actorLabel);

            return ['error' => 'tactical_delete_patch_policy cooldown active for this client; no patch-policy delete was sent.'];
        }

        try {
            $this->client->deletePatchPolicy((int) $resolved['patch_policy_id']);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical patch-policy delete');
            $this->auditAttempt($tool, 'error', $clientId, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $this->auditAttempt($tool, 'executed', $clientId, $contentHash, "Deleted Tactical patch policy id {$resolved['patch_policy_id']} for policy {$resolved['policy_name']}.", $actorLabel);

        return ['success' => true, 'patch_policy_id' => $resolved['patch_policy_id'], 'message' => 'Tactical patch policy deleted.'];
    }

    /** @return array<string, mixed> */
    private function resetPatchPolicies(array $arguments, int $clientId, string $actorLabel): array
    {
        $tool = 'tactical_reset_patch_policies';
        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $client = Client::find($clientId);
        if (! $client) {
            $this->auditAttempt($tool, 'rejected', $clientId, $this->contentHash($tool, $clientId, 'patch-reset', $arguments), 'Client not found.', $actorLabel);

            return ['error' => 'Client not found'];
        }

        $typed = trim((string) ($arguments['confirm_client_name'] ?? ''));
        if (strcasecmp($typed, (string) $client->name) !== 0) {
            $this->auditAttempt($tool, 'rejected', $clientId, $this->contentHash($tool, $clientId, 'patch-reset', $arguments), 'The typed client name does not match this client.', $actorLabel);

            return ['error' => 'The typed client name does not match this client. Type the client name to confirm this bulk reset.'];
        }

        return $this->executePatchPolicyReset($tool, $arguments, $client, $actorLabel);
    }

    /** @return array<string, mixed> */
    private function stagePatchPolicyReset(array $arguments, int $clientId, string $actorLabel, ?string $tokenLabel = null): array
    {
        $tool = 'tactical_stage_reset_patch_policies';
        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $client = Client::find($clientId);
        if (! $client) {
            $this->auditAttempt($tool, 'rejected', $clientId, $this->contentHash($tool, $clientId, 'patch-reset', $arguments), 'Client not found.', $actorLabel);

            return ['error' => 'Client not found'];
        }

        $ticket = $this->ticketForClient($arguments['ticket_id'] ?? null, $clientId);
        if (is_array($ticket)) {
            $this->auditAttempt($tool, 'rejected', $clientId, $this->contentHash($tool, $clientId, 'patch-reset', $arguments), $ticket['error'], $actorLabel);

            return ['error' => $ticket['error']];
        }

        $scope = $this->patchResetScope($arguments, $client);
        $contentHash = $this->contentHash($tool, $clientId, 'patch-reset', ['scope' => $scope['body'] ?? null]);
        if (isset($scope['error'])) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $scope['error'], $actorLabel);

            return ['error' => $scope['error']];
        }
        // The audit log is IMMUTABLE and stays authoritative ONLY for "was this exact
        // content already executed" (bd psa-k4s0 Root B).
        if ($this->alreadyExecuted($tool, $clientId, $contentHash)) {
            return [
                'success' => true,
                'idempotent' => true,
                'ticket_id' => $ticket->id,
                'ticket_display_id' => $ticket->display_id,
                'run_id' => $this->executedRunId($tool, $clientId, $contentHash),
                'message' => 'Already executed identical action recently; no new proposal was staged.',
            ];
        }

        // "Still awaiting approval" is decided by the LIVE runs table ONLY, never the
        // audit log — a stale 'awaiting_approval' audit row survives an operator deny by
        // design and can never be used to infer that a run is still live (bd psa-k4s0
        // Root B). Checked before the cooldown so a legitimate identical re-send is
        // reported idempotent rather than refused as a cooldown hit.
        $liveAwaitingRun = $this->liveAwaitingRun($ticket->id, $tool, $contentHash);
        if ($liveAwaitingRun !== null) {
            return [
                'success' => true,
                'idempotent' => true,
                'ticket_id' => $ticket->id,
                'ticket_display_id' => $ticket->display_id,
                'run_id' => $liveAwaitingRun->id,
                'message' => 'Already staged; awaiting approval.',
            ];
        }
        if ($this->cooldownActive($tool, $clientId, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Patch-policy reset proposal cooldown active.', $actorLabel);

            return ['error' => 'tactical_stage_reset_patch_policies cooldown active for this client; no proposal was staged.'];
        }

        $proposedContent = 'Stage bulk reset Tactical patch policies for '.$scope['label'].".\nReason: ".$guard['reason'];
        $meta = [
            ...DraftedByToken::meta($actorLabel, $tokenLabel),
            'reasons' => [$guard['reason']],
            'direct_tool' => self::STAGED_TO_DIRECT[$tool],
            'redacted_params' => ['scope' => $scope['label']],
            'encrypted_payload' => Crypt::encryptString(json_encode([
                'direct_tool' => self::STAGED_TO_DIRECT[$tool],
                'client_id' => $clientId,
                'ticket_id' => $ticket->id,
                'arguments' => [
                    'scope' => $scope['scope'],
                    'reason' => $guard['reason'],
                ],
            ], JSON_THROW_ON_ERROR)),
        ];

        // Keyed on the DB's own idempotency invariant (technician_runs_idempotency:
        // ticket_id + action_type + content_hash is UNIQUE) — see liveAwaitingRun() above
        // for why "still awaiting" is never inferred from the audit log. firstOrCreate
        // (rather than a bare create()) closes the TOCTOU gap against that check and
        // revives a no-longer-live row (denied, etc.) instead of colliding with it.
        $run = TechnicianRun::firstOrCreate(
            [
                'ticket_id' => $ticket->id,
                'action_type' => $tool,
                'content_hash' => $contentHash,
            ],
            [
                'client_id' => $clientId,
                'state' => TechnicianRunState::AwaitingApproval,
                'proposed_content' => $proposedContent,
                'proposed_meta' => $meta,
                'confidence' => null,
                'tokens_used' => 0,
            ],
        );

        if (! $run->wasRecentlyCreated && $run->state !== TechnicianRunState::AwaitingApproval) {
            $run->update([
                'state' => TechnicianRunState::AwaitingApproval->value,
                'proposed_content' => $proposedContent,
                'proposed_meta' => $meta,
                'confidence' => null,
                'tokens_used' => 0,
            ]);
        } elseif (! $run->wasRecentlyCreated) {
            return [
                'success' => true,
                'idempotent' => true,
                'ticket_id' => $ticket->id,
                'ticket_display_id' => $ticket->display_id,
                'run_id' => $run->id,
                'message' => 'Already staged; awaiting approval.',
            ];
        }

        $this->auditAttempt($tool, 'awaiting_approval', $clientId, $contentHash, 'MCP staged Tactical patch-policy reset for '.$scope['label'].'.', $actorLabel, $run->id);

        return [
            'success' => true,
            'ticket_id' => $ticket->id,
            'ticket_display_id' => $ticket->display_id,
            'run_id' => $run->id,
            'message' => 'Staged for cockpit approval.',
        ];
    }

    /**
     * Window, in hours, within which a Tactical-reported sighting of the agent
     * refuses the removal. "Deactivated in the PSA" is a PSA fact and is not
     * evidence that the machine is off; upstream this call UNINSTALLS the agent
     * from whatever machine is still listening on NATS.
     */
    private const AGENT_REMOVAL_QUIET_HOURS = 24;

    /**
     * The immediate lane for tactical_remove_agent, which deliberately does not
     * exist. Reaching it means a token holds the bare (`:immediate`) grant and
     * called without staged=true; the answer is a refusal that names the grant
     * that works, never an upstream call.
     *
     * @return array<string, mixed>
     */
    private function immediateAgentRemovalRefused(array $arguments, ?int $clientId, string $actorLabel): array
    {
        $message = 'tactical_remove_agent is staged-only: it always requires cockpit approval. '
            .'Re-grant it as `tactical_remove_agent:staged` (or call `tactical_stage_remove_agent`) and pass a ticket_id. No upstream call was made.';
        $this->auditAttempt('tactical_remove_agent', 'rejected', $clientId, $this->contentHash('tactical_remove_agent', $clientId, 'immediate-refused', $arguments), $message, $actorLabel);

        return ['error' => $message];
    }

    /**
     * Stage a Tactical agent removal for cockpit approval. There is no immediate
     * lane: see the STAGED_TO_DIRECT note.
     *
     * @return array<string, mixed>
     */
    private function stageAgentRemoval(array $arguments, int $clientId, string $actorLabel, ?string $tokenLabel = null): array
    {
        $tool = 'tactical_stage_remove_agent';
        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $ticket = $this->ticketForClient(
            $arguments['ticket_id'] ?? null,
            $clientId,
            'ticket_id is required for a staged Tactical agent removal',
        );
        if (is_array($ticket)) {
            $this->auditAttempt($tool, 'rejected', $clientId, $this->contentHash($tool, $clientId, 'agent-removal', $arguments), $ticket['error'], $actorLabel);

            return ['error' => $ticket['error']];
        }

        $target = $this->agentRemovalTarget($arguments, $clientId);
        $contentHash = $this->contentHash($tool, $clientId, 'agent-removal-'.($target['agent_id'] ?? 'unresolved'), [
            'asset_id' => $target['asset_id'] ?? null,
        ]);
        if (isset($target['error'])) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $target['error'], $actorLabel);

            return ['error' => $target['error']];
        }

        if ($this->alreadyExecuted('tactical_remove_agent', $clientId, $contentHash)) {
            return [
                'success' => true,
                'idempotent' => true,
                'ticket_id' => $ticket->id,
                'ticket_display_id' => $ticket->display_id,
                'run_id' => $this->executedRunId('tactical_remove_agent', $clientId, $contentHash),
                'message' => 'This Tactical agent removal already executed recently; no new proposal was staged.',
            ];
        }

        // "Still awaiting approval" comes from the LIVE runs table only, never
        // from the immutable audit log — a stale awaiting_approval row survives
        // an operator deny by design (bd psa-k4s0 Root B).
        $liveAwaitingRun = $this->liveAwaitingRun($ticket->id, $tool, $contentHash);
        if ($liveAwaitingRun !== null) {
            return [
                'success' => true,
                'idempotent' => true,
                'ticket_id' => $ticket->id,
                'ticket_display_id' => $ticket->display_id,
                'run_id' => $liveAwaitingRun->id,
                'message' => 'Already staged; awaiting approval.',
            ];
        }
        if ($this->cooldownActive($tool, $clientId, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Tactical agent removal proposal cooldown active.', $actorLabel);

            return ['error' => 'tactical_remove_agent cooldown active for this client; no proposal was staged.'];
        }

        $proposedContent = "Remove the Tactical agent for '{$target['hostname']}' (PSA asset #{$target['asset_id']}).\n"
            ."Upstream this UNINSTALLS the RMM agent from the machine and cannot be undone; re-enrolment mints a new agent id.\n"
            ."Last seen per Tactical: {$target['last_seen_label']}.\n"
            .'Reason: '.$guard['reason'];
        $meta = [
            ...DraftedByToken::meta($actorLabel, $tokenLabel),
            'reasons' => [$guard['reason']],
            'direct_tool' => self::STAGED_TO_DIRECT[$tool],
            'redacted_params' => [
                'hostname' => $target['hostname'],
                'asset_id' => $target['asset_id'],
                'last_seen' => $target['last_seen_label'],
            ],
            'encrypted_payload' => Crypt::encryptString(json_encode([
                'direct_tool' => self::STAGED_TO_DIRECT[$tool],
                'client_id' => $clientId,
                'ticket_id' => $ticket->id,
                'arguments' => [
                    // The ASSET is carried, never the upstream agent id: the
                    // approval path re-resolves and re-checks every precondition
                    // against live state, because the machine can come back
                    // between staging and approval.
                    'asset_id' => $target['asset_id'],
                    'confirm_hostname' => $target['hostname'],
                    'reason' => $guard['reason'],
                ],
            ], JSON_THROW_ON_ERROR)),
        ];

        $run = TechnicianRun::firstOrCreate(
            [
                'ticket_id' => $ticket->id,
                'action_type' => $tool,
                'content_hash' => $contentHash,
            ],
            [
                'client_id' => $clientId,
                'state' => TechnicianRunState::AwaitingApproval,
                'proposed_content' => $proposedContent,
                'proposed_meta' => $meta,
                'confidence' => null,
                'tokens_used' => 0,
            ],
        );

        if (! $run->wasRecentlyCreated && $run->state !== TechnicianRunState::AwaitingApproval) {
            $run->update([
                'state' => TechnicianRunState::AwaitingApproval->value,
                'proposed_content' => $proposedContent,
                'proposed_meta' => $meta,
                'confidence' => null,
                'tokens_used' => 0,
            ]);
        } elseif (! $run->wasRecentlyCreated) {
            return [
                'success' => true,
                'idempotent' => true,
                'ticket_id' => $ticket->id,
                'ticket_display_id' => $ticket->display_id,
                'run_id' => $run->id,
                'message' => 'Already staged; awaiting approval.',
            ];
        }

        $this->auditAttempt($tool, 'awaiting_approval', $clientId, $contentHash, "MCP staged Tactical agent removal for '{$target['hostname']}'.", $actorLabel, $run->id);

        return [
            'success' => true,
            'ticket_id' => $ticket->id,
            'ticket_display_id' => $ticket->display_id,
            'run_id' => $run->id,
            'hostname' => $target['hostname'],
            'message' => 'Staged for cockpit approval.',
        ];
    }

    /**
     * Execute an approved Tactical agent removal. Only reachable through
     * approveStagedRun(); `tactical_remove_agent_execute` is not a tool.
     *
     * @return array<string, mixed>
     */
    private function executeAgentRemoval(
        array $arguments,
        int $clientId,
        string $actorLabel,
        ?TechnicianRun $run = null,
        ?int $approverId = null,
    ): array {
        $tool = 'tactical_remove_agent';

        // Every precondition is re-measured here against LIVE state. The staged
        // proposal proves what was true when it was drafted, not what is true
        // when a human clicks approve: the asset can be reactivated and the
        // machine can come back online in that window.
        $target = $this->agentRemovalTarget($arguments, $clientId);
        $contentHash = $run?->content_hash ?? $this->contentHash('tactical_stage_remove_agent', $clientId, 'agent-removal-'.($target['agent_id'] ?? 'unresolved'), [
            'asset_id' => $target['asset_id'] ?? null,
        ]);
        if (isset($target['error'])) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $target['error'], $actorLabel, $run?->id, $approverId);

            return ['error' => $target['error']];
        }

        if ($this->alreadyExecuted($tool, $clientId, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Duplicate Tactical agent removal suppressed; no agent removal was sent.', $actorLabel, $run?->id, $approverId);

            return ['success' => true, 'idempotent' => true, 'message' => 'Already removed this Tactical agent recently; no agent removal was sent.'];
        }

        try {
            $raw = $this->client->deleteAgent($target['agent_id']);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical agent removal');
            $this->auditAttempt($tool, 'error', $clientId, $contentHash, $message, $actorLabel, $run?->id, $approverId);

            return ['error' => $message];
        }

        // The DELETE response is a plain sentence with no structured status, so
        // it is not evidence. A 404 on the per-agent read is the only proof.
        $verified = $this->agentRemovalVerified($target['agent_id']);

        if ($verified === true) {
            // The TacticalAsset row is "what Tactical last told us about this
            // agent_id". With the agent proved gone upstream, the row's subject
            // no longer exists, and the schema has NO "confirmed gone" state to
            // move it to — TacticalDeviceSyncService would sweep it to 'offline',
            // which is exactly the reading #842 forbids ("absent from the payload
            // is UNKNOWN"). Removing the row is the only honest representation,
            // and it is taken ONLY on the verified branch. The linked ASSET is
            // untouched; it was already deactivated before this could stage.
            $target['asset']->tacticalAsset?->delete();
        }

        $summary = $verified === true
            ? "Removed Tactical agent for '{$target['hostname']}'; verified absent upstream (404)."
            : "Sent Tactical agent removal for '{$target['hostname']}'; upstream absence NOT verified.";
        // An unmeasured post-condition is NOT an execution, and it must not be
        // audited as one: alreadyExecuted() reads 'executed' for
        // DIRECT_DEDUP_HOURS, so recording it there would answer the re-check
        // this very result asks for with "already removed" — closing the only
        // remediation path with the opposite of what was measured.
        $this->auditAttempt($tool, $verified === true ? 'executed' : 'executed_unverified', $clientId, $contentHash, $summary, $actorLabel, $run?->id, $approverId);

        return [
            'success' => $verified === true,
            // Not an 'error': the irreversible uninstall DID leave here, so the
            // caller must not read this as "nothing was sent". It is a landed
            // write with an unmet post-condition, which approveStagedRun()
            // surfaces through the executed_with_fault channel.
            'fault' => $verified === true ? null : 'removal_unverified',
            'hostname' => $target['hostname'],
            'verified_removed' => $verified === true,
            // The MeshCentral half of Tactical's delete is best-effort and its
            // failure never reaches the caller, so an orphan mesh node is always
            // possible. Say so rather than implying a clean removal.
            'mesh_removal_verified' => false,
            'upstream_message' => is_scalar($raw) ? (string) $raw : null,
            'message' => $verified === true
                ? 'Tactical agent removed and verified absent (404 on the per-agent read). MeshCentral node removal is best-effort upstream and is NOT verified.'
                : 'Tactical accepted the removal but the agent is still readable upstream, so removal is UNVERIFIED. The PSA device record was left in place. Re-check before assuming it is gone.',
        ];
    }

    /**
     * Measure the post-condition: GET agents/{agent_id}/ must 404.
     *
     * true = proved absent. false = still readable. null = could not be
     * measured (transport failure, or any other HTTP status), which is NOT a
     * pass — an unmeasurable post-condition is reported as unverified.
     */
    private function agentRemovalVerified(string $agentId): ?bool
    {
        try {
            $this->client->getAgent($agentId);
        } catch (TacticalClientException $e) {
            return $e->statusCode() === 404 ? true : null;
        }

        return false;
    }

    /**
     * Resolve and fully guard the removal target. Fails CLOSED: anything it
     * cannot measure is a refusal, never a pass.
     *
     * @return array{asset?: Asset, asset_id?: int, agent_id?: string, hostname?: string, last_seen_label?: string, error?: string}
     */
    private function agentRemovalTarget(array $arguments, int $clientId): array
    {
        $asset = $this->resolveAsset($arguments, $clientId);
        if (is_array($asset)) {
            return ['error' => $asset['error']];
        }

        // Precondition 1: the removal may only FOLLOW a PSA deactivation.
        if ($asset->is_active) {
            return ['error' => 'Device is still active in the PSA. Deactivate the asset first; this verb only removes the Tactical agent for a device already retired.'];
        }

        // Precondition 3: nothing to remove, and never guess by hostname across clients.
        if (($linkedError = $this->linkedAgentError($asset)) !== null) {
            return ['error' => $linkedError.'; there is nothing to remove.'];
        }

        $agentId = (string) $asset->tacticalAsset->agent_id;
        $hostname = $this->targetHostname($asset);
        if ($hostname === '') {
            return ['error' => 'Device has no hostname, so the typed confirmation cannot be verified; removal refused.'];
        }

        $typed = trim((string) ($arguments['confirm_hostname'] ?? ''));
        if (strcasecmp($typed, $hostname) !== 0) {
            return ['error' => 'The typed hostname does not match this device.'];
        }

        // Precondition 2, and the one that matters most: a PSA deactivation is
        // not proof the machine is off. Measured against Tactical LIVE, because
        // the local row is only as fresh as the last sync.
        try {
            $upstream = $this->client->getAgent($agentId);
        } catch (TacticalClientException $e) {
            if ($e->statusCode() === 404) {
                return ['error' => "Tactical has no agent {$hostname} to remove (404); nothing was sent."];
            }

            // Fail closed on unknown: unable-to-assess is a refusal, never a pass.
            return ['error' => 'Could not read the agent from Tactical to confirm it is quiet, so the removal was refused rather than sent blind.'];
        }

        $status = mb_strtolower(trim((string) ($upstream['status'] ?? '')));
        if ($status === 'online') {
            return ['error' => "Tactical reports {$hostname} ONLINE. This call uninstalls the agent from a running machine; removal refused."];
        }

        $lastSeen = $this->agentLastSeen($upstream);
        if ($lastSeen === null) {
            return ['error' => "Tactical reports no usable last-seen time for {$hostname}, so the ".self::AGENT_REMOVAL_QUIET_HOURS.'h quiet window cannot be measured; removal refused.'];
        }
        if ($lastSeen->greaterThan(now()->subHours(self::AGENT_REMOVAL_QUIET_HOURS))) {
            return ['error' => "Tactical last saw {$hostname} at {$lastSeen->toDateTimeString()} UTC, inside the ".self::AGENT_REMOVAL_QUIET_HOURS.'h quiet window; removal refused.'];
        }

        return [
            'asset' => $asset,
            'asset_id' => (int) $asset->id,
            'agent_id' => $agentId,
            'hostname' => $hostname,
            'last_seen_label' => $lastSeen->toDateTimeString().' UTC',
        ];
    }

    /**
     * The agent's last sighting from a Tactical agent payload. Returns null when
     * no field parses — which the caller treats as a refusal, not as "old".
     */
    private function agentLastSeen(array $upstream): ?\Illuminate\Support\Carbon
    {
        foreach (['last_seen', 'last_seen_at', 'checkin_time'] as $key) {
            $value = $upstream[$key] ?? null;
            if (! is_string($value) || trim($value) === '') {
                continue;
            }

            try {
                return \Illuminate\Support\Carbon::parse($value);
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function immediateClientCustomField(array $arguments, ?int $clientId, string $actorLabel): array
    {
        $tool = 'tactical_set_client_custom_field';
        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $client = Client::find($clientId);
        if (! $client) {
            $this->auditAttempt($tool, 'rejected', $clientId, $this->contentHash($tool, $clientId, 'client-field', $arguments), 'Client not found.', $actorLabel);

            return ['error' => 'Client not found'];
        }

        if ($this->cooldownActive($tool, $clientId, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', $clientId, $this->contentHash($tool, $clientId, 'client-field', $arguments), 'Tactical client custom-field cooldown active.', $actorLabel);

            return ['error' => 'tactical_set_client_custom_field cooldown active for this client; no upstream call was made.'];
        }

        return $this->executeClientCustomField($arguments, $client, $actorLabel);
    }

    /**
     * Stage a Tactical CLIENT custom-field write for cockpit approval.
     *
     * @return array<string, mixed>
     */
    private function stageClientCustomField(array $arguments, int $clientId, string $actorLabel, ?string $tokenLabel = null): array
    {
        $tool = 'tactical_stage_set_client_custom_field';
        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $ticket = $this->ticketForClient(
            $arguments['ticket_id'] ?? null,
            $clientId,
            'ticket_id is required for a staged Tactical client custom-field write',
        );
        if (is_array($ticket)) {
            $this->auditAttempt($tool, 'rejected', $clientId, $this->contentHash($tool, $clientId, 'client-field', $arguments), $ticket['error'], $actorLabel);

            return ['error' => $ticket['error']];
        }

        $client = Client::find($clientId);
        if (! $client) {
            $this->auditAttempt($tool, 'rejected', $clientId, $this->contentHash($tool, $clientId, 'client-field', $arguments), 'Client not found.', $actorLabel);

            return ['error' => 'Client not found'];
        }

        $target = $this->clientCustomFieldTarget($arguments, $client);
        $contentHash = $this->clientCustomFieldContentHash($clientId, $target);
        if (isset($target['error'])) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $target['error'], $actorLabel);

            return ['error' => $target['error']];
        }

        if ($this->alreadyExecuted('tactical_set_client_custom_field', $clientId, $contentHash)) {
            return [
                'success' => true,
                'idempotent' => true,
                'ticket_id' => $ticket->id,
                'ticket_display_id' => $ticket->display_id,
                'run_id' => $this->executedRunId('tactical_set_client_custom_field', $clientId, $contentHash),
                'message' => 'This Tactical client custom-field write already executed recently; no new proposal was staged.',
            ];
        }

        // "Still awaiting approval" comes from the LIVE runs table only, never from
        // the immutable audit log (bd psa-k4s0 Root B).
        //
        // A run that is AwaitingApproval is IMMUTABLE to a caller. An operator reads
        // one proposal in the cockpit and then clicks approve on its run id, so
        // rewriting the value, the reason or the pin under that same id would execute
        // content no human ever read — and the ordinary staging grant, with no
        // approval rights at all, would be enough to do it. Re-staging therefore
        // never touches a live proposal.
        //
        // It still must not report a DEAD one as an idempotent success. The content
        // hash keys on the field key alone, so a run pinned to an upstream client
        // that has since been re-created — or staged before pinning existed and
        // carrying no pin at all — sits on this ticket's only
        // (ticket_id, action_type, content_hash) key in AwaitingApproval while being
        // refused at every approval. Naming it back as a success hides that; naming
        // it as what it is sends the operator to the one place that clears it, the
        // cockpit deny button, after which staging this write again re-opens the key.
        $liveAwaitingRun = $this->liveAwaitingRun($ticket->id, $tool, $contentHash);
        if ($liveAwaitingRun !== null) {
            return $this->liveAwaitingRunAnswer($liveAwaitingRun, $target, $ticket, $tool, $clientId, $contentHash, $actorLabel);
        }

        if ($this->cooldownActive($tool, $clientId, self::COOLDOWNS[$tool])) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Tactical client custom-field proposal cooldown active.', $actorLabel);

            return ['error' => 'tactical_set_client_custom_field cooldown active for this client; no proposal was staged.'];
        }

        // The value IS shown to the approver: this is the approval surface, and an
        // operator cannot judge a value write without seeing the value. It stays
        // out of redacted_params, the audit summary, and the content hash. If a
        // credential-bearing client field is ever added to the allowlist, that is
        // the point to give the allowlist a per-key sensitivity flag.
        $proposedContent = "Set Tactical CLIENT custom field '{$target['field_key']}' (field #{$target['field_id']}) on Tactical client '{$target['upstream_client_name']}' (#{$target['upstream_client_id']}).\n"
            ."Value: {$target['value']}\n"
            ."A CLIENT custom field is read by Tactical automation across every agent under that client, so this is a fleet-wide change.\n"
            .'Reason: '.$guard['reason'];
        $meta = [
            ...DraftedByToken::meta($actorLabel, $tokenLabel),
            'reasons' => [$guard['reason']],
            'direct_tool' => self::STAGED_TO_DIRECT[$tool],
            'redacted_params' => [
                'field_key' => $target['field_key'],
                'upstream_client_name' => $target['upstream_client_name'],
                'value_length' => mb_strlen($target['value']),
            ],
            'encrypted_payload' => Crypt::encryptString(json_encode([
                'direct_tool' => self::STAGED_TO_DIRECT[$tool],
                'client_id' => $clientId,
                'ticket_id' => $ticket->id,
                'arguments' => [
                    // The PSA-facing selectors are carried, never the upstream
                    // client id or field id AS THE THING WRITTEN: approval
                    // re-resolves both against live state, because the setting can
                    // be changed and a second case-differing upstream client can
                    // appear in that window. The resolved client id rides along as
                    // a WITNESS of the target this proposal put in front of the
                    // approver — re-resolution answering with a different id is a
                    // refusal at approval, so the fleet-wide deploy trigger cannot
                    // fire on a client nobody read.
                    'field_key' => $target['field_key'],
                    'value' => $target['value'],
                    'staged_upstream_client_id' => $target['upstream_client_id'],
                    'reason' => $guard['reason'],
                ],
            ], JSON_THROW_ON_ERROR)),
        ];

        $run = TechnicianRun::firstOrCreate(
            [
                'ticket_id' => $ticket->id,
                'action_type' => $tool,
                'content_hash' => $contentHash,
            ],
            [
                'client_id' => $clientId,
                'state' => TechnicianRunState::AwaitingApproval,
                'proposed_content' => $proposedContent,
                'proposed_meta' => $meta,
                'confidence' => null,
                'tokens_used' => 0,
            ],
        );

        if (! $run->wasRecentlyCreated) {
            // The run ended in some other state, so re-open it in place. A run that
            // is still AwaitingApproval here was missed by the pre-check above —
            // approveStagedRun() claims a run out of AwaitingApproval and releases it
            // back on every refusal, so a re-stage reading mid-claim sees nothing and
            // then finds the same row returned to AwaitingApproval by the time
            // firstOrCreate() resolves the key. That run gets the SAME guarded answer
            // as the pre-check, never a bare idempotent success: a proposal an
            // approver is reading is never rewritten under its own run id, and a
            // proposal that can no longer pass approval is never reported as one that
            // can.
            if ($run->state === TechnicianRunState::AwaitingApproval) {
                return $this->liveAwaitingRunAnswer($run, $target, $ticket, $tool, $clientId, $contentHash, $actorLabel);
            }

            // The OTHER half of that same interleaving: the approval is still
            // HOLDING the claim, so the row sits in Executing and the state-filtered
            // pre-check saw nothing for a different reason. Executing is a LIVE
            // state, not an ended one. Rewriting it here would overwrite content an
            // approver already released for execution, force the row back to
            // AwaitingApproval underneath an in-flight upstream write — leaving
            // releaseClaim() and advanceTo(), both CAS on Executing, with nothing to
            // match — and re-arm an already-executed proposal carrying a fleet-wide
            // Control D deploy value no human ever read. Nothing is staged and the
            // claim is left exactly as the approval left it.
            if ($run->state === TechnicianRunState::Executing) {
                $message = "Run #{$run->id} for this ticket and field is being executed by an approval right now, so nothing was staged and that run was left untouched. Wait for it to settle: if it executes, this write is done; if it is refused, the run returns to awaiting approval, where the cockpit deny button clears the key for a fresh proposal.";
                $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, $message, $actorLabel, $run->id);

                return ['error' => $message];
            }

            $run->update([
                'state' => TechnicianRunState::AwaitingApproval->value,
                'proposed_content' => $proposedContent,
                'proposed_meta' => $meta,
                'confidence' => null,
                'tokens_used' => 0,
            ]);
        }

        $this->auditAttempt($tool, 'awaiting_approval', $clientId, $contentHash, "MCP staged Tactical CLIENT custom-field write '{$target['field_key']}' for Tactical client '{$target['upstream_client_name']}'.", $actorLabel, $run->id);

        return [
            'success' => true,
            'ticket_id' => $ticket->id,
            'ticket_display_id' => $ticket->display_id,
            'run_id' => $run->id,
            'field_key' => $target['field_key'],
            'message' => 'Staged for cockpit approval.',
        ];
    }

    /**
     * Shared write for explicit-grant immediate calls and approved proposals.
     * Only proposals require the upstream target pin read by their approver.
     *
     * @return array<string, mixed>
     */
    private function executeClientCustomField(
        array $arguments,
        Client $client,
        string $actorLabel,
        ?TechnicianRun $run = null,
        ?int $approverId = null,
    ): array {
        $tool = 'tactical_set_client_custom_field';
        $clientId = (int) $client->id;

        // Re-measured against LIVE state, never trusted from the proposal: the
        // field id lives in a setting an operator can change, and a second
        // upstream client with a case-differing name can be created between
        // staging and approval — which is exactly what the resolver refuses on.
        $target = $this->clientCustomFieldTarget($arguments, $client);
        $contentHash = $run?->content_hash ?? $this->clientCustomFieldContentHash($clientId, $target);
        if (isset($target['error'])) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $target['error'], $actorLabel, $run?->id, $approverId);

            return ['error' => $target['error']];
        }

        // The approver read ONE upstream client, named and numbered, in the
        // proposal. Re-resolution above is deliberately against live state, so a
        // client created, renamed, or re-created upstream inside the approval
        // window can answer CLEANLY with a different id — and the content hash
        // keys on the field key alone, so nothing else here would notice. Writing
        // controld_org_id rolls the Control D agent across that client's whole
        // fleet, so a target the approver never read is refused, not written. A
        // proposal carrying no pinned id is refused too: it cannot show that the
        // target the approver read and the one resolved now are the same client.
        //
        // Both refusals below name the WRITE, not the upstream connection (#3879).
        // They are reached only after clientCustomFieldTarget ->
        // resolveUpstreamTacticalClient has already sent GET /clients/ to pin the
        // target, so "no upstream call was made" was false here: a read is an
        // upstream call. What these arms do establish is that the custom-field
        // write never went out, which is the fact an approver acts on. This is the
        // same convention patchResetScope and tacticalClientSiteTarget already use
        // ("no reset was sent", "no assignment was sent").
        $stagedClientId = $this->positiveInteger($arguments['staged_upstream_client_id'] ?? null);
        if ($run !== null && $stagedClientId !== $target['upstream_client_id']) {
            $message = $stagedClientId === null
                ? 'This proposal recorded no upstream Tactical client id, so the approved target cannot be confirmed; no custom-field write was sent. Deny it in the cockpit, then stage the write again: a proposal awaiting approval is never rewritten in place, so the replacement is read and approved on its own proposal.'
                : "The approved proposal targeted Tactical client #{$stagedClientId}, but '{$target['upstream_client_name']}' (#{$target['upstream_client_id']}) is what this PSA client's mapping resolves to now; the approved target changed and no custom-field write was sent. Deny this proposal in the cockpit, then stage the write again so '{$target['upstream_client_name']}' (#{$target['upstream_client_id']}) is read and approved on its own proposal.";
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $message, $actorLabel, $run?->id, $approverId);

            return ['error' => $message];
        }

        if ($this->alreadyExecuted($tool, $clientId, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Duplicate Tactical client custom-field write suppressed; no custom-field write was sent.', $actorLabel, $run?->id, $approverId);

            return ['success' => true, 'idempotent' => true, 'message' => 'Already wrote this Tactical client custom field recently; no custom-field write was sent.'];
        }

        try {
            $this->client->setClientCustomField($target['upstream_client_id'], $target['field_id'], $target['value']);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical client custom-field write');
            $this->auditAttempt($tool, 'error', $clientId, $contentHash, $message, $actorLabel, $run?->id, $approverId);

            return ['error' => $message];
        }

        $this->auditAttempt($tool, 'executed', $clientId, $contentHash, "Set PSA-owned Tactical CLIENT custom field {$target['field_key']} on Tactical client '{$target['upstream_client_name']}' for PSA client #{$clientId}.", $actorLabel, $run?->id, $approverId);

        return [
            'success' => true,
            'field_key' => $target['field_key'],
            'message' => 'Tactical client custom field updated.',
        ];
    }

    /**
     * The dedup/staging key for a client custom-field write.
     *
     * Keyed on the STAGED tool name so the hash a proposal is created under is the
     * hash approval re-derives, and on the field key only — never the value, which
     * safeHashParams() strips anyway so that no audit row carries a hash the value
     * could be recovered from. The consequence, shared with
     * tactical_set_agent_custom_field: a second write to the SAME field inside the
     * dedup window is suppressed as a duplicate regardless of the new value. The
     * tool description says so.
     *
     * @param  array{field_key?: string, ...}  $target
     */
    private function clientCustomFieldContentHash(int $clientId, array $target): string
    {
        return $this->contentHash(
            'tactical_stage_set_client_custom_field',
            $clientId,
            'client-field-'.($target['field_key'] ?? 'unresolved'),
            ['field_key' => $target['field_key'] ?? null],
        );
    }

    /**
     * The only answer a live AwaitingApproval run on this key may be given.
     *
     * A proposal awaiting approval is immutable to a caller, so the sole question
     * is whether the run already holding the key can still execute: its pinned
     * upstream client id must equal the one this call just resolved. Agreement is
     * an idempotent success. Disagreement — or no pin at all — is a refusal that
     * names the run, because reporting a run that approval will refuse as an
     * idempotent success hides the deadlock instead of sending the operator to the
     * one thing that clears it.
     *
     * Both places a live run can be seen call this: the pre-check before
     * firstOrCreate(), and the branch after it that catches a run claimed and
     * released back into AwaitingApproval by a refused approval while the
     * pre-check was reading. Two call sites, one answer — the second one giving a
     * softer answer than the first is precisely the gap this helper closes.
     *
     * @param  array{field_key?: string, field_id?: int, value?: string, upstream_client_id?: int, upstream_client_name?: string}  $target
     */
    private function liveAwaitingRunAnswer(
        TechnicianRun $run,
        array $target,
        Ticket $ticket,
        string $tool,
        int $clientId,
        string $contentHash,
        string $actorLabel,
    ): array {
        $pinnedClientId = $this->stagedPinnedUpstreamClientId($run);
        if ($pinnedClientId === $target['upstream_client_id']) {
            return [
                'success' => true,
                'idempotent' => true,
                'ticket_id' => $ticket->id,
                'ticket_display_id' => $ticket->display_id,
                'run_id' => $run->id,
                'message' => 'Already staged; awaiting approval.',
            ];
        }

        $message = $pinnedClientId === null
            ? "Run #{$run->id} is already awaiting approval for this ticket and field, but it records no upstream Tactical client id, so approval will refuse it. A proposal awaiting approval is never rewritten in place — the approver has to execute the content they read — so nothing was staged and that run was left untouched. Deny it in the cockpit, then stage this write again."
            : "Run #{$run->id} is already awaiting approval for this ticket and field, but it is pinned to Tactical client #{$pinnedClientId} while this PSA client's mapping now resolves to '{$target['upstream_client_name']}' (#{$target['upstream_client_id']}), so approval will refuse it. A proposal awaiting approval is never rewritten in place — the approver has to execute the content they read — so nothing was staged and that run was left untouched. Deny it in the cockpit, then stage this write again so the new target is read and approved on its own proposal.";
        $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, $message, $actorLabel, $run->id);

        return ['error' => $message];
    }

    /**
     * The upstream Tactical client id a live proposal pinned in front of the
     * approver, or null when it carries none (staged before the pin existed) or
     * when its payload cannot be read.
     *
     * Read from the ENCRYPTED payload because that is the value approval compares
     * against live re-resolution: a pin read from anywhere else could agree here
     * and still be refused there, which is the deadlock this comparison exists to
     * keep out. Unreadable is null, and null never equals a resolved id — an
     * unreadable proposal is re-pinned rather than left holding the key.
     */
    private function stagedPinnedUpstreamClientId(TechnicianRun $run): ?int
    {
        try {
            $payload = $this->decryptRunPayload($run);
        } catch (\Throwable) {
            return null;
        }

        $arguments = is_array($payload['arguments'] ?? null) ? $payload['arguments'] : [];

        return $this->positiveInteger($arguments['staged_upstream_client_id'] ?? null);
    }

    /**
     * Resolve and fully guard the client custom-field write. Fails CLOSED:
     * anything it cannot measure is a refusal, never a pass.
     *
     * @return array{field_key?: string, field_id?: int, value?: string, upstream_client_id?: int, upstream_client_name?: string, error?: string}
     */
    private function clientCustomFieldTarget(array $arguments, Client $client): array
    {
        $fieldKey = mb_strtolower(trim((string) ($arguments['field_key'] ?? '')));
        $setting = self::CLIENT_CUSTOM_FIELD_ALLOWLIST[$fieldKey] ?? null;
        if ($setting === null) {
            return ['error' => 'field_key is not an allowlisted PSA-owned Tactical CLIENT custom field'];
        }

        // OFF=OFF (#1290). Checked before the field id because "the integration is
        // switched off" is the truer refusal than "its field id is unset", and
        // checked HERE rather than in the staging path because this method is
        // re-run at approval — so disabling the integration between staging and
        // approval refuses the write instead of letting an approved proposal
        // through on the state that existed when it was staged.
        $disabled = $this->clientCustomFieldIntegrationDisabledReason($fieldKey);
        if ($disabled !== null) {
            return ['field_key' => $fieldKey, 'error' => $disabled];
        }

        $fieldId = $this->clientCustomFieldId($fieldKey);
        if ($fieldId === null) {
            return [
                'field_key' => $fieldKey,
                'error' => "The Tactical CLIENT custom field id for '{$fieldKey}' is not configured (setting '{$setting}'); no upstream call was made.",
            ];
        }

        $value = array_key_exists('value', $arguments) && is_scalar($arguments['value'])
            ? trim((string) $arguments['value'])
            : '';
        if ($value === '') {
            return ['field_key' => $fieldKey, 'error' => 'value is required'];
        }

        $upstream = $this->resolveUpstreamTacticalClient($client);
        if (isset($upstream['error'])) {
            return ['field_key' => $fieldKey, 'error' => $upstream['error']];
        }

        return [
            'field_key' => $fieldKey,
            'field_id' => $fieldId,
            'value' => $value,
            'upstream_client_id' => $upstream['id'],
            'upstream_client_name' => $upstream['name'],
        ];
    }

    /**
     * Read one client field's stored value back. The value goes to the caller only,
     * never to the action log.
     *
     * @return array<string, mixed>
     */
    private function getClientCustomField(array $arguments, int $clientId, string $actorLabel): array
    {
        $tool = 'tactical_get_client_custom_field';
        $guard = $this->baseGuard($tool, $arguments, $clientId, $actorLabel);
        if (isset($guard['error'])) {
            return ['error' => $guard['error']];
        }

        $read = $this->readClientCustomField($arguments, $clientId);
        $contentHash = $this->contentHash($tool, $clientId, 'client-field', ['field_key' => $read['field_key'] ?? null]);
        if (isset($read['error'])) {
            $this->auditAttempt($tool, $read['status'] ?? 'rejected', $clientId, $contentHash, $read['error'], $actorLabel);

            return ['error' => $read['error']];
        }

        $empty = $read['value'] === null;
        $this->auditAttempt($tool, 'executed', $clientId, $contentHash, "Read the Tactical client field '{$read['field_key']}': ".($empty ? 'empty' : 'a value is stored').'. The value is not kept here.', $actorLabel);

        return [
            'success' => true,
            'field_key' => $read['field_key'],
            'tactical_client_name' => $read['client_name'],
            'result' => $empty ? 'empty' : 'set',
            'value' => $read['value'],
        ];
    }

    /**
     * The configured id must belong to the client text field of the expected name:
     * the setting is typed by hand, and any other id would read another field.
     *
     * @return array{field_key?: string, client_name?: string, value?: string|null, error?: string, status?: string}
     */
    private function readClientCustomField(array $arguments, int $clientId): array
    {
        $raw = $arguments['field_key'] ?? null;
        $key = is_string($raw) ? mb_strtolower(trim($raw)) : '';
        $setting = self::CLIENT_CUSTOM_FIELD_ALLOWLIST[$key] ?? null;
        if ($setting === null) {
            return ['error' => 'field_key is not an allowlisted PSA-owned Tactical CLIENT custom field'];
        }
        $fieldName = self::CLIENT_CUSTOM_FIELD_READABLE[$key] ?? null;
        if ($fieldName === null) {
            return ['field_key' => $key, 'error' => "The value of '{$key}' cannot be read with this tool; no upstream call was made."];
        }
        $disabled = $this->clientCustomFieldIntegrationDisabledReason($key);
        if ($disabled !== null) {
            return ['field_key' => $key, 'error' => $disabled];
        }
        $fieldId = $this->clientCustomFieldId($key);
        if ($fieldId === null) {
            return ['field_key' => $key, 'error' => "The Tactical CLIENT custom field id for '{$key}' is not configured (setting '{$setting}'); no upstream call was made."];
        }
        if ($fieldId === ControlDConfig::tacticalClientOrgFieldId()) {
            return ['field_key' => $key, 'error' => "The settings '{$setting}' and '".ControlDConfig::TACTICAL_CLIENT_ORG_FIELD_SETTING."' hold the same field id, so at least one of them is wrong. The Control D field cannot be read with this tool; no upstream call was made."];
        }

        $client = Client::find($clientId);
        if (! $client) {
            return ['field_key' => $key, 'error' => 'Client not found'];
        }

        $upstream = $this->resolveUpstreamTacticalClient($client, 'no custom-field value is returned');
        if (isset($upstream['error'])) {
            return ['field_key' => $key, 'status' => $upstream['status'] ?? 'rejected', 'error' => $upstream['error']];
        }

        // GET clients/ above already carries every client's field values, so a refusal
        // says that no value is returned, never that none was read. The client's own
        // record is fetched only once the id is confirmed.
        try {
            $definitions = $this->client->getCustomFields();
            if ($definitions === null) {
                return ['field_key' => $key, 'status' => 'error', 'error' => "Tactical's list of custom fields could not be understood; no custom-field value is returned."];
            }

            $matching = array_values(array_filter($definitions, static fn (array $row): bool => ($row['id'] ?? null) === $fieldId));
            $definition = count($matching) === 1 ? $matching[0] : [];
            if (($definition['name'] ?? null) !== $fieldName || ($definition['model'] ?? null) !== 'client' || ($definition['type'] ?? null) !== 'text') {
                return ['field_key' => $key, 'error' => "The id in setting '{$setting}' could not be confirmed as Tactical's client text field '{$fieldName}'; no custom-field value is returned."];
            }

            $record = $this->client->get("clients/{$upstream['id']}/");
        } catch (TacticalClientException $e) {
            return ['field_key' => $key, 'status' => 'error', 'error' => 'Tactical could not be read (HTTP '.($e->statusCode() ?? 'unknown').'); no custom-field value is returned.'];
        }

        $value = $this->storedClientFieldValue($record, $upstream['id'], $fieldId);
        if ($value === false) {
            return ['field_key' => $key, 'status' => 'error', 'error' => "Tactical's answer for this client could not be understood, so whether '{$key}' holds a value is not known."];
        }

        return ['field_key' => $key, 'client_name' => $upstream['name'], 'value' => $value];
    }

    /**
     * The field's text in a GET clients/{id}/ record: null when it has no row, or its
     * row is null or ''; false when the record does not have the expected shape.
     */
    private function storedClientFieldValue(array $record, int $upstreamClientId, int $fieldId): string|false|null
    {
        $rows = $record['custom_fields'] ?? null;
        if (($record['id'] ?? null) !== $upstreamClientId || ! is_array($rows)) {
            return false;
        }

        $values = [];
        foreach ($rows as $row) {
            if (! is_int($row['field'] ?? null) || ($row['client'] ?? null) !== $upstreamClientId || ! array_key_exists('value', $row)) {
                return false;
            }
            if ($row['field'] === $fieldId) {
                $values[] = $row['value'];
            }
        }
        $value = $values[0] ?? null;
        if (count($values) > 1 || ($value !== null && ! is_string($value))) {
            return false;
        }

        return $value === '' ? null : $value;
    }

    /**
     * The refusal reason when the integration OWNING an allowlisted client field
     * is switched off in PSA, or null when it is on (#1290).
     *
     * Every key in CLIENT_CUSTOM_FIELD_ALLOWLIST is a field PSA writes on behalf
     * of one of its own integration modules, so the module's master switch governs
     * it. controld_org_id is the Control D DEPLOY TRIGGER: writing it makes
     * Tactical automation roll the Control D agent across the client's whole
     * fleet. Doing that while PSA's own Control D module is off would deploy
     * agents into a client that PSA will then neither sync nor report on.
     *
     * The match is exhaustive by key rather than defaulting to "enabled", so a
     * future allowlist entry whose switch nobody wired up refuses instead of
     * silently inheriting a pass.
     */
    private function clientCustomFieldIntegrationDisabledReason(string $fieldKey): ?string
    {
        return match ($fieldKey) {
            'controld_org_id' => ControlDConfig::isEnabled()
                ? null
                : "The Control D integration is disabled in PSA (setting 'controld_enabled'), and '{$fieldKey}' is its deploy trigger; no upstream call was made.",
            'huntress_org_key' => HuntressConfig::isEnabled()
                ? null
                : "The Huntress integration is disabled in PSA (setting 'huntress_enabled'), and '{$fieldKey}' is the org key for its deploy scripts; no upstream call was made.",
            default => "No integration master switch is wired up for '{$fieldKey}'; no upstream call was made.",
        };
    }

    /**
     * The configured Tactical CLIENT custom field id for an allowlisted key.
     * Unset or malformed is null, and null is a refusal — never a default id.
     */
    private function clientCustomFieldId(string $fieldKey): ?int
    {
        return match ($fieldKey) {
            'controld_org_id' => ControlDConfig::tacticalClientOrgFieldId(),
            'huntress_org_key' => HuntressConfig::tacticalClientOrgKeyFieldId(),
            default => null,
        };
    }

    /**
     * Resolve the PSA client's Tactical mapping to EXACTLY ONE upstream client id.
     *
     * clients.tactical_site_id stores a NAME PAIR ("ClientName|SiteName"), so the
     * only route back to a numeric id is a name match against GET clients/ at call
     * time. Upstream Client.name is unique=True, but that uniqueness is enforced by
     * PostgreSQL and is CASE-SENSITIVE — "Acme" and "ACME" can both exist, and one
     * case-insensitive match can hit both. Taking the first hit would choose a
     * customer by list order.
     *
     * That is worth refusing over here in a way it would not be for a read: this
     * write is the DEPLOY TRIGGER, so a wrong match provisions a different
     * customer's whole fleet. Zero matches and two-or-more matches are both
     * refusals, and the refusal names what it saw so an operator can fix it
     * upstream.
     *
     * An EXACT-CASE match wins over case-differing ones (#1291). The stored name
     * pair is a byte copy of the upstream name, so when a candidate reproduces it
     * exactly that candidate is the mapping and the others are merely near it.
     * Without the preference an MSP that legitimately runs both "Acme" and "ACME"
     * could never write to either — every call refused as ambiguous, with no
     * override — and the exactly-mapped client was the one being refused.
     *
     * The case-insensitive set remains the FALLBACK, so a purely cosmetic upstream
     * re-casing ("Acme" → "ACME", nothing else changed) still resolves rather than
     * breaking every mapping on the instance. That fallback keeps one residual on
     * the table and it is deliberate, not overlooked: if the mapped client is
     * renamed away upstream AND an unrelated customer differs from the stored name
     * only by case, the fallback still resolves to that unrelated customer. It
     * needs two independent upstream changes to line up; narrowing it further
     * would break the cosmetic-re-casing case above, which is the common one.
     *
     * (The same first-match resolution still exists in patchResetScope() and is
     * filed separately; widening this build to it is a different change.)
     *
     * @param  string  $notDone  what a refusal after the read attempt says did not happen
     * @return array{id?: int, name?: string, error?: string, status?: string}
     */
    private function resolveUpstreamTacticalClient(Client $client, string $notDone = 'no custom-field write was sent'): array
    {
        $siteKey = is_string($client->tactical_site_id) ? trim($client->tactical_site_id) : '';
        $clientName = $siteKey === '' ? '' : trim(explode('|', $siteKey, 2)[0]);
        // THE ONE PRE-READ ARM. This returns before getClients() is attempted, so
        // it is the one refusal here that says nothing reached Tactical (#3879).
        // Every arm below it follows a read ATTEMPT, not necessarily a read that
        // left: the catch arm also fires when TacticalClient refuses the request
        // before dispatch (#3885). So the arms below name the WRITE instead.
        if ($clientName === '') {
            return ['error' => 'Client has no Tactical site mapping; no upstream call was made.'];
        }

        try {
            $candidates = $this->client->getClients();
        } catch (TacticalClientException) {
            return ['status' => 'error', 'error' => "Could not read Tactical clients to resolve the custom-field target; {$notDone}."];
        }

        $matches = [];
        foreach ($candidates as $candidate) {
            if (! is_array($candidate) || strcasecmp((string) ($candidate['name'] ?? ''), $clientName) !== 0) {
                continue;
            }

            $id = $this->positiveInteger($candidate['id'] ?? null);
            if ($id === null) {
                return ['error' => "A Tactical client named '{$clientName}' has no numeric id; {$notDone}."];
            }

            $matches[] = ['id' => $id, 'name' => (string) ($candidate['name'] ?? $clientName)];
        }

        if ($matches === []) {
            return ['error' => "Tactical client '{$clientName}' was not found; {$notDone}."];
        }

        // Exact-case first (#1291). Upstream names are unique case-sensitively, so
        // more than one byte-identical hit cannot come from a well-formed Tactical;
        // if one somehow does, fall through to the ambiguity refusal below rather
        // than picking by list order.
        $exact = array_values(array_filter(
            $matches,
            static fn (array $match): bool => $match['name'] === $clientName,
        ));
        if (count($exact) === 1) {
            return $exact[0];
        }

        if (count($matches) > 1) {
            $described = implode(', ', array_map(
                static fn (array $match): string => "'{$match['name']}' (#{$match['id']})",
                $matches,
            ));

            return ['error' => "Tactical client name '{$clientName}' is ambiguous: it matches ".count($matches)
                ." upstream clients — {$described}. Upstream client names are unique only case-sensitively, so this cannot be resolved from the stored name pair; {$notDone}."];
        }

        return $matches[0];
    }

    public function approveStagedRun(TechnicianRun $run, int $approverId): TechnicianApprovalResult
    {
        if (! TacticalConfig::isEnabled()) {
            return new TechnicianApprovalResult('gate_declined');
        }

        if (! self::isStagedActionType($run->action_type) || ! $run->claimForExecution()) {
            return new TechnicianApprovalResult('already_handled');
        }

        try {
            $payload = $this->decryptRunPayload($run);
            $directTool = (string) ($payload['direct_tool'] ?? '');
            if ($payload === null || ! isset(self::STAGED_TO_DIRECT[$run->action_type]) || self::STAGED_TO_DIRECT[$run->action_type] !== $directTool) {
                $run->releaseClaim();

                return new TechnicianApprovalResult('gate_declined');
            }

            $client = Client::find((int) ($payload['client_id'] ?? 0));
            $ticket = Ticket::automationVisible()->find((int) ($payload['ticket_id'] ?? 0));
            if (! $client || ! $ticket || (int) $ticket->client_id !== (int) $run->client_id) {
                $run->releaseClaim();

                return new TechnicianApprovalResult('gate_declined');
            }

            if (TechnicianConfig::killSwitchEngaged()) {
                $this->auditAttempt($run->action_type, 'blocked', (int) $run->client_id, $run->content_hash, 'Technician kill-switch engaged; staged Tactical admin action refused.', $this->approverLabel($approverId), $run->id, $approverId);
                $run->releaseClaim();

                return new TechnicianApprovalResult('gate_declined');
            }

            if ($this->cooldownActive($directTool, (int) $run->client_id, self::COOLDOWNS[$directTool] ?? 0)) {
                $this->auditAttempt($run->action_type, 'blocked', (int) $run->client_id, $run->content_hash, 'Tactical staged admin action cooldown active; approval refused before upstream call.', $this->approverLabel($approverId), $run->id, $approverId);
                $run->releaseClaim();

                return new TechnicianApprovalResult('gate_declined');
            }

            $arguments = is_array($payload['arguments'] ?? null) ? $payload['arguments'] : [];
            $result = match ($directTool) {
                'tactical_reset_patch_policies' => $this->executePatchPolicyReset($run->action_type, $arguments, $client, $this->approverLabel($approverId), $run, $approverId),
                'tactical_run_policy_task_all' => $this->executePolicyTaskRunAll($directTool, $arguments, (int) $run->client_id, $this->approverLabel($approverId), $run, $approverId),
                'tactical_remove_agent' => $this->executeAgentRemoval($arguments, (int) $run->client_id, $this->approverLabel($approverId), $run, $approverId),
                'tactical_set_client_custom_field' => $this->executeClientCustomField($arguments, $client, $this->approverLabel($approverId), $run, $approverId),
                default => ['error' => 'Unsupported Tactical staged admin action.'],
            };
            if (isset($result['error'])) {
                $run->releaseClaim();

                return new TechnicianApprovalResult('gate_declined');
            }

            // #6256: on a lost claim-owner fence this request did not close the run. The
            // action executed, so this is never a success and never a retry.
            if (! $run->advanceTo(TechnicianRunState::Done)) {
                // #6311: the durable record of an executed action on a run this request did not
                // close. Ids only. #6320: the extra text is the executor's own fault sentence
                // (executeAgentRemoval() composes it; the vendor's reply is kept apart, under
                // upstream_message, and is not forwarded).
                \Illuminate\Support\Facades\Log::warning('[TacticalAdmin] an approved action executed but the run was not closed: this request no longer holds it', [
                    'run_id' => $run->id, 'action' => $run->action_type,
                ]);

                return TechnicianApprovalResult::executedNotClosed('The approved Tactical admin action', 'Tactical', isset($result['fault']) && is_string($result['message'] ?? null) ? $result['message'] : '');
            }

            // The upstream write landed but its post-condition could not be
            // measured. The proposal is spent either way — nothing here is
            // undoable — but the outcome goes out through the fault channel
            // TechnicianApprovalResult defines for exactly this case, never as
            // a clean execution the cockpit renders green.
            if (isset($result['fault'])) {
                // The message IS the payload of this channel: TechnicianApprovalResult
                // defines executed_with_fault as "the cockpit must render $message on the
                // ERROR channel", and the executor already composed the specific text
                // (hostname, PSA device record left in place, re-check before assuming it
                // is gone). Dropping it leaves the operator with the generic fallback
                // banner, which names neither the machine nor the remediation.
                return new TechnicianApprovalResult(
                    'executed_with_fault',
                    message: is_string($result['message'] ?? null) ? $result['message'] : null,
                );
            }

            return new TechnicianApprovalResult('executed');
        } catch (\Throwable $e) {
            $run->releaseClaim();

            throw $e;
        }
    }

    /** @return array<string, mixed> */
    private function executePatchPolicyReset(
        string $tool,
        array $arguments,
        Client $client,
        string $actorLabel,
        ?TechnicianRun $run = null,
        ?int $approverId = null,
    ): array {
        $clientId = (int) $client->id;
        $scope = $this->patchResetScope($arguments, $client);
        $contentHash = $run?->content_hash ?? $this->contentHash($tool, $clientId, 'patch-reset', ['scope' => $scope['body'] ?? null]);
        if (isset($scope['error'])) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $scope['error'], $actorLabel, $run?->id, $approverId);

            return ['error' => $scope['error']];
        }

        if ($run === null) {
            if ($this->alreadyExecuted($tool, $clientId, $contentHash)) {
                $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Duplicate patch-policy reset suppressed; no reset was sent.', $actorLabel);

                return ['success' => true, 'idempotent' => true, 'message' => 'Already reset this Tactical patch-policy scope recently; no reset was sent.'];
            }
            if ($this->cooldownActive($tool, $clientId, self::COOLDOWNS[$tool])) {
                $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Patch-policy reset cooldown active; no reset was sent.', $actorLabel);

                return ['error' => 'tactical_reset_patch_policies cooldown active for this client; no reset was sent.'];
            }
        }

        try {
            $this->client->resetPatchPolicies($scope['body']);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical patch-policy reset');
            $this->auditAttempt($tool, 'error', $clientId, $contentHash, $message, $actorLabel, $run?->id, $approverId);

            return ['error' => $message];
        }

        $this->auditAttempt($tool, 'executed', $clientId, $contentHash, 'Reset Tactical patch policies for '.$scope['label'].'.', $actorLabel, $run?->id, $approverId);

        return ['success' => true, 'scope' => $scope['scope'], 'message' => 'Tactical patch policies reset to inherit for the selected scope.'];
    }

    /** @return array{body?: array<string, int>, label?: string, scope?: string, error?: string} */
    private function patchResetScope(array $arguments, Client $client): array
    {
        $scope = mb_strtolower(trim((string) ($arguments['scope'] ?? 'site')));
        if (! in_array($scope, ['client', 'site'], true)) {
            return ['error' => 'scope must be one of: client, site'];
        }

        $siteKey = is_string($client->tactical_site_id) ? trim($client->tactical_site_id) : '';
        if ($siteKey === '' || ! str_contains($siteKey, '|')) {
            return ['error' => 'Client has no Tactical site mapping'];
        }

        [$clientName, $siteName] = array_pad(explode('|', $siteKey, 2), 2, 'Main');
        $clientName = trim($clientName);
        $siteName = trim($siteName) ?: 'Main';

        try {
            $clients = $this->client->getClients();
        } catch (TacticalClientException) {
            return ['error' => 'Could not read Tactical clients/sites to resolve patch-policy reset scope; no reset was sent.'];
        }

        foreach ($clients as $candidate) {
            if (! is_array($candidate) || strcasecmp((string) ($candidate['name'] ?? ''), $clientName) !== 0) {
                continue;
            }

            $upstreamClientId = $this->positiveInteger($candidate['id'] ?? null);
            if ($scope === 'client') {
                return $upstreamClientId !== null
                    ? ['body' => ['client' => $upstreamClientId], 'label' => "Tactical client {$clientName}", 'scope' => 'client']
                    : ['error' => 'Matched Tactical client has no numeric id; no reset was sent.'];
            }

            foreach (($candidate['sites'] ?? []) as $site) {
                if (! is_array($site) || strcasecmp((string) ($site['name'] ?? ''), $siteName) !== 0) {
                    continue;
                }

                $siteId = $this->positiveInteger($site['id'] ?? null);

                return $siteId !== null
                    ? ['body' => ['site' => $siteId], 'label' => "Tactical site {$clientName}|{$siteName}", 'scope' => 'site']
                    : ['error' => 'Matched Tactical site has no numeric id; no reset was sent.'];
            }

            return ['error' => "Tactical site {$clientName}|{$siteName} was not found; no reset was sent."];
        }

        return ['error' => "Tactical client {$clientName} was not found; no reset was sent."];
    }

    private function optionalBoolean(mixed $value, bool $default): ?bool
    {
        if ($value === null) {
            return $default;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            return match (mb_strtolower(trim($value))) {
                'true', '1', 'yes' => true,
                'false', '0', 'no' => false,
                default => null,
            };
        }

        if (is_int($value)) {
            return match ($value) {
                1 => true,
                0 => false,
                default => null,
            };
        }

        return null;
    }

    /**
     * @return array{script?: array<string, mixed>, script_id?: int, script_name?: string, error?: string}
     */
    private function resolvedScript(array $arguments, string $tool, string $actorLabel): array
    {
        $localScriptId = $this->positiveInteger($arguments['script_id'] ?? null);
        $scriptName = $this->requiredString($arguments, 'script_name');
        $contentHash = $this->contentHash($tool, null, 'script', [
            'script_id' => $localScriptId,
            'script_name' => $scriptName,
        ]);

        if ($localScriptId === null && $scriptName === null) {
            $this->auditAttempt($tool, 'rejected', null, $contentHash, 'script_id or script_name is required.', $actorLabel);

            return ['error' => 'script_id or script_name is required'];
        }

        try {
            $scripts = array_values(array_filter($this->client->getScripts(true, true), 'is_array'));
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical script lookup');
            $this->auditAttempt($tool, 'error', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        if ($localScriptId !== null) {
            $local = TacticalScript::find($localScriptId);
            if (! $local || (int) $local->tactical_script_id <= 0) {
                $this->auditAttempt($tool, 'rejected', null, $contentHash, 'Local PSA script_id was not found in the synced Tactical script catalog.', $actorLabel);

                return ['error' => 'Local PSA script_id was not found in the synced Tactical script catalog'];
            }

            $script = $this->findScriptByUpstreamId($scripts, (int) $local->tactical_script_id);
            if ($script === null) {
                $this->auditAttempt($tool, 'rejected', null, $contentHash, 'Local script is no longer visible in Tactical getScripts; no script operation was sent.', $actorLabel);

                return ['error' => 'Local script is no longer visible in Tactical getScripts; no script operation was sent.'];
            }

            if ($scriptName !== null && strcasecmp($scriptName, (string) ($script['name'] ?? '')) !== 0) {
                $this->auditAttempt($tool, 'rejected', null, $contentHash, 'script_id and script_name resolve to different Tactical scripts.', $actorLabel);

                return ['error' => 'script_id and script_name resolve to different Tactical scripts'];
            }

            return [
                'script' => $script,
                'script_id' => (int) $local->tactical_script_id,
                'script_name' => (string) ($script['name'] ?? $local->name),
            ];
        }

        $matches = array_values(array_filter(
            $scripts,
            fn (array $script): bool => strcasecmp((string) ($script['name'] ?? ''), (string) $scriptName) === 0,
        ));

        if (count($matches) !== 1) {
            $message = count($matches) === 0
                ? "Tactical script '{$scriptName}' was not found in getScripts."
                : "Tactical script name '{$scriptName}' is ambiguous in getScripts; use the local PSA script_id after syncing scripts.";
            $this->auditAttempt($tool, 'rejected', null, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        $upstreamId = $this->positiveInteger($matches[0]['id'] ?? null);
        if ($upstreamId === null) {
            $this->auditAttempt($tool, 'rejected', null, $contentHash, "Matched Tactical script '{$scriptName}' has no numeric id.", $actorLabel);

            return ['error' => "Matched Tactical script '{$scriptName}' has no numeric id"];
        }

        return [
            'script' => $matches[0],
            'script_id' => $upstreamId,
            'script_name' => (string) ($matches[0]['name'] ?? $scriptName),
        ];
    }

    /** @param array<int, array<string, mixed>> $scripts */
    private function findScriptByUpstreamId(array $scripts, int $upstreamId): ?array
    {
        foreach ($scripts as $script) {
            if ((int) ($script['id'] ?? 0) === $upstreamId) {
                return $script;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function mapScriptForResponse(array $script, bool $includeBodyPlaceholder = false): array
    {
        $upstreamId = $this->positiveInteger($script['id'] ?? null);
        $localId = $upstreamId !== null
            ? TacticalScript::where('tactical_script_id', $upstreamId)->value('id')
            : null;

        $mapped = [
            'script_id' => $localId !== null ? (int) $localId : null,
            'name' => (string) ($script['name'] ?? ''),
            'description' => isset($script['description']) && is_scalar($script['description'])
                ? mb_substr($this->redactor->redactString((string) $script['description']), 0, self::SCRIPT_DESCRIPTION_READ_LIMIT)
                : null,
            'script_type' => (string) ($script['script_type'] ?? ''),
            'protected' => $this->scriptIsProtected($script),
            'shell' => (string) ($script['shell'] ?? ''),
            'args' => $this->redactor->redactArgumentList($this->listOfStringsValue($script['args'] ?? [])),
            'category' => $script['category'] ?? null,
            'favorite' => (bool) ($script['favorite'] ?? false),
            'default_timeout' => $script['default_timeout'] ?? null,
            'syntax' => isset($script['syntax']) && is_scalar($script['syntax'])
                ? mb_substr((string) $script['syntax'], 0, 1000)
                : null,
            'filename' => $script['filename'] ?? null,
            'hidden' => (bool) ($script['hidden'] ?? false),
            'supported_platforms' => $this->listOfStringsValue($script['supported_platforms'] ?? []),
            'run_as_user' => (bool) ($script['run_as_user'] ?? false),
            'env_vars' => $this->redactor->redactParams($this->listOfStringsValue($script['env_vars'] ?? [])),
        ];

        if ($includeBodyPlaceholder) {
            $body = is_string($script['script_body'] ?? null) ? $script['script_body'] : '';
            $mapped['script_body'] = self::SCRIPT_BODY_AUDIT_PLACEHOLDER;
            $mapped['script_body_length'] = mb_strlen($body);
            $mapped['script_body_withheld'] = true;
        }

        return $mapped;
    }

    private function scriptIsProtected(array $script): bool
    {
        return mb_strtolower((string) ($script['script_type'] ?? '')) !== 'userdefined';
    }

    /**
     * @return array{body?: array<string, mixed>, error?: string}
     */
    private function scriptBody(array $arguments, bool $requireCreate, ?array $script = null): array
    {
        $allowed = [
            'name',
            'description',
            'shell',
            'args',
            'category',
            'favorite',
            'script_body',
            'default_timeout',
            'syntax',
            'filename',
            'hidden',
            'supported_platforms',
            'run_as_user',
            'env_vars',
        ];
        $nonBody = $requireCreate
            ? ['reason']
            : ['reason', 'script_id', 'script_name'];
        $unsupported = array_values(array_diff(array_keys($arguments), array_merge($allowed, $nonBody)));
        if ($unsupported !== []) {
            return ['error' => 'Unsupported script fields: '.implode(', ', $unsupported).'.'];
        }

        if ($script !== null && $this->scriptIsProtected($script)) {
            return $this->protectedScriptBody($arguments);
        }

        $body = [];
        foreach (['name', 'description', 'category', 'syntax', 'filename'] as $key) {
            if (array_key_exists($key, $arguments)) {
                if ($arguments[$key] !== null && ! is_scalar($arguments[$key])) {
                    return ['error' => "{$key} must be a string or null."];
                }

                $body[$key] = $arguments[$key] === null ? null : trim((string) $arguments[$key]);
            }
        }

        if (array_key_exists('shell', $arguments)) {
            $shell = $this->enumValue($arguments['shell'], self::SCRIPT_SHELLS);
            if ($shell === null) {
                return ['error' => 'shell must be one of: '.implode(', ', self::SCRIPT_SHELLS).'.'];
            }
            $body['shell'] = $shell;
        }

        if (array_key_exists('script_body', $arguments)) {
            if (! is_string($arguments['script_body'])) {
                return ['error' => 'script_body must be a string.'];
            }
            $body['script_body'] = $arguments['script_body'];
        }

        foreach (['args', 'supported_platforms', 'env_vars'] as $key) {
            if (array_key_exists($key, $arguments)) {
                $list = $this->listOfStrings($arguments[$key]);
                if ($list === null) {
                    return ['error' => "{$key} must be a list of strings."];
                }
                $body[$key] = $list;
            }
        }

        foreach (['favorite', 'hidden', 'run_as_user'] as $key) {
            if (array_key_exists($key, $arguments)) {
                if (! is_bool($arguments[$key])) {
                    return ['error' => "{$key} must be a boolean."];
                }
                $body[$key] = $arguments[$key];
            }
        }

        if (array_key_exists('default_timeout', $arguments)) {
            $timeout = $this->positiveInteger($arguments['default_timeout']);
            if ($timeout === null) {
                return ['error' => 'default_timeout must be a positive integer.'];
            }
            $body['default_timeout'] = $timeout;
        }

        if ($requireCreate) {
            foreach (['name', 'shell', 'script_body'] as $required) {
                if (! array_key_exists($required, $body) || ($required !== 'script_body' && trim((string) $body[$required]) === '') || ($required === 'script_body' && $body[$required] === '')) {
                    return ['error' => "{$required} is required"];
                }
            }
        }

        return ['body' => $body];
    }

    /** @return array{body?: array<string, mixed>, error?: string} */
    private function protectedScriptBody(array $arguments): array
    {
        if (array_key_exists('favorite', $arguments)) {
            if (! is_bool($arguments['favorite'])) {
                return ['error' => 'favorite must be a boolean.'];
            }

            return ['body' => ['favorite' => $arguments['favorite']]];
        }

        if (array_key_exists('hidden', $arguments)) {
            if (! is_bool($arguments['hidden'])) {
                return ['error' => 'hidden must be a boolean.'];
            }

            return ['body' => ['hidden' => $arguments['hidden']]];
        }

        return ['error' => 'builtin/community scripts can only change favorite or hidden.'];
    }

    /** @return array<int, string>|null */
    private function listOfStrings(mixed $value): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return null;
        }

        $items = [];
        foreach ($value as $item) {
            if (! is_scalar($item)) {
                return null;
            }
            $items[] = (string) $item;
        }

        return $items;
    }

    /** @return array<int, string> */
    private function listOfStringsValue(mixed $value): array
    {
        return $this->listOfStrings($value) ?? [];
    }

    /** @return array<string, mixed> */
    private function mapAutomationPolicyForResponse(array $policy): array
    {
        $desc = isset($policy['desc']) && is_scalar($policy['desc'])
            ? (string) $policy['desc']
            : '';

        return [
            'policy_id' => $this->positiveInteger($policy['id'] ?? $policy['pk'] ?? null),
            'name' => (string) ($policy['name'] ?? ''),
            'desc' => $desc !== '' ? self::POLICY_DESC_PLACEHOLDER : null,
            'desc_length' => $desc !== '' ? mb_strlen($desc) : 0,
            'active' => (bool) ($policy['active'] ?? false),
            'enforced' => (bool) ($policy['enforced'] ?? false),
            'alert_template' => $policy['alert_template'] ?? null,
            'agents_count' => $this->positiveInteger($policy['agents_count'] ?? null),
            'default_server_policy' => (bool) ($policy['default_server_policy'] ?? $policy['is_default_server_policy'] ?? false),
            'default_workstation_policy' => (bool) ($policy['default_workstation_policy'] ?? $policy['is_default_workstation_policy'] ?? false),
        ];
    }

    /**
     * @return array{body?: array<string, mixed>, copy_policy_id?: int, error?: string}
     */
    private function automationPolicyBody(array $arguments, bool $requireCreate): array
    {
        $allowed = $requireCreate
            ? ['name', 'desc', 'active', 'enforced', 'copy_id']
            : ['name', 'desc', 'active', 'enforced'];
        $nonBody = $requireCreate
            ? ['reason']
            : ['reason', 'policy_id'];
        $unsupported = array_values(array_diff(array_keys($arguments), array_merge($allowed, $nonBody)));
        if ($unsupported !== []) {
            return ['error' => 'Unsupported automation policy fields: '.implode(', ', $unsupported).'.'];
        }

        $body = [];
        foreach (['name', 'desc'] as $key) {
            if (array_key_exists($key, $arguments)) {
                if ($arguments[$key] !== null && ! is_scalar($arguments[$key])) {
                    return ['error' => "{$key} must be a string or null."];
                }

                $body[$key] = $arguments[$key] === null ? null : trim((string) $arguments[$key]);
            }
        }

        foreach (['active', 'enforced'] as $key) {
            if (array_key_exists($key, $arguments)) {
                if (! is_bool($arguments[$key])) {
                    return ['error' => "{$key} must be a boolean."];
                }
                $body[$key] = $arguments[$key];
            }
        }

        $copyPolicyId = null;
        if (array_key_exists('copy_id', $arguments)) {
            $copyPolicyId = $this->positiveInteger($arguments['copy_id']);
            if ($copyPolicyId === null) {
                return ['error' => 'copy_id must be a positive integer.'];
            }
            $body['copyId'] = $copyPolicyId;
        }

        if ($requireCreate && (! isset($body['name']) || trim((string) $body['name']) === '')) {
            return ['error' => 'name is required'];
        }

        return ['body' => $body, 'copy_policy_id' => $copyPolicyId];
    }

    /**
     * @return array{policy?: array<string, mixed>, policy_id?: int, policy_name?: string, error?: string}
     */
    private function resolvedAutomationPolicy(array $arguments, string $tool, string $actorLabel, ?int $clientId = null): array
    {
        $policyId = $this->positiveInteger($arguments['policy_id'] ?? null);
        $contentHash = $this->contentHash($tool, $clientId, 'automation-policy', ['policy_id' => $policyId]);
        if ($policyId === null) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, 'policy_id is required.', $actorLabel);

            return ['error' => 'policy_id is required'];
        }

        try {
            $policy = $this->policyById($policyId);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical automation policy lookup');
            $this->auditAttempt($tool, 'error', $clientId, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        if ($policy === null) {
            $message = "Policy id {$policyId} was not found in Tactical getPolicies.";
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        return [
            'policy' => $policy,
            'policy_id' => $policyId,
            'policy_name' => (string) ($policy['name'] ?? $policyId),
        ];
    }

    /**
     * @return array{target_type?: string, target_id?: int|string, target_key?: string, label?: string, body?: array<string, mixed>, error?: string}
     */
    private function automationPolicyAssignment(array $arguments, int $clientId, int $policyId): array
    {
        $unsupported = $this->unsupportedAutomationPolicyAssignmentFields($arguments);
        if ($unsupported !== []) {
            return ['error' => 'Unsupported automation policy assignment fields: '.implode(', ', $unsupported).'.'];
        }

        $targetType = $this->enumValue($arguments['target_type'] ?? null, ['client', 'site', 'agent']);
        if ($targetType === null) {
            return ['error' => 'target_type must be one of: client, site, agent'];
        }

        $body = [];
        if (array_key_exists('block_policy_inheritance', $arguments)) {
            if (! is_bool($arguments['block_policy_inheritance'])) {
                return ['error' => 'block_policy_inheritance must be a boolean when supplied.'];
            }
            $body['block_policy_inheritance'] = $arguments['block_policy_inheritance'];
        }

        if ($targetType === 'agent') {
            $asset = $this->resolveAsset($arguments, $clientId);
            if (is_array($asset)) {
                return ['error' => $asset['error']];
            }
            if ($error = $this->linkedAgentError($asset)) {
                return ['error' => $error];
            }

            $body = ['policy' => $policyId] + $body;

            return [
                'target_type' => 'agent',
                'target_id' => (string) $asset->tacticalAsset->agent_id,
                'target_key' => 'agent-'.$asset->id,
                'label' => 'agent '.$this->targetHostname($asset),
                'body' => $body,
            ];
        }

        $policyKind = $this->enumValue($arguments['policy_kind'] ?? null, ['workstation', 'server']);
        if ($policyKind === null) {
            return ['error' => 'policy_kind must be one of: workstation, server for client/site assignment'];
        }
        $body = [$policyKind.'_policy' => $policyId] + $body;

        $client = Client::find($clientId);
        if (! $client) {
            return ['error' => 'Client not found'];
        }

        $target = $this->tacticalClientSiteTarget($client, $targetType);
        if (isset($target['error'])) {
            return ['error' => $target['error']];
        }

        return [
            'target_type' => $targetType,
            'target_id' => $target['id'],
            'target_key' => $targetType.'-'.$target['id'],
            'label' => $target['label'],
            'body' => $body,
        ];
    }

    /** @return array{id?: int, label?: string, error?: string} */
    private function tacticalClientSiteTarget(Client $client, string $targetType): array
    {
        $siteKey = is_string($client->tactical_site_id) ? trim($client->tactical_site_id) : '';
        if ($siteKey === '' || ! str_contains($siteKey, '|')) {
            return ['error' => 'Client has no Tactical site mapping'];
        }

        [$clientName, $siteName] = array_pad(explode('|', $siteKey, 2), 2, 'Main');
        $clientName = trim($clientName);
        $siteName = trim($siteName) ?: 'Main';

        try {
            $clients = $this->client->getClients();
        } catch (TacticalClientException) {
            return ['error' => 'Could not read Tactical clients/sites to resolve policy assignment target; no assignment was sent.'];
        }

        foreach ($clients as $candidate) {
            if (! is_array($candidate) || strcasecmp((string) ($candidate['name'] ?? ''), $clientName) !== 0) {
                continue;
            }

            $upstreamClientId = $this->positiveInteger($candidate['id'] ?? null);
            if ($targetType === 'client') {
                return $upstreamClientId !== null
                    ? ['id' => $upstreamClientId, 'label' => "Tactical client {$clientName}"]
                    : ['error' => 'Matched Tactical client has no numeric id; no assignment was sent.'];
            }

            foreach (($candidate['sites'] ?? []) as $site) {
                if (! is_array($site) || strcasecmp((string) ($site['name'] ?? ''), $siteName) !== 0) {
                    continue;
                }

                $siteId = $this->positiveInteger($site['id'] ?? null);

                return $siteId !== null
                    ? ['id' => $siteId, 'label' => "Tactical site {$clientName}|{$siteName}"]
                    : ['error' => 'Matched Tactical site has no numeric id; no assignment was sent.'];
            }

            return ['error' => "Tactical site {$clientName}|{$siteName} was not found; no assignment was sent."];
        }

        return ['error' => "Tactical client {$clientName} was not found; no assignment was sent."];
    }

    /** @return array{task?: array<string, mixed>, task_id?: int, task_name?: string, error?: string} */
    private function resolvedTask(array $arguments, string $tool, string $actorLabel, ?int $clientId = null): array
    {
        $taskId = $this->positiveInteger($arguments['task_id'] ?? null);
        $contentHash = $this->contentHash($tool, $clientId, 'task', ['task_id' => $taskId]);
        if ($taskId === null) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, 'task_id is required.', $actorLabel);

            return ['error' => 'task_id is required'];
        }

        try {
            $task = $this->taskById($this->client->getTasks(), $taskId);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical task lookup');
            $this->auditAttempt($tool, 'error', $clientId, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        if ($task === null) {
            $message = "Task id {$taskId} was not found in Tactical getTasks.";
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        return [
            'task' => $task,
            'task_id' => $taskId,
            'task_name' => (string) ($task['name'] ?? $taskId),
        ];
    }

    /** @return array{policy?: array<string, mixed>, policy_id?: int, policy_name?: string, task?: array<string, mixed>, task_id?: int, task_name?: string, error?: string} */
    private function resolvedPolicyTask(array $arguments, string $tool, string $actorLabel, ?int $clientId = null): array
    {
        $resolvedPolicy = $this->resolvedAutomationPolicy($arguments, $tool, $actorLabel, $clientId);
        if (isset($resolvedPolicy['error'])) {
            return ['error' => $resolvedPolicy['error']];
        }

        $taskId = $this->positiveInteger($arguments['task_id'] ?? null);
        $contentHash = $this->contentHash($tool, $clientId, 'policy-task', [
            'policy_id' => $resolvedPolicy['policy_id'] ?? null,
            'task_id' => $taskId,
        ]);
        if ($taskId === null) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, 'task_id is required.', $actorLabel);

            return ['error' => 'task_id is required'];
        }

        try {
            $task = $this->taskById($this->client->getPolicyTasks((int) $resolvedPolicy['policy_id']), $taskId);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical policy task lookup');
            $this->auditAttempt($tool, 'error', $clientId, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        if ($task === null) {
            $message = "Task id {$taskId} was not found in Tactical policy {$resolvedPolicy['policy_id']} tasks.";
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        return $resolvedPolicy + [
            'task' => $task,
            'task_id' => $taskId,
            'task_name' => (string) ($task['name'] ?? $taskId),
        ];
    }

    /** @return array{asset?: Asset, task?: array<string, mixed>, task_id?: int, error?: string} */
    private function resolvedAgentTask(array $arguments, int $clientId, string $tool, string $actorLabel): array
    {
        $asset = $this->resolveAsset($arguments, $clientId);
        if (is_array($asset)) {
            $this->auditAttempt($tool, 'rejected', $clientId, $this->contentHash($tool, $clientId, 'agent-task', $arguments), $asset['error'], $actorLabel);

            return ['error' => $asset['error']];
        }
        if ($error = $this->linkedAgentError($asset)) {
            $this->auditAttempt($tool, 'rejected', $clientId, $this->contentHash($tool, $clientId, 'agent-task', $arguments), $error, $actorLabel);

            return ['error' => $error];
        }

        $taskId = $this->positiveInteger($arguments['task_id'] ?? null);
        $contentHash = $this->contentHash($tool, $clientId, 'agent-'.$asset->id.'-task', ['task_id' => $taskId]);
        if ($taskId === null) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, 'task_id is required.', $actorLabel);

            return ['error' => 'task_id is required'];
        }

        try {
            $task = $this->taskById($this->client->getAgentTasks((string) $asset->tacticalAsset->agent_id), $taskId);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical agent task lookup');
            $this->auditAttempt($tool, 'error', $clientId, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        if ($task === null) {
            $message = "Task id {$taskId} was not found in this PSA-derived Tactical agent task list.";
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        return ['asset' => $asset, 'task' => $task, 'task_id' => $taskId];
    }

    /** @param array<int, mixed> $tasks */
    private function taskById(array $tasks, int $taskId): ?array
    {
        foreach ($tasks as $task) {
            if (is_array($task) && (int) ($task['id'] ?? 0) === $taskId) {
                return $task;
            }
        }

        return null;
    }

    /** @param array<int, mixed> $tasks */
    private function mapTasksForResponse(array $tasks): array
    {
        return array_values(array_map(
            fn (array $task): array => $this->mapTaskForResponse($task),
            array_filter($tasks, 'is_array'),
        ));
    }

    /** @return array<string, mixed> */
    private function mapTaskForResponse(array $task): array
    {
        $actions = is_array($task['actions'] ?? null) ? $task['actions'] : [];

        return [
            'task_id' => $this->positiveInteger($task['id'] ?? $task['pk'] ?? null),
            'name' => (string) ($task['name'] ?? ''),
            'agent' => $task['agent'] ?? null,
            'policy' => $task['policy'] ?? null,
            'enabled' => (bool) ($task['enabled'] ?? false),
            'task_type' => (string) ($task['task_type'] ?? ''),
            'schedule' => $task['schedule'] ?? null,
            'continue_on_error' => (bool) ($task['continue_on_error'] ?? false),
            'alert_severity' => $task['alert_severity'] ?? null,
            'email_alert' => (bool) ($task['email_alert'] ?? false),
            'text_alert' => (bool) ($task['text_alert'] ?? false),
            'dashboard_alert' => (bool) ($task['dashboard_alert'] ?? false),
            'actions_count' => count($actions),
            'actions' => $this->mapTaskActionsForResponse($actions),
            'task_result' => $this->mapTaskResultForResponse($task['task_result'] ?? []),
        ];
    }

    /** @param array<int, mixed> $actions */
    private function mapTaskActionsForResponse(array $actions): array
    {
        $mapped = [];
        foreach ($actions as $action) {
            if (! is_array($action)) {
                continue;
            }

            $type = mb_strtolower((string) ($action['type'] ?? ''));
            if ($type === 'cmd') {
                $command = is_string($action['command'] ?? null) ? $action['command'] : '';
                $mapped[] = [
                    'type' => 'cmd',
                    'shell' => $action['shell'] ?? null,
                    'command' => self::TASK_COMMAND_AUDIT_PLACEHOLDER,
                    'command_length' => mb_strlen($command),
                    'timeout' => $this->positiveInteger($action['timeout'] ?? null),
                ];

                continue;
            }

            if ($type === 'script') {
                $args = is_array($action['script_args'] ?? null) ? $action['script_args'] : [];
                $mapped[] = [
                    'type' => 'script',
                    'script_name' => $action['name'] ?? $action['script_name'] ?? null,
                    'script_args' => self::TASK_SCRIPT_ARGS_AUDIT_PLACEHOLDER,
                    'script_args_count' => count($args),
                    'timeout' => $this->positiveInteger($action['timeout'] ?? null),
                ];
            }
        }

        return $mapped;
    }

    private function mapTaskResultForResponse(mixed $taskResult): array
    {
        if (! is_array($taskResult) || $taskResult === []) {
            return [];
        }

        return [
            'status' => $taskResult['status'] ?? null,
            'sync_status' => $taskResult['sync_status'] ?? null,
            'run_status' => $taskResult['run_status'] ?? null,
            'retcode' => $taskResult['retcode'] ?? null,
            'last_run' => $taskResult['last_run'] ?? null,
            'stdout_withheld' => array_key_exists('stdout', $taskResult),
            'stderr_withheld' => array_key_exists('stderr', $taskResult),
        ];
    }

    /**
     * @return array{target_type?: string, target_id?: int|string, target_key?: string, label?: string, body?: array<string, mixed>, policy_name?: string, hostname?: string, error?: string}
     */
    private function checkTarget(array $arguments, ?int $clientId, string $tool, string $actorLabel): array
    {
        $policyProvided = array_key_exists('policy_id', $arguments);
        $endpointProvided = array_key_exists('asset_id', $arguments) || trim((string) ($arguments['hostname'] ?? '')) !== '';

        if ($policyProvided && $endpointProvided) {
            return ['error' => 'Name exactly one target for the check: policy_id or a PSA-derived agent, not both.'];
        }

        if (! $policyProvided && ! $endpointProvided) {
            return ['error' => 'policy_id, asset_id, or hostname is required'];
        }

        if ($policyProvided) {
            $resolvedPolicy = $this->resolvedAutomationPolicy($arguments, $tool, $actorLabel);
            if (isset($resolvedPolicy['error'])) {
                return ['error' => $resolvedPolicy['error']];
            }

            return [
                'target_type' => 'policy',
                'target_id' => (int) $resolvedPolicy['policy_id'],
                'target_key' => 'policy-'.$resolvedPolicy['policy_id'].'-check',
                'label' => "policy '{$resolvedPolicy['policy_name']}'",
                'policy_name' => (string) $resolvedPolicy['policy_name'],
                'body' => ['policy' => (int) $resolvedPolicy['policy_id']],
            ];
        }

        if ($clientId === null) {
            return ['error' => $tool === 'tactical_create_check' ? 'client_id is required when creating an agent check' : 'client_id is required for a check on an agent'];
        }

        $asset = $this->resolveAsset($arguments, $clientId);
        if (is_array($asset)) {
            return ['error' => $asset['error']];
        }

        if ($error = $this->linkedAgentError($asset)) {
            return ['error' => $error];
        }

        $agentId = (string) $asset->tacticalAsset->agent_id;

        return [
            'target_type' => 'agent',
            'target_id' => $agentId,
            'target_key' => 'agent-'.$asset->id.'-check',
            'label' => 'agent '.$this->targetHostname($asset),
            'hostname' => $this->targetHostname($asset),
            // psa-0pb9m: the agent's platform (null when unknown) so the
            // create path can refuse scripts that cannot run on it.
            'platform' => $asset->tacticalAsset->platform(),
            'body' => ['agent' => $agentId],
        ];
    }

    /** @return array{body?: array<string, mixed>, error?: string} */
    private function checkBody(array $arguments): array
    {
        $allowed = [
            'check_type',
            'name',
            'fails_b4_alert',
            'timeout',
            'run_interval',
            'script_args',
            'env_vars',
            'success_return_codes',
            'info_return_codes',
            'warning_return_codes',
            'email_alert',
            'text_alert',
            'dashboard_alert',
            'alert_severity',
        ];
        $nonBody = [
            'reason',
            'client_id',
            'policy_id',
            'asset_id',
            'hostname',
            'confirm_policy_name',
            'confirm_hostname',
            'script_id',
            'script_name',
        ];
        $unsupported = array_values(array_diff(array_keys($arguments), array_merge($allowed, $nonBody)));
        if ($unsupported !== []) {
            return ['error' => 'Unsupported check fields: '.implode(', ', $unsupported).'.'];
        }

        $checkType = $this->enumValue($arguments['check_type'] ?? 'script', ['script']);
        if ($checkType === null) {
            return ['error' => 'check_type must be script.'];
        }

        $body = ['check_type' => $checkType];
        if (array_key_exists('name', $arguments)) {
            if (! is_scalar($arguments['name']) || trim((string) $arguments['name']) === '') {
                return ['error' => 'name must be a non-empty string.'];
            }
            $body['name'] = trim((string) $arguments['name']);
        }

        $failsBeforeAlert = array_key_exists('fails_b4_alert', $arguments)
            ? $this->positiveInteger($arguments['fails_b4_alert'])
            : 1;
        if ($failsBeforeAlert === null) {
            return ['error' => 'fails_b4_alert must be a positive integer.'];
        }
        $body['fails_b4_alert'] = $failsBeforeAlert;

        foreach (['timeout', 'run_interval'] as $key) {
            if (array_key_exists($key, $arguments)) {
                $value = $this->positiveInteger($arguments[$key]);
                if ($value === null) {
                    return ['error' => "{$key} must be a positive integer."];
                }
                $body[$key] = $value;
            }
        }

        foreach (['script_args', 'env_vars'] as $key) {
            if (array_key_exists($key, $arguments)) {
                $value = $this->listOfStrings($arguments[$key]);
                if ($value === null) {
                    return ['error' => "{$key} must be a list of strings."];
                }
                $body[$key] = $value;
            }
        }

        foreach (['success_return_codes' => [0], 'info_return_codes' => [], 'warning_return_codes' => []] as $key => $default) {
            if (array_key_exists($key, $arguments)) {
                $codes = $this->returnCodeList($arguments[$key], $key);
                if (isset($codes['error'])) {
                    return ['error' => $codes['error']];
                }
                $body[$key] = $codes['values'];

                continue;
            }

            $body[$key] = $default;
        }

        foreach (['email_alert', 'text_alert', 'dashboard_alert'] as $key) {
            if (array_key_exists($key, $arguments)) {
                if (! is_bool($arguments[$key])) {
                    return ['error' => "{$key} must be a boolean."];
                }
                $body[$key] = $arguments[$key];
            }
        }

        if (array_key_exists('alert_severity', $arguments)) {
            $severity = $this->enumValue($arguments['alert_severity'], self::TASK_ALERT_SEVERITIES);
            if ($severity === null) {
                return ['error' => 'alert_severity must be one of: '.implode(', ', self::TASK_ALERT_SEVERITIES).'.'];
            }
            $body['alert_severity'] = $severity;
        }

        return ['body' => $body];
    }

    /**
     * @return array{values?: array<int, int>, error?: string}
     */
    private function returnCodeList(mixed $value, string $field): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return ['error' => "{$field} must be a list of non-negative integers."];
        }

        $codes = [];
        foreach ($value as $code) {
            $integer = $this->nonNegativeInteger($code);
            if ($integer === null) {
                return ['error' => "{$field} must be a list of non-negative integers."];
            }
            $codes[] = $integer;
        }

        return ['values' => array_values(array_unique($codes))];
    }

    /** @param array<string, mixed> $target */
    private function createdCheckId(array $target, array $payload): ?int
    {
        try {
            $checks = ($target['target_type'] ?? null) === 'policy'
                ? $this->client->getPolicyChecks((int) $target['target_id'])
                : $this->client->getAgentChecks((string) $target['target_id']);
        } catch (TacticalClientException) {
            return null;
        }

        $matches = [];
        foreach ($checks as $check) {
            if (is_array($check) && $this->checkMatchesPayload($check, $payload)) {
                $matches[] = $check;
            }
        }

        usort($matches, fn (array $a, array $b): int => ($this->checkId($b) ?? 0) <=> ($this->checkId($a) ?? 0));

        return isset($matches[0]) ? $this->checkId($matches[0]) : null;
    }

    /** @param array<string, mixed> $check */
    private function checkMatchesPayload(array $check, array $payload): bool
    {
        if ((string) ($check['check_type'] ?? '') !== (string) ($payload['check_type'] ?? '')) {
            return false;
        }

        if ($this->checkScriptId($check['script'] ?? null) !== $this->positiveInteger($payload['script'] ?? null)) {
            return false;
        }

        if (isset($payload['name'])) {
            if (! is_scalar($check['name'] ?? null)) {
                return false;
            }
            if (strcasecmp((string) $payload['name'], (string) $check['name']) !== 0) {
                return false;
            }
        }

        return true;
    }

    private function policyCheckById(int $policyId, int $checkId): ?array
    {
        foreach ($this->client->getPolicyChecks($policyId) as $check) {
            if (is_array($check) && $this->checkId($check) === $checkId) {
                return $check;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $check */
    private function checkId(array $check): ?int
    {
        return $this->positiveInteger($check['id'] ?? $check['pk'] ?? null);
    }

    private function checkScriptId(mixed $script): ?int
    {
        if (is_array($script)) {
            return $this->positiveInteger($script['id'] ?? $script['pk'] ?? null);
        }

        return $this->positiveInteger($script);
    }

    /**
     * @return array{body?: array<string, mixed>, error?: string}
     */
    private function taskBody(array $arguments, bool $requireCreate, array $nonBody, bool $allowAssignedCheck = false): array
    {
        $allowed = [
            'name',
            'enabled',
            'continue_on_error',
            'alert_severity',
            'email_alert',
            'text_alert',
            'dashboard_alert',
            'collector_all_output',
            'task_type',
            'run_time_date',
            'expire_date',
            'daily_interval',
            'weekly_interval',
            'run_time_bit_weekdays',
            'monthly_months_of_year',
            'monthly_days_of_month',
            'monthly_weeks_of_month',
            'task_repetition_duration',
            'task_repetition_interval',
            'stop_task_at_duration_end',
            'random_task_delay',
            'remove_if_not_scheduled',
            'run_asap_after_missed',
            'task_instance_policy',
            'task_supported_platforms',
            'actions',
        ];
        if ($allowAssignedCheck) {
            $allowed[] = 'assigned_check';
        }
        $unsupported = array_values(array_diff(array_keys($arguments), array_merge($allowed, $nonBody)));
        if ($unsupported !== []) {
            return ['error' => 'Unsupported task fields: '.implode(', ', $unsupported).'.'];
        }

        $scheduleFields = [
            'run_time_date',
            'expire_date',
            'daily_interval',
            'weekly_interval',
            'run_time_bit_weekdays',
            'monthly_months_of_year',
            'monthly_days_of_month',
            'monthly_weeks_of_month',
            'task_repetition_duration',
            'task_repetition_interval',
            'stop_task_at_duration_end',
            'random_task_delay',
            'remove_if_not_scheduled',
            'run_asap_after_missed',
            'task_instance_policy',
        ];
        if (! $requireCreate && ! array_key_exists('task_type', $arguments) && array_intersect(array_keys($arguments), $scheduleFields) !== []) {
            return ['error' => 'include task_type when changing schedule fields; omit schedule fields for metadata-only edits so Tactical preserves the existing schedule.'];
        }

        $body = [];
        if (array_key_exists('name', $arguments)) {
            if (! is_scalar($arguments['name']) || trim((string) $arguments['name']) === '') {
                return ['error' => 'name must be a non-empty string.'];
            }
            $body['name'] = trim((string) $arguments['name']);
        }

        foreach (['enabled', 'continue_on_error', 'email_alert', 'text_alert', 'dashboard_alert', 'collector_all_output', 'stop_task_at_duration_end', 'remove_if_not_scheduled', 'run_asap_after_missed'] as $key) {
            if (array_key_exists($key, $arguments)) {
                if (! is_bool($arguments[$key])) {
                    return ['error' => "{$key} must be a boolean."];
                }
                $body[$key] = $arguments[$key];
            }
        }

        if (array_key_exists('alert_severity', $arguments)) {
            $severity = $this->enumValue($arguments['alert_severity'], self::TASK_ALERT_SEVERITIES);
            if ($severity === null) {
                return ['error' => 'alert_severity must be one of: '.implode(', ', self::TASK_ALERT_SEVERITIES).'.'];
            }
            $body['alert_severity'] = $severity;
        }

        $taskType = null;
        if (array_key_exists('task_type', $arguments)) {
            $taskType = $this->enumValue($arguments['task_type'], self::TASK_TYPES);
            if ($taskType === null) {
                return ['error' => 'task_type must be one of: '.implode(', ', self::TASK_TYPES).'.'];
            }
            $body['task_type'] = $taskType;
        }

        $assignedCheck = null;
        if (array_key_exists('assigned_check', $arguments)) {
            if (! $allowAssignedCheck) {
                return ['error' => 'assigned_check is only supported by tactical_create_policy_task checkfailure tasks.'];
            }
            $assignedCheck = $this->positiveInteger($arguments['assigned_check']);
            if ($assignedCheck === null) {
                return ['error' => 'assigned_check must be a positive integer.'];
            }
            $body['assigned_check'] = $assignedCheck;
        }

        if ($taskType === 'checkfailure' && $assignedCheck === null) {
            return ['error' => "assigned_check is required for task_type 'checkfailure'."];
        }
        if ($assignedCheck !== null && $taskType !== 'checkfailure') {
            return ['error' => "assigned_check is only valid for task_type 'checkfailure'."];
        }

        foreach (['run_time_date', 'expire_date'] as $key) {
            if (array_key_exists($key, $arguments)) {
                if ($arguments[$key] !== null && ! is_scalar($arguments[$key])) {
                    return ['error' => "{$key} must be a string or null."];
                }
                $body[$key] = $arguments[$key] === null ? null : trim((string) $arguments[$key]);
            }
        }

        foreach (['task_repetition_duration', 'task_repetition_interval', 'random_task_delay'] as $key) {
            if (array_key_exists($key, $arguments)) {
                if ($arguments[$key] === null) {
                    $body[$key] = null;

                    continue;
                }
                if (! is_scalar($arguments[$key])) {
                    return ['error' => "{$key} must be a string or null."];
                }
                $normalized = $this->tacticalDuration((string) $arguments[$key]);
                if ($normalized === null) {
                    return ['error' => "{$key} must be a Tactical duration like '30m', '4h', or '1d2h' — d/h/m/s components in order, max 10 chars, and a days component needs a following time component. ISO-8601 'PT…' values are not accepted: Tactical prefixes the stored string into ISO at delivery time, so an ISO input corrupts the agent schedule payload and the task is silently never delivered."];
                }
                $body[$key] = $normalized;
            }
        }

        foreach (['daily_interval', 'weekly_interval', 'run_time_bit_weekdays', 'monthly_months_of_year', 'monthly_days_of_month', 'monthly_weeks_of_month', 'task_instance_policy'] as $key) {
            if (array_key_exists($key, $arguments)) {
                $value = $this->positiveInteger($arguments[$key]);
                if ($value === null) {
                    return ['error' => "{$key} must be a positive integer."];
                }
                $body[$key] = $value;
            }
        }

        if (array_key_exists('task_supported_platforms', $arguments)) {
            $platforms = $this->enumList($arguments['task_supported_platforms'], self::TASK_SUPPORTED_PLATFORMS);
            if ($platforms === null || $platforms === []) {
                return ['error' => 'task_supported_platforms must contain one or more of: '.implode(', ', self::TASK_SUPPORTED_PLATFORMS).'.'];
            }
            $body['task_supported_platforms'] = $platforms;
        }

        if (array_key_exists('actions', $arguments)) {
            $actions = $this->taskActions($arguments['actions']);
            if (isset($actions['error'])) {
                return ['error' => $actions['error']];
            }
            $body['actions'] = $actions['actions'];
        }

        if ($requireCreate) {
            if (! isset($body['name'])) {
                return ['error' => 'name is required'];
            }
            if ($taskType === null) {
                return ['error' => 'task_type is required'];
            }
            if (($body['actions'] ?? []) === []) {
                return ['error' => 'actions must contain at least one action'];
            }
        }

        if ($taskType !== null) {
            if ($error = $this->taskScheduleError($taskType, $body)) {
                return ['error' => $error];
            }
        }

        return ['body' => $body];
    }

    /**
     * @return array{actions?: array<int, array<string, mixed>>, error?: string}
     */
    private function taskActions(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value) || $value === []) {
            return ['error' => 'actions must be a non-empty list.'];
        }

        $actions = [];
        foreach ($value as $index => $action) {
            if (! is_array($action)) {
                return ['error' => "actions[{$index}] must be an object."];
            }

            $type = $this->enumValue($action['type'] ?? null, ['script', 'cmd']);
            if ($type === null) {
                return ['error' => "actions[{$index}].type must be one of: script, cmd."];
            }

            if ($type === 'script') {
                $unsupported = array_values(array_diff(array_keys($action), ['type', 'script_id', 'script_name', 'script_args', 'timeout']));
                if (in_array('script', $unsupported, true)) {
                    return ['error' => "actions[{$index}] script action must use script_id or script_name; caller-supplied upstream script ids are not accepted."];
                }
                if ($unsupported !== []) {
                    return ['error' => "Unsupported script action fields at actions[{$index}]: ".implode(', ', $unsupported).'.'];
                }

                $resolved = $this->resolvedScript([
                    'script_id' => $action['script_id'] ?? null,
                    'script_name' => $action['script_name'] ?? null,
                ], 'tactical_task_action_script_lookup', 'task action resolver');
                if (isset($resolved['error'])) {
                    return ['error' => $resolved['error']];
                }

                $scriptArgs = $this->listOfStrings($action['script_args'] ?? null);
                if ($scriptArgs === null) {
                    return ['error' => "actions[{$index}].script_args must be a list of strings."];
                }
                $timeout = $this->positiveInteger($action['timeout'] ?? null);
                if ($timeout === null) {
                    return ['error' => "actions[{$index}].timeout must be a positive integer."];
                }

                $actions[] = [
                    'type' => 'script',
                    'script' => (int) $resolved['script_id'],
                    'name' => (string) $resolved['script_name'],
                    'script_args' => $scriptArgs,
                    'timeout' => $timeout,
                ];

                continue;
            }

            $unsupported = array_values(array_diff(array_keys($action), ['type', 'shell', 'command', 'timeout']));
            if ($unsupported !== []) {
                return ['error' => "Unsupported cmd action fields at actions[{$index}]: ".implode(', ', $unsupported).'.'];
            }

            $shell = $this->enumValue($action['shell'] ?? null, self::SCRIPT_SHELLS);
            if ($shell === null) {
                return ['error' => "actions[{$index}].shell must be one of: ".implode(', ', self::SCRIPT_SHELLS).'.'];
            }
            if (! is_scalar($action['command'] ?? null) || trim((string) $action['command']) === '') {
                return ['error' => "actions[{$index}].command must be a non-empty string."];
            }
            $timeout = $this->positiveInteger($action['timeout'] ?? null);
            if ($timeout === null) {
                return ['error' => "actions[{$index}].timeout must be a positive integer."];
            }

            $actions[] = [
                'type' => 'cmd',
                'shell' => $shell,
                'command' => (string) $action['command'],
                'timeout' => $timeout,
            ];
        }

        return ['actions' => $actions];
    }

    /** @param array<int, string> $allowed */
    private function enumList(mixed $value, array $allowed): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return null;
        }

        $items = [];
        foreach ($value as $item) {
            $normalized = $this->enumValue($item, $allowed);
            if ($normalized === null) {
                return null;
            }
            $items[] = $normalized;
        }

        return array_values(array_unique($items));
    }

    /** @param array<string, mixed> $body */
    private function taskScheduleError(string $taskType, array $body): ?string
    {
        if (in_array($taskType, ['daily', 'weekly', 'monthly', 'monthlydow', 'runonce'], true) && empty($body['run_time_date'])) {
            return "run_time_date is required for task_type '{$taskType}'";
        }
        if ($taskType === 'daily' && empty($body['daily_interval'])) {
            return "daily_interval is required for task_type 'daily'";
        }
        if ($taskType === 'weekly' && (empty($body['weekly_interval']) || empty($body['run_time_bit_weekdays']))) {
            return "weekly_interval and run_time_bit_weekdays are required for task_type 'weekly'";
        }
        if ($taskType === 'monthly' && (empty($body['monthly_months_of_year']) || empty($body['monthly_days_of_month']))) {
            return "monthly_months_of_year and monthly_days_of_month are required for task_type 'monthly'";
        }
        if ($taskType === 'monthlydow' && (empty($body['monthly_months_of_year']) || empty($body['monthly_weeks_of_month']) || empty($body['run_time_bit_weekdays']))) {
            return "monthly_months_of_year, monthly_weeks_of_month, and run_time_bit_weekdays are required for task_type 'monthlydow'";
        }

        return null;
    }

    private function policyNameConfirmed(array $arguments, string $policyName): bool
    {
        $typed = trim((string) ($arguments['confirm_policy_name'] ?? ''));

        return $typed !== '' && strcasecmp($typed, $policyName) === 0;
    }

    private function targetHostnameConfirmed(array $arguments, string $hostname): bool
    {
        $typed = trim((string) ($arguments['confirm_hostname'] ?? ''));

        return $typed !== '' && strcasecmp($typed, $hostname) === 0;
    }

    private function hostnameConfirmed(array $arguments, Asset $asset): bool
    {
        $typed = trim((string) ($arguments['confirm_hostname'] ?? ''));

        return $typed !== '' && strcasecmp($typed, $this->targetHostname($asset)) === 0;
    }

    private function taskNameConfirmed(array $arguments, string $taskName): bool
    {
        $typed = trim((string) ($arguments['confirm_task_name'] ?? ''));

        return $typed !== '' && strcasecmp($typed, $taskName) === 0;
    }

    /** @param array<string, mixed> $resolved */
    private function policyTaskRunAllConfirmationError(array $arguments, array $resolved): ?string
    {
        if (strcasecmp(trim((string) ($arguments['confirm_policy_name'] ?? '')), (string) ($resolved['policy_name'] ?? '')) !== 0) {
            return 'The typed policy name does not match this Tactical automation policy.';
        }
        if (! $this->taskNameConfirmed($arguments, (string) ($resolved['task_name'] ?? ''))) {
            return 'The typed task name does not match this Tactical policy task.';
        }
        if (mb_strtolower(trim((string) ($arguments['confirm_run_all'] ?? ''))) !== self::TASK_RUN_ALL_CONFIRMATION) {
            return "confirm_run_all must exactly be '".self::TASK_RUN_ALL_CONFIRMATION."'.";
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function executePolicyTaskRunAll(
        string $tool,
        array $arguments,
        ?int $clientId,
        string $actorLabel,
        ?TechnicianRun $run = null,
        ?int $approverId = null,
    ): array {
        $resolved = $this->resolvedPolicyTask($arguments, $tool, $actorLabel, $clientId);
        $contentHash = $run?->content_hash ?? $this->contentHash($tool, $clientId, 'policy-task-run-all', [
            'policy_id' => $resolved['policy_id'] ?? null,
            'task_id' => $resolved['task_id'] ?? null,
        ]);
        if (isset($resolved['error'])) {
            return ['error' => $resolved['error']];
        }
        if ($error = $this->policyTaskRunAllConfirmationError($arguments, $resolved)) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, $error, $actorLabel, $run?->id, $approverId);

            return ['error' => $error];
        }

        if ($run === null) {
            if ($this->alreadyExecuted($tool, $clientId, $contentHash)) {
                $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Duplicate policy task all-agents run suppressed; no task run was sent.', $actorLabel);

                return ['success' => true, 'idempotent' => true, 'message' => 'Already ran this Tactical policy task for all affected agents recently; no task run was sent.'];
            }
            if ($this->cooldownActive($tool, $clientId, self::COOLDOWNS[$tool])) {
                $this->auditAttempt($tool, 'blocked', $clientId, $contentHash, 'Policy task all-agents run cooldown active; no task run was sent.', $actorLabel);

                return ['error' => 'tactical_run_policy_task_all cooldown active; no task run was sent.'];
            }
        }

        try {
            $result = $this->client->runPolicyTask((int) $resolved['task_id']);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical policy task all-agents run');
            $this->auditAttempt($tool, 'error', $clientId, $contentHash, $message, $actorLabel, $run?->id, $approverId);

            return ['error' => $message];
        }

        $this->auditAttempt($tool, 'executed', $clientId, $contentHash, "Ran Tactical policy task '{$resolved['task_name']}' for ALL affected agents under policy '{$resolved['policy_name']}'.", $actorLabel, $run?->id, $approverId);

        return ['success' => true, 'policy_id' => $resolved['policy_id'], 'policy_name' => $resolved['policy_name'], 'task_id' => $resolved['task_id'], 'task_name' => $resolved['task_name'], 'message' => is_scalar($result) ? (string) $result : 'Tactical policy task queued for all affected agents.'];
    }

    /** @return array<string, mixed> */
    private function safeTaskHashParams(array $arguments): array
    {
        $safe = $arguments;
        if (isset($safe['actions']) && is_array($safe['actions'])) {
            $safe['actions_count'] = count($safe['actions']);
            $safe['action_types'] = array_values(array_filter(array_map(
                fn (mixed $action): ?string => is_array($action) && is_scalar($action['type'] ?? null) ? (string) $action['type'] : null,
                $safe['actions'],
            )));
            unset($safe['actions']);
        }

        return $safe;
    }

    /** @return array<int, string> */
    private function unsupportedAutomationPolicyAssignmentFields(array $arguments): array
    {
        $allowed = ['client_id', 'reason', 'policy_id', 'target_type', 'policy_kind', 'block_policy_inheritance', 'asset_id', 'hostname'];

        return array_values(array_diff(array_keys($arguments), $allowed));
    }

    /** @return array{body?: array<string, mixed>, error?: string} */
    private function patchPolicyBody(array $arguments, bool $includePolicy): array
    {
        $allowed = [
            'critical',
            'important',
            'moderate',
            'low',
            'other',
            'run_time_hour',
            'run_time_frequency',
            'run_time_days',
            'run_time_day',
            'reboot_after_install',
            'reprocess_failed_inherit',
            'reprocess_failed',
            'reprocess_failed_times',
            'email_if_fail',
        ];
        $nonBody = ['client_id', 'reason', 'policy_id', 'confirm_policy_name', 'ticket_id'];
        $unsupported = array_values(array_diff(array_keys($arguments), array_merge($allowed, $nonBody)));
        if ($unsupported !== []) {
            return ['error' => 'Unsupported patch policy fields: '.implode(', ', $unsupported).'.'];
        }

        $body = [];
        foreach (['critical', 'important', 'moderate', 'low', 'other'] as $key) {
            if (array_key_exists($key, $arguments)) {
                $value = $this->enumValue($arguments[$key], self::PATCH_APPROVAL_VALUES);
                if ($value === null) {
                    return ['error' => "{$key} must be one of: ".implode(', ', self::PATCH_APPROVAL_VALUES).'.'];
                }
                $body[$key] = $value;
            }
        }

        if (array_key_exists('run_time_frequency', $arguments)) {
            $value = $this->enumValue($arguments['run_time_frequency'], self::PATCH_FREQUENCIES);
            if ($value === null) {
                return ['error' => 'run_time_frequency must be one of: '.implode(', ', self::PATCH_FREQUENCIES).'.'];
            }
            $body['run_time_frequency'] = $value;
        }

        if (array_key_exists('reboot_after_install', $arguments)) {
            $value = $this->enumValue($arguments['reboot_after_install'], self::PATCH_REBOOT_VALUES);
            if ($value === null) {
                return ['error' => 'reboot_after_install must be one of: '.implode(', ', self::PATCH_REBOOT_VALUES).'.'];
            }
            $body['reboot_after_install'] = $value;
        }

        foreach (['run_time_hour', 'run_time_days', 'run_time_day', 'reprocess_failed_times'] as $key) {
            if (array_key_exists($key, $arguments)) {
                $value = $this->nonNegativeInteger($arguments[$key]);
                if ($value === null) {
                    return ['error' => "{$key} must be a non-negative integer."];
                }
                $body[$key] = $value;
            }
        }

        foreach (['reprocess_failed_inherit', 'reprocess_failed', 'email_if_fail'] as $key) {
            if (array_key_exists($key, $arguments)) {
                if (! is_bool($arguments[$key])) {
                    return ['error' => "{$key} must be a boolean."];
                }
                $body[$key] = $arguments[$key];
            }
        }

        return ['body' => $body];
    }

    /** @return array<string, mixed>|null */
    private function policyById(int $policyId): ?array
    {
        foreach ($this->client->getPolicies() as $policy) {
            if (is_array($policy) && (int) ($policy['id'] ?? 0) === $policyId) {
                return $policy;
            }
        }

        return null;
    }

    /** @return array{policy_id?: int, policy_name?: string, patch_policy_id?: int, error?: string} */
    private function resolvedPatchPolicy(array $arguments, int $clientId, string $tool, string $actorLabel): array
    {
        $policyId = $this->positiveInteger($arguments['policy_id'] ?? null);
        $contentHash = $this->contentHash($tool, $clientId, 'patch-policy', ['policy_id' => $policyId]);
        if ($policyId === null) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, 'policy_id is required.', $actorLabel);

            return ['error' => 'policy_id is required'];
        }

        try {
            $policy = $this->policyById($policyId);
        } catch (TacticalClientException $e) {
            $message = $this->tacticalFailureMessage($e, 'Tactical policy lookup');
            $this->auditAttempt($tool, 'error', $clientId, $contentHash, $message, $actorLabel);

            return ['error' => $message];
        }

        if ($policy === null) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, "Policy id {$policyId} was not found in Tactical getPolicies.", $actorLabel);

            return ['error' => "Policy id {$policyId} was not found in Tactical getPolicies."];
        }

        $patchPolicyId = $this->patchPolicyIdFromPolicy($policy);
        if ($patchPolicyId === null) {
            $this->auditAttempt($tool, 'rejected', $clientId, $contentHash, "Policy id {$policyId} does not have a visible patch policy.", $actorLabel);

            return ['error' => "Policy id {$policyId} does not have a visible patch policy."];
        }

        return [
            'policy_id' => $policyId,
            'policy_name' => (string) ($policy['name'] ?? $policyId),
            'patch_policy_id' => $patchPolicyId,
        ];
    }

    private function patchPolicyIdFromPolicy(array $policy): ?int
    {
        $raw = $policy['winupdatepolicy'] ?? null;
        if (is_array($raw)) {
            return $this->positiveInteger($raw['id'] ?? null);
        }

        return $this->positiveInteger($raw);
    }

    /** @return Ticket|array{error: string} */
    private function ticketForClient(mixed $ticketIdValue, int $clientId, string $missingMessage = 'ticket_id is required for staged Tactical patch-policy reset'): Ticket|array
    {
        $ticketId = $this->positiveInteger($ticketIdValue);
        if ($ticketId === null) {
            return ['error' => $missingMessage];
        }

        $ticket = Ticket::automationVisible()->find($ticketId);
        if (! $ticket || (int) $ticket->client_id !== $clientId) {
            // G-14: a held intake ticket in THIS client exists; say so rather than "not found".
            $held = Ticket::find($ticketId);
            if ($held?->isUnverifiedContactIntake() && (int) $held->client_id === $clientId) {
                return ['error' => 'This ticket is an unverified web-form intake held for staff verification; staff must verify it before any action on it.'];
            }

            return ['error' => 'Ticket not found or belongs to a different client'];
        }

        TicketToolActivityContext::current()?->validated($ticket);

        return $ticket;
    }

    private function decryptRunPayload(TechnicianRun $run): ?array
    {
        $ciphertext = $run->proposed_meta['encrypted_payload'] ?? null;
        if (! is_string($ciphertext) || $ciphertext === '') {
            return null;
        }

        $json = Crypt::decryptString($ciphertext);
        $payload = json_decode($json, true);

        return is_array($payload) ? $payload : null;
    }

    private function enumValue(mixed $value, array $allowed): ?string
    {
        $normalized = is_scalar($value) ? mb_strtolower(trim((string) $value)) : '';

        return in_array($normalized, $allowed, true) ? $normalized : null;
    }

    private function nonNegativeInteger(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }

        if (is_string($value) && preg_match('/^[0-9]+$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    private function approverLabel(int $approverId): string
    {
        $user = \App\Models\User::find($approverId);

        return $user?->email ?? $user?->name ?? "approver:{$approverId}";
    }

    /**
     * @return array{reason?: string, error?: string}
     */
    private function baseGuard(string $tool, array $arguments, ?int $clientId, string $actorLabel, array $allowedUpstreamIdentifierKeys = []): array
    {
        if ($keys = $this->upstreamIdentifierKeys($arguments, $allowedUpstreamIdentifierKeys)) {
            $this->auditAttempt($tool, 'rejected', $clientId, $this->contentHash($tool, $clientId, 'guard', $arguments), 'Caller-supplied upstream Tactical identifiers are not accepted: '.implode(', ', $keys).'.', $actorLabel);

            return ['error' => 'Caller-supplied upstream Tactical identifiers are not accepted; provide PSA-facing selectors instead.'];
        }

        $reason = $this->requiredString($arguments, 'reason');
        if ($reason === null) {
            $this->auditAttempt($tool, 'rejected', $clientId, $this->contentHash($tool, $clientId, 'guard', $arguments), 'reason is required.', $actorLabel);

            return ['error' => 'reason is required'];
        }

        if (TechnicianConfig::killSwitchEngaged()) {
            $this->auditAttempt($tool, 'blocked', $clientId, $this->contentHash($tool, $clientId, 'guard', $arguments), 'Technician kill-switch engaged; Tactical MCP admin action refused.', $actorLabel);

            return ['error' => 'Technician kill-switch engaged; Tactical MCP admin action refused'];
        }

        // None of the checked fields is written to a builtin/community script, so
        // updateScript() makes this check itself once it knows the script.
        if ($tool !== 'tactical_update_script' && ($message = $this->hiddenValueError($tool, $arguments))) {
            $this->auditAttempt($tool, 'rejected', $clientId, $this->contentHash($tool, $clientId, 'guard', $arguments), $message, $actorLabel);

            return ['error' => $message];
        }

        return ['reason' => $reason];
    }

    /**
     * The read tools show a mark where a value is hidden. Writing that mark back
     * would put it in Tactical in place of the real value, so the whole write is
     * refused when a checked field holds one. Of actions, only what
     * taskActionTexts() returns is checked. tactical_update_script skips this
     * check for a builtin or community script, to which none of the checked
     * fields is written.
     */
    private function hiddenValueError(string $tool, array $arguments): ?string
    {
        if (! array_key_exists($tool, self::HIDDEN_VALUE_GUARDED_TOOLS)) {
            return null;
        }

        $fields = [];
        foreach (self::HIDDEN_VALUE_CHECKED_FIELDS[$tool] as $field) {
            $value = $arguments[$field] ?? null;
            if ($field === 'actions') {
                $value = $this->taskActionTexts($value);
            }
            if ($this->holdsHiddenValueMark($value) || ($field === 'description' && $this->holdsCutMark($value))) {
                $fields[] = $field;
            }
        }
        if ($fields === []) {
            return null;
        }

        $list = implode(', ', $fields);
        $where = "A mark that stands for a hidden value, such as [REDACTED:credential], or text that looks like part of one, is in: {$list}. The read tools show such a mark instead of a real value.";
        $literal = 'Text that is meant to hold such a mark has to be entered in Tactical itself.';

        return self::HIDDEN_VALUE_GUARDED_TOOLS[$tool]
            ? "Refused, and nothing was changed. {$where} Writing it can overwrite the real value in Tactical. Leave out {$list} and Tactical keeps what it has, or send the real value. {$literal}"
            : "Refused, and nothing was created. {$where} Send the real value. {$literal}";
    }

    /**
     * The command and the script_args of every action, whether or not an action
     * of that type takes them. A script_id or script_name in an action only picks
     * the script and is not returned.
     *
     * @return array<int, mixed>
     */
    private function taskActionTexts(mixed $actions): array
    {
        $texts = [];
        foreach (is_array($actions) ? $actions : [] as $action) {
            if (is_array($action)) {
                $texts[] = $action['command'] ?? null;
                $texts[] = $action['script_args'] ?? null;
            }
        }

        return $texts;
    }

    /**
     * The read tools cut a script description, which can cut a mark at its end.
     * From [REDA on, the start of a mark is found anywhere. A shorter start ([,
     * [R, [RE or [RED) also begins ordinary text, so it is looked for in two
     * places only: at the end of the first SCRIPT_DESCRIPTION_READ_LIMIT
     * characters and at the end of the whole text. White space may follow it, and
     * case does not matter. In the whole text \s*+ does not backtrack, so a long
     * run of spaces cannot make the match give up.
     */
    private function holdsCutMark(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        return stripos($value, '[REDA') !== false
            || preg_match('/\[(?:R(?:ED?)?)?\s*$/i', mb_substr($value, 0, self::SCRIPT_DESCRIPTION_READ_LIMIT)) === 1
            || preg_match('/\[(?:R(?:ED?)?)?\s*+$/i', $value) === 1;
    }

    private function holdsHiddenValueMark(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if ($this->holdsHiddenValueMark($item)) {
                    return true;
                }
            }

            return false;
        }

        if (! is_string($value)) {
            return false;
        }

        foreach (['[REDACTED:', self::SCRIPT_BODY_AUDIT_PLACEHOLDER, self::TASK_COMMAND_AUDIT_PLACEHOLDER, self::TASK_SCRIPT_ARGS_AUDIT_PLACEHOLDER, self::POLICY_DESC_PLACEHOLDER] as $mark) {
            if (stripos($value, $mark) !== false) {
                return true;
            }
        }

        return false;
    }

    private function policyIdsError(?int $workstationPolicyId, ?int $serverPolicyId): ?string
    {
        if ($workstationPolicyId === null && $serverPolicyId === null) {
            return null;
        }

        $ids = collect($this->client->getPolicies())
            ->map(fn (array $policy): int => (int) ($policy['id'] ?? 0))
            ->filter(fn (int $id): bool => $id > 0)
            ->values()
            ->all();

        foreach (array_filter([$workstationPolicyId, $serverPolicyId]) as $policyId) {
            if (! in_array($policyId, $ids, true)) {
                return "Policy id {$policyId} was not found in Tactical getPolicies; no client was created.";
            }
        }

        return null;
    }

    private function siteKey(string $clientName, string $siteName): string
    {
        return trim($clientName).'|'.(trim($siteName) ?: 'Main');
    }

    private function siteKeyCollision(string $siteKey, int $clientId): ?string
    {
        $exists = Client::where('tactical_site_id', $siteKey)
            ->whereKeyNot($clientId)
            ->exists();

        return $exists ? "Tactical site mapping {$siteKey} is already linked to another PSA client." : null;
    }

    /** @return Asset|array{error: string} */
    private function resolveAsset(array $arguments, int $clientId): Asset|array
    {
        $assetId = $this->positiveInteger($arguments['asset_id'] ?? null);
        $hostname = trim((string) ($arguments['hostname'] ?? ''));

        if ($assetId === null && $hostname === '') {
            return ['error' => 'asset_id or hostname is required'];
        }

        $asset = null;
        if ($assetId !== null) {
            $asset = Asset::with('tacticalAsset')
                ->whereKey($assetId)
                ->where('client_id', $clientId)
                ->first();
            if (! $asset) {
                return ['error' => 'Asset not found or belongs to a different client'];
            }
        }

        if ($hostname !== '') {
            $byHostname = Asset::with('tacticalAsset')
                ->where('client_id', $clientId)
                ->whereHas('tacticalAsset', fn ($query) => $query->whereRaw('LOWER(hostname) = ?', [mb_strtolower($hostname)]))
                ->first();

            if (! $byHostname) {
                return ['error' => "Device '{$hostname}' not found or belongs to a different client"];
            }

            if ($asset !== null && ! $asset->is($byHostname)) {
                return ['error' => 'asset_id and hostname resolve to different devices'];
            }

            $asset = $byHostname;
        }

        return $asset;
    }

    private function linkedAgentError(Asset $asset): ?string
    {
        $asset->loadMissing('tacticalAsset');

        return empty($asset->tacticalAsset?->agent_id)
            ? 'Device has no Tactical agent'
            : null;
    }

    private function targetHostname(Asset $asset): string
    {
        return trim((string) ($asset->tacticalAsset?->hostname ?? $asset->hostname ?? $asset->name ?? ''));
    }

    /** @return array<int, string> */
    private function upstreamIdentifierKeys(array $arguments, array $allowed = []): array
    {
        $keys = [];
        foreach (self::UPSTREAM_IDENTIFIER_KEYS as $key) {
            if (in_array($key, $allowed, true)) {
                continue;
            }
            if (array_key_exists($key, $arguments)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    private function alreadyExecuted(string $tool, ?int $clientId, string $contentHash): bool
    {
        return $this->actionLogQuery($tool, $clientId)
            ->where('content_hash', $contentHash)
            ->where('result_status', 'executed')
            ->where('created_at', '>=', now()->subHours(self::DIRECT_DEDUP_HOURS))
            ->exists();
    }

    /** The run_id of the most recent matching EXECUTED audit row, if any (bd psa-k4s0: never surface idempotent:true with a null run_id). */
    private function executedRunId(string $tool, ?int $clientId, string $contentHash): ?int
    {
        return $this->actionLogQuery($tool, $clientId)
            ->where('content_hash', $contentHash)
            ->where('result_status', 'executed')
            ->where('created_at', '>=', now()->subHours(self::DIRECT_DEDUP_HOURS))
            ->latest('id')
            ->value('run_id');
    }

    /**
     * The single source of truth for "is there a live staged run awaiting approval right
     * now" — the runs table, NEVER the (immutable) audit log (bd psa-k4s0 Root B).
     */
    private function liveAwaitingRun(int $ticketId, string $tool, string $contentHash): ?TechnicianRun
    {
        return TechnicianRun::query()
            ->where('ticket_id', $ticketId)
            ->where('action_type', $tool)
            ->where('content_hash', $contentHash)
            ->where('state', TechnicianRunState::AwaitingApproval->value)
            ->first();
    }

    private function cooldownActive(string $tool, ?int $clientId, int $cooldownSeconds): bool
    {
        if ($cooldownSeconds <= 0) {
            return false;
        }

        $statuses = in_array($tool, ['tactical_reset_patch_policies', 'tactical_run_policy_task_all'], true)
            ? ['executed']
            : ['executed', 'awaiting_approval'];

        return $this->actionLogQuery($tool, $clientId)
            ->where('created_at', '>=', now()->subSeconds($cooldownSeconds))
            ->whereIn('result_status', $statuses)
            ->exists();
    }

    private function cooldownActiveForContent(string $tool, ?int $clientId, string $contentHash, int $cooldownSeconds): bool
    {
        if ($cooldownSeconds <= 0) {
            return false;
        }

        return $this->actionLogQuery($tool, $clientId)
            ->where('content_hash', $contentHash)
            ->where('created_at', '>=', now()->subSeconds($cooldownSeconds))
            ->whereIn('result_status', ['executed', 'awaiting_approval'])
            ->exists();
    }

    private function actionLogQuery(string $tool, ?int $clientId)
    {
        $actionTypes = match ($tool) {
            'tactical_reset_patch_policies' => ['tactical_reset_patch_policies', 'tactical_stage_reset_patch_policies'],
            'tactical_run_policy_task_all' => ['tactical_run_policy_task_all', 'tactical_stage_run_policy_task_all'],
            default => [$tool],
        };
        $query = TechnicianActionLog::query()->whereIn('action_type', $actionTypes);

        return $clientId === null
            ? $query->whereNull('client_id')
            : $query->where('client_id', $clientId);
    }

    private function auditAttempt(
        string $actionType,
        string $resultStatus,
        ?int $clientId,
        string $contentHash,
        string $summary,
        string $actorLabel,
        ?int $runId = null,
        ?int $approverId = null,
    ): void {
        TechnicianActionLog::create([
            'actor_id' => TechnicianConfig::aiActorUserId(),
            'approver_user_id' => $approverId,
            'actor_label' => $actorLabel,
            'action_type' => $actionType,
            'tier' => TechnicianTier::Approve->value,
            'result_status' => $resultStatus,
            'ticket_id' => null,
            'client_id' => $clientId,
            'run_id' => $runId,
            'content_hash' => $contentHash,
            'summary' => mb_substr($this->redactor->redactString($summary), 0, 1000),
            'correlation_id' => (string) Str::uuid(),
        ]);
    }

    private function contentHash(string $tool, ?int $clientId, string $target, array $params): string
    {
        return hash('sha256', json_encode([
            'tool' => $tool,
            'client_id' => $clientId,
            'target' => $target,
            'params' => $this->canonical($this->safeHashParams($params)),
        ]));
    }

    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(fn (mixed $item): mixed => $this->canonical($item), $value);
        }

        ksort($value);

        return array_map(fn (mixed $item): mixed => $this->canonical($item), $value);
    }

    /** @return array<string, mixed> */
    private function safeHashParams(array $params): array
    {
        $safe = $params;
        unset($safe['value'], $safe['rest_headers'], $safe['rest_body'], $safe['download_url'], $safe['script_body'], $safe['code']);
        if (isset($params['script_body']) && is_string($params['script_body'])) {
            $safe['script_body_length'] = mb_strlen($params['script_body']);
        }
        if (isset($params['code']) && is_string($params['code'])) {
            $safe['code_length'] = mb_strlen($params['code']);
        }
        if (isset($safe['env_vars']) && is_array($safe['env_vars'])) {
            $safe['env_vars_count'] = count($safe['env_vars']);
            unset($safe['env_vars']);
        }
        if (isset($safe['script_args']) && is_array($safe['script_args'])) {
            $safe['script_args_count'] = count($safe['script_args']);
            unset($safe['script_args']);
        }

        return $safe;
    }

    private function requiredString(array $arguments, string $key): ?string
    {
        if (! array_key_exists($key, $arguments) || ! is_scalar($arguments[$key])) {
            return null;
        }

        $value = trim((string) $arguments[$key]);

        return $value !== '' ? $value : null;
    }

    /**
     * Tactical stores duration-shaped task fields verbatim (CharField
     * max_length=10) and its schedule serializer BLINDLY prefixes them into
     * ISO-8601 at payload-build time (utils.convert_to_iso_duration: value
     * containing "D" → "P{value, D→DT}", else "PT{value}"). Two inputs that
     * look reasonable therefore brick the task: an already-ISO value
     * ("PT4H" → "PTPT4H") and a days-only value ("1d" → "P1DT") both
     * produce invalid ISO, and the agent silently drops the whole schedule
     * payload — the server logs only a generic timeout and nothing anywhere
     * names the field. So this fails closed at the tool boundary: lowercase
     * Tactical shorthand only, d/h/m/s components in order, at least one
     * component, a days component only with a following time component, and
     * within Tactical's 10-char column.
     */
    private function tacticalDuration(string $value): ?string
    {
        $value = strtolower(trim($value));

        if ($value === '' || strlen($value) > 10) {
            return null;
        }

        if (preg_match('/^(?:\d+d)?(?:\d+h)?(?:\d+m)?(?:\d+s)?$/', $value) !== 1) {
            return null;
        }

        if (str_ends_with($value, 'd')) {
            return null;
        }

        return $value;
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

    private function installerPlatform(mixed $value): ?string
    {
        $platform = is_string($value) ? mb_strtolower(trim($value)) : '';

        return in_array($platform, ['windows', 'mac', 'linux'], true) ? $platform : null;
    }

    private function webhookKey(): string
    {
        $webhookKey = TacticalConfig::get('webhook_key');
        if (! $webhookKey) {
            $webhookKey = TacticalConfig::generateWebhookKey();
            Setting::setEncrypted('tactical_webhook_key', $webhookKey);
        }

        return $webhookKey;
    }

    /** @return array<string, mixed> */
    private function buildUrlActionBody(string $webhookKey): array
    {
        return [
            'name' => self::URL_ACTION_NAME,
            'desc' => 'PSA integration: creates and resolves tickets from Tactical alerts.',
            'pattern' => url('/api/webhooks/tactical'),
            'action_type' => 'rest',
            'rest_method' => 'post',
            'rest_headers' => json_encode([
                'Content-Type' => 'application/json',
                'X-Webhook-Key' => $webhookKey,
            ]),
            'rest_body' => json_encode([
                'alert_id' => '{{alert.id}}',
                'alert_type' => '{{alert.alert_type}}',
                'severity' => '{{alert.severity}}',
                'agent' => '{{agent.hostname}}',
                'client' => '{{client.name}}',
                'site' => '{{site.name}}',
                'message' => '{{alert.message}}',
            ]),
        ];
    }

    /** @return array<string, mixed> */
    private function buildAlertTemplateBody(int $urlActionId): array
    {
        return [
            'name' => self::ALERT_TEMPLATE_NAME,
            'is_active' => true,
            'action_type' => 'rest',
            'action_rest' => $urlActionId,
            'resolved_action_type' => 'rest',
            'resolved_action_rest' => $urlActionId,
            'agent_script_actions' => true,
            'check_script_actions' => true,
            'task_script_actions' => true,
        ];
    }

    /** @param array<int, array<string, mixed>> $items */
    private function findById(array $items, int $id): ?array
    {
        foreach ($items as $item) {
            if ((int) ($item['id'] ?? 0) === $id) {
                return $item;
            }
        }

        return null;
    }

    /** @param array<int, array<string, mixed>> $items */
    private function findHighestIdByName(array $items, string $name, string $label): int
    {
        $bestId = null;
        foreach ($items as $item) {
            $id = (int) ($item['id'] ?? 0);
            if (($item['name'] ?? null) === $name && $id > 0 && ($bestId === null || $id > $bestId)) {
                $bestId = $id;
            }
        }

        if ($bestId === null) {
            throw new TacticalClientException("{$label} '{$name}' was created but could not be found by name.");
        }

        return $bestId;
    }

    private function tacticalFailureMessage(TacticalClientException $e, string $action): string
    {
        $status = $e->statusCode();

        $message = $status === 403
            ? "{$action} failed: Tactical API key lacks permission for this admin operation."
            : "{$action} failed (HTTP ".($status ?? 'unknown').').';

        $body = $e->responseBody();
        $text = $this->failureBodyText($body);
        if ($text === '') {
            return $message;
        }

        if ($this->failureBodyIsWithheld($text)) {
            return "{$message} Response body withheld (HTTP ".($status ?? 'unknown').').';
        }

        return "{$message} Tactical said: ".$this->failureBodyExcerpt($text);
    }

    /**
     * The response body as one line: invalid UTF-8 replaced, whitespace runs
     * collapsed to one space, other control and format characters removed.
     * Returns '' for a null or empty body.
     */
    private function failureBodyText(?string $body): string
    {
        if ($body === null || $body === '') {
            return '';
        }

        $text = mb_scrub($body, 'UTF-8');
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        $text = (string) preg_replace('/\p{C}+/u', '', $text);

        return trim((string) preg_replace('/ {2,}/', ' ', $text));
    }

    /**
     * Whether a failure body is withheld from the message. The whole cleaned
     * body, not only the part a message would keep, is checked for each word
     * of FAILURE_BODY_WITHHOLD_WORDS as a plain substring in any case, and
     * for a backslash-u escape ('\u' or '\U'). An unnamed secret in a body
     * with none of these words is left to the shared redactor alone.
     */
    private function failureBodyIsWithheld(string $text): bool
    {
        foreach (self::FAILURE_BODY_WITHHOLD_WORDS as $word) {
            if (mb_stripos($text, $word) !== false) {
                return true;
            }
        }

        return stripos($text, '\\u') !== false;
    }

    /**
     * A cleaned failure body with the shared redactor applied, then cut to
     * FAILURE_BODY_EXCERPT_MAX characters with a trailing ellipsis when cut.
     */
    private function failureBodyExcerpt(string $text): string
    {
        $text = $this->redactor->redactString($text);

        return mb_strlen($text) > self::FAILURE_BODY_EXCERPT_MAX
            ? mb_substr($text, 0, self::FAILURE_BODY_EXCERPT_MAX).'…'
            : $text;
    }

    /** @return array<string, mixed> */
    private static function reasonProperties(): array
    {
        return [
            'reason' => [
                'type' => 'string',
                'description' => 'Specific operational reason for this Tactical admin/provisioning action.',
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function endpointSelectorProperties(): array
    {
        return [
            'asset_id' => [
                'type' => 'integer',
                'description' => 'Optional PSA asset ID. The server verifies it belongs to client_id and derives the Tactical agent.',
            ],
            'hostname' => [
                'type' => 'string',
                'description' => 'Optional device hostname. The server resolves it within client_id and derives the Tactical agent.',
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function tool(string $name, string $description, array $properties, array $required): array
    {
        return [
            'name' => $name,
            'description' => $description,
            'input_schema' => [
                'type' => 'object',
                'properties' => $properties,
                'required' => $required,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function createClientSiteTool(): array
    {
        return self::tool(
            'tactical_create_client_site',
            'Create and map a Tactical client/site for one PSA client using server-derived PSA client scope. Requires explicit grant, reason, kill-switch, dedup, policy IDs verified from Tactical getPolicies, and no-clobber mapping.',
            array_merge(self::reasonProperties(), [
                'workstation_policy_id' => ['type' => 'integer', 'description' => 'Optional Tactical workstation policy ID. It is verified against getPolicies before create.'],
                'server_policy_id' => ['type' => 'integer', 'description' => 'Optional Tactical server policy ID. It is verified against getPolicies before create.'],
            ]),
            ['reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function provisionClientSiteTool(): array
    {
        return self::tool(
            'tactical_provision_client_site',
            'Composed client-site provisioning alias for tactical_create_client_site. It creates or links the PSA client to a Tactical site idempotently and refuses caller-supplied upstream client/site identifiers.',
            array_merge(self::reasonProperties(), [
                'workstation_policy_id' => ['type' => 'integer', 'description' => 'Optional Tactical workstation policy ID verified from getPolicies before create.'],
                'server_policy_id' => ['type' => 'integer', 'description' => 'Optional Tactical server policy ID verified from getPolicies before create.'],
            ]),
            ['reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function setAgentCustomFieldTool(): array
    {
        return self::tool(
            'tactical_set_agent_custom_field',
            'Set one allowlisted PSA-owned Tactical custom field on one server-derived endpoint. Arbitrary field IDs and upstream agent IDs are rejected; field values are withheld from MCP and Technician audits.',
            array_merge(self::reasonProperties(), self::endpointSelectorProperties(), [
                'field_key' => ['type' => 'string', 'description' => 'Allowlisted key: comet_install_token, servosity_one_url, servosity_screenconnect_url, servosity_credential_user, or servosity_credential_password.'],
                'value' => ['type' => 'string', 'description' => 'Value to write. It is sent upstream but withheld from MCP and Technician audits.'],
            ]),
            ['reason', 'field_key', 'value'],
        );
    }

    /** @return array<string, mixed> */
    private static function upsertUrlActionTool(): array
    {
        return self::tool(
            'tactical_upsert_url_action',
            'Upsert the PSA-owned Tactical URL action for alert ticketing through the existing wrapper shape. Requires explicit grant, reason, kill-switch, dedup, and refuses to update a stored id unless it still points to the PSA-owned action name.',
            self::reasonProperties(),
            ['reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function upsertAlertTemplateTool(): array
    {
        return self::tool(
            'tactical_upsert_alert_template',
            'Upsert the PSA-owned Tactical alert template using the stored PSA URL action. Requires explicit grant, reason, kill-switch, dedup, and refuses to update a stored id unless it still points to the PSA-owned template name.',
            self::reasonProperties(),
            ['reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function setDefaultAlertTemplateTool(): array
    {
        return self::tool(
            'tactical_set_default_alert_template',
            'Set the Tactical global default alert template to the stored PSA-owned template. This affects Tactical alert behavior across devices; it refuses to clobber a different existing default and requires explicit grant, reason, kill-switch, dedup.',
            self::reasonProperties(),
            ['reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function getOrCreateInstallerTool(): array
    {
        return self::tool(
            'tactical_get_or_create_installer',
            'Generate a signed installer URL AND the matching install command for a client-scoped Tactical site using server-derived PSA client mapping. The download URL on its own is the bare agent binary and does NOT register the device: when install_command is present the recipient must run it too, and on Windows the command downloads the installer to its own temporary folder. Relay the instructions field verbatim rather than summarising it as "download and run". Capture and deliver the URL and, when present, the command in the same step. They cannot be fetched again, and a new call mints a new token. Earlier installer links remain valid until their own expiry; a new token does not revoke them. Both the URL and the command are returned once, not retained in audits, and the response is no-store; the command contains an enrolment credential, so do not paste it into a ticket, note, or log.',
            array_merge(self::reasonProperties(), [
                'platform' => ['type' => 'string', 'enum' => ['windows', 'mac', 'linux'], 'description' => 'Installer platform.'],
            ]),
            ['reason', 'platform'],
        );
    }

    /** @return array<string, mixed> */
    private static function generateInstallerTool(): array
    {
        return self::tool(
            'tactical_generate_installer',
            'Composed installer generation alias for tactical_get_or_create_installer. Capture and deliver the URL and, when present, the command in the same step. They cannot be fetched again, and a new call mints a new token. Earlier installer links remain valid until their own expiry; a new token does not revoke them. It returns a signed installer URL and the matching install_command once; both are not retained in audits, and it uses no-store HTTP caching. The URL alone does NOT register the device — see tactical_get_or_create_installer for the full contract.',
            array_merge(self::reasonProperties(), [
                'platform' => ['type' => 'string', 'enum' => ['windows', 'mac', 'linux'], 'description' => 'Installer platform.'],
            ]),
            ['reason', 'platform'],
        );
    }

    /** @return array<string, mixed> */
    private static function syncDevicesTool(): array
    {
        return self::tool(
            'tactical_sync_devices_now',
            'Run the existing Tactical device sync wrapper for one PSA client mapping. Requires explicit grant, reason, kill-switch, dedup, and server-derived client scope. The return counts devices the sync did not link to an asset (assets_skipped, with assets_skipped_reasons as an object keyed by reason) and lists the retired assets that blocked a create in assets_skipped_retired, one row per asset. That list is capped at '.TacticalDeviceSyncService::RETIRED_SKIP_LIST_LIMIT.' rows: assets_skipped_retired_total is the number of distinct retired assets and assets_skipped_retired_truncated is true when the list is incomplete. A row with still_linked true is a retired asset that still carries a Tactical agent link; restoring it does not link the skipped agent to it.',
            self::reasonProperties(),
            ['reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function syncScriptsTool(): array
    {
        return self::tool(
            'tactical_sync_scripts_now',
            'Run the existing Tactical script catalog sync wrapper. Requires explicit grant, reason, kill-switch, dedup; it refreshes local script metadata only.',
            self::reasonProperties(),
            ['reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function provisionAlertTicketingTool(): array
    {
        return self::tool(
            'tactical_provision_alert_ticketing',
            'Run the existing TacticalProvisioningService to provision PSA alert ticketing. It upserts PSA-owned URL action and alert template, then applies the existing no-clobber default-template behavior.',
            self::reasonProperties(),
            ['reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function scriptSelectorProperties(): array
    {
        return [
            'script_id' => ['type' => 'integer', 'description' => 'Optional local PSA tactical_scripts.id. The server resolves it to the current Tactical script id via getScripts before any upstream call.'],
            'script_name' => ['type' => 'string', 'description' => 'Optional exact Tactical script name. The server resolves it against getScripts and rejects ambiguous names.'],
        ];
    }

    /** @return array<string, mixed> */
    private static function scriptBodyProperties(): array
    {
        return [
            'name' => ['type' => 'string', 'description' => 'Script name. Required on create.'],
            'description' => ['type' => 'string', 'description' => 'Script description.'],
            'shell' => ['type' => 'string', 'enum' => self::SCRIPT_SHELLS, 'description' => 'Allowed Tactical script shell. Required on create.'],
            'args' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Default script arguments.'],
            'category' => ['type' => 'string', 'description' => 'Script category.'],
            'favorite' => ['type' => 'boolean', 'description' => 'Favorite flag. For builtin/community scripts this is one of the only allowed edits.'],
            'script_body' => ['type' => 'string', 'description' => 'Script body sent to Tactical. It is never written to MCP or Technician audits. Required on create.'],
            'default_timeout' => ['type' => 'integer', 'description' => 'Default timeout seconds.'],
            'syntax' => ['type' => 'string', 'description' => 'Editor syntax hint.'],
            'filename' => ['type' => 'string', 'description' => 'Optional filename metadata.'],
            'hidden' => ['type' => 'boolean', 'description' => 'Hidden flag. For builtin/community scripts this is one of the only allowed edits.'],
            'supported_platforms' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Supported platforms.'],
            'run_as_user' => ['type' => 'boolean', 'description' => 'Whether script runs as logged-in user when Tactical supports it.'],
            'env_vars' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Default environment variables. Values are sent upstream but withheld from audits.'],
        ];
    }

    /** @return array<string, mixed> */
    private static function listScriptsTool(): array
    {
        return self::tool(
            'tactical_list_global_scripts',
            'List metadata from the global Tactical script catalog using GET scripts/. Script bodies are not returned. Requires explicit grant, reason, kill-switch, upstream-ID rejection, and redacted audit.',
            array_merge(self::reasonProperties(), [
                'show_community' => ['type' => 'boolean', 'description' => 'Include builtin/community scripts. Maps to Tactical showCommunityScripts. Default true.'],
                'show_hidden' => ['type' => 'boolean', 'description' => 'Include hidden scripts. Maps to Tactical showHiddenScripts. Default false.'],
            ]),
            ['reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function createScriptTool(): array
    {
        return self::tool(
            'tactical_create_script',
            'Create a global Tactical script using POST scripts/. This changes the global RMM script catalog; script_body is sent upstream but never retained in audit. Requires explicit grant, reason, shell allowlist, narrowed ScriptSerializer fields, kill-switch, dedup.',
            array_merge(self::reasonProperties(), self::scriptBodyProperties()),
            ['reason', 'name', 'shell', 'script_body'],
        );
    }

    /** @return array<string, mixed> */
    private static function getScriptDetailTool(): array
    {
        return self::tool(
            'tactical_get_script_detail',
            'Read one global Tactical script detail via GET scripts/{pk}/ after resolving the script through getScripts. Existing script bodies may contain credentials, so script_body is withheld from the response and from audits.',
            array_merge(self::reasonProperties(), self::scriptSelectorProperties()),
            ['reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function updateScriptTool(): array
    {
        return self::tool(
            'tactical_update_script',
            'Update one global Tactical script using PUT scripts/{pk}/ after resolving the script through getScripts. User-defined scripts may update only the narrowed ScriptSerializer field set; builtin/community scripts can only change favorite or hidden. Script bodies are never audit-retained.',
            array_merge(self::reasonProperties(), self::scriptSelectorProperties(), self::scriptBodyProperties()),
            ['reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function removeAgentTool(): array
    {
        return self::tool(
            'tactical_remove_agent',
            'Remove the Tactical RMM agent for a PSA device that is already deactivated, using DELETE agents/{agent_id}/ after resolving the agent from the PSA asset. '
            .'STAGED ONLY: every call is held as a cockpit approval proposal. There is no immediate implementation — a bare (immediate) grant is refused with a pointer to `tactical_remove_agent:staged`. '
            .'Upstream this is not a record delete — Tactical sends an UNINSTALL command to the agent, so it removes the RMM agent from whatever machine is still listening. It cannot be undone; re-enrolment mints a new agent id. '
            .'Refused unless the PSA asset is already inactive, the device has a linked Tactical agent, the typed hostname matches, and Tactical reports the agent not online and unseen for '
            .self::AGENT_REMOVAL_QUIET_HOURS.'h. An unreadable agent is a refusal, not a pass. '
            .'Removal is verified by a 404 on the per-agent read; the MeshCentral half of the upstream delete is best-effort and is never verified. '
            .'Requires reason, ticket_id, typed hostname confirmation, kill-switch, and dedup.',
            self::removeAgentProperties(),
            ['reason', 'ticket_id', 'confirm_hostname'],
        );
    }

    /** @return array<string, mixed> */
    private static function stageRemoveAgentTool(): array
    {
        return self::tool(
            'tactical_stage_remove_agent',
            'Stage the Tactical agent removal for cockpit approval. This is the only lane the verb has: approval re-measures every precondition against LIVE Tactical state before DELETE agents/{agent_id}/, because the machine can come back between staging and approval. '
            .'Upstream this UNINSTALLS the RMM agent from the machine and cannot be undone. Requires a ticket, reason, typed hostname confirmation, an already-inactive PSA asset, an agent Tactical reports not online and unseen for '
            .self::AGENT_REMOVAL_QUIET_HOURS.'h, explicit grant, kill-switch, and dedup.',
            self::removeAgentProperties(),
            ['reason', 'ticket_id', 'confirm_hostname'],
        );
    }

    /** @return array<string, mixed> */
    private static function setClientCustomFieldTool(): array
    {
        return self::tool(
            'tactical_set_client_custom_field',
            'Set one allowlisted PSA-owned Tactical CLIENT-scoped custom field for the server-derived PSA client, using PUT clients/{id}/. An explicit :immediate grant permits immediate execution with staged=false; staged grants and staged=true retain cockpit approval. A CLIENT custom field is read by Tactical automation for every agent under that client, so one write is a fleet-wide change rather than a per-endpoint one. The upstream client is resolved by NAME from the stored PSA mapping at call time and must match EXACTLY ONE Tactical client: upstream names are unique only case-sensitively, and an ambiguous or missing name is refused rather than guessed. Arbitrary field IDs and upstream client IDs are rejected; the field id comes from the PSA setting for that key and an unconfigured id is a refusal. Values are withheld from MCP and Technician audits, and the dedup key deliberately excludes the value — so a second write to the SAME field inside the dedup window is suppressed as a duplicate whatever the new value is. Requires reason, ticket_id, explicit grant, kill-switch, dedup.',
            self::clientCustomFieldProperties(),
            ['reason', 'ticket_id', 'field_key', 'value'],
        );
    }

    /** @return array<string, mixed> */
    private static function stageSetClientCustomFieldTool(): array
    {
        return self::tool(
            'tactical_stage_set_client_custom_field',
            'Stage the Tactical CLIENT custom-field write for cockpit approval. Approval re-resolves the field id and the upstream client against LIVE state before PUT clients/{id}/, because the configured field id can change and a second Tactical client with a case-differing name can appear between staging and approval. The write is fleet-wide for the client and, for deployment fields, is itself the deploy trigger. Requires a ticket, reason, an allowlisted field_key with a configured field id, an unambiguous upstream client name match, explicit grant, kill-switch, dedup.',
            self::clientCustomFieldProperties(),
            ['reason', 'ticket_id', 'field_key', 'value'],
        );
    }

    /** @return array<string, mixed> */
    private static function getClientCustomFieldTool(): array
    {
        return self::tool(
            'tactical_get_client_custom_field',
            'Read back the value of one Tactical client custom field for a PSA client, to check a write. field_key: huntress_org_key. The value of controld_org_id cannot be read. result is "set" with the stored text in value, or "empty" when this client has no value of its own; a default set on the field in Tactical is not shown. The Tactical client is found by name from the stored PSA mapping: the same capitals win, and a name that still fits more than one client is refused. The value is not kept in the action log. Changes nothing in Tactical. Requires reason.',
            array_merge(self::reasonProperties(), [
                'field_key' => ['type' => 'string', 'description' => 'The field to read: huntress_org_key.'],
            ]),
            ['reason', 'field_key'],
        );
    }

    /** @return array<string, mixed> */
    private static function clientCustomFieldProperties(): array
    {
        return array_merge(self::reasonProperties(), [
            'ticket_id' => ['type' => 'integer', 'description' => 'PSA ticket this change belongs to. The proposal is staged against it for approval.'],
            'field_key' => ['type' => 'string', 'description' => 'Allowlisted CLIENT-scoped key: controld_org_id or huntress_org_key.'],
            'value' => ['type' => 'string', 'description' => 'Value to write. It is shown to the approver and sent upstream, but withheld from MCP and Technician audits.'],
        ]);
    }

    /** @return array<string, mixed> */
    private static function removeAgentProperties(): array
    {
        return array_merge(self::reasonProperties(), self::endpointSelectorProperties(), [
            'ticket_id' => ['type' => 'integer', 'description' => 'PSA ticket this offboarding belongs to. The proposal is staged against it for approval.'],
            'confirm_hostname' => ['type' => 'string', 'description' => 'Typed device hostname. Must match the resolved device hostname (case-insensitive).'],
        ]);
    }

    /** @return array<string, mixed> */
    private static function deleteScriptTool(): array
    {
        return self::tool(
            'tactical_delete_script',
            'Delete one user-defined global Tactical script using DELETE scripts/{pk}/ after resolving the script through getScripts. This cannot be undone and can break checks, tasks, or operator workflows. Builtin/community scripts are refused PSA-side. Requires typed script-name confirmation, explicit grant, reason, kill-switch, dedup.',
            array_merge(self::reasonProperties(), self::scriptSelectorProperties(), [
                'confirm_script_name' => ['type' => 'string', 'description' => 'Typed Tactical script name. Must match the resolved current script name.'],
            ]),
            ['reason', 'confirm_script_name'],
        );
    }

    /** @return array<string, mixed> */
    private static function downloadScriptTool(): array
    {
        return self::tool(
            'tactical_download_script',
            'Download one global Tactical script body using GET scripts/{pk}/download/ after resolving the script through getScripts. Existing scripts can contain embedded credentials, so this distinct sensitive read requires typed script-name confirmation and the body is never audit-retained.',
            array_merge(self::reasonProperties(), self::scriptSelectorProperties(), [
                'confirm_script_name' => ['type' => 'string', 'description' => 'Typed Tactical script name. Required before returning script code.'],
                'with_snippets' => ['type' => 'boolean', 'description' => 'Whether Tactical should expand snippets in returned code. Default true.'],
            ]),
            ['reason', 'confirm_script_name'],
        );
    }

    /** @return array<string, mixed> */
    private static function automationPolicySelectorProperties(): array
    {
        return [
            'policy_id' => ['type' => 'integer', 'description' => 'Tactical automation policy id from tactical_list_policies or tactical_list_automation_policies. The server verifies it with getPolicies before use.'],
        ];
    }

    /** @return array<string, mixed> */
    private static function automationPolicyBodyProperties(): array
    {
        return [
            'name' => ['type' => 'string', 'description' => 'Automation policy name. Required on create.'],
            'desc' => ['type' => 'string', 'description' => 'Automation policy description.'],
            'active' => ['type' => 'boolean', 'description' => 'Whether Tactical should apply this policy.'],
            'enforced' => ['type' => 'boolean', 'description' => 'Whether Tactical should enforce this policy ahead of non-enforced policies.'],
            'copy_id' => ['type' => 'integer', 'description' => 'Optional source automation policy id to copy checks/tasks from. The server verifies it with getPolicies and sends it as Tactical copyId.'],
        ];
    }

    /** @return array<string, mixed> */
    private static function listAutomationPoliciesTool(): array
    {
        return self::tool(
            'tactical_list_automation_policies',
            'List metadata from Tactical GET automation/policies/ for automation policy CRUD. No policy changes are made. Requires explicit grant, reason, kill-switch, upstream-ID rejection, and redacted audit.',
            self::reasonProperties(),
            ['reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function createAutomationPolicyTool(): array
    {
        return self::tool(
            'tactical_create_automation_policy',
            'Create a global Tactical automation policy using POST automation/policies/. This can later affect checks, tasks, and policy inheritance when assigned; this tool narrows PolicySerializer to name/desc/active/enforced/copy_id and validates copy_id via getPolicies.',
            array_merge(self::reasonProperties(), self::automationPolicyBodyProperties()),
            ['reason', 'name'],
        );
    }

    /** @return array<string, mixed> */
    private static function getAutomationPolicyTool(): array
    {
        return self::tool(
            'tactical_get_automation_policy',
            'Read one Tactical automation policy via GET automation/policies/{pk}/ after verifying policy_id with getPolicies. Response metadata is redacted.',
            array_merge(self::reasonProperties(), self::automationPolicySelectorProperties()),
            ['reason', 'policy_id'],
        );
    }

    /** @return array<string, mixed> */
    private static function updateAutomationPolicyTool(): array
    {
        return self::tool(
            'tactical_update_automation_policy',
            'Update one Tactical automation policy using PUT automation/policies/{pk}/ after verifying policy_id with getPolicies. Sends only the narrowed PolicySerializer fields name/desc/active/enforced.',
            array_merge(self::reasonProperties(), self::automationPolicySelectorProperties(), self::automationPolicyBodyProperties()),
            ['reason', 'policy_id'],
        );
    }

    /** @return array<string, mixed> */
    private static function deleteAutomationPolicyTool(): array
    {
        return self::tool(
            'tactical_delete_automation_policy',
            'Delete one Tactical automation policy using DELETE automation/policies/{pk}/ after verifying policy_id with getPolicies. This can remove inherited checks/tasks from affected devices; requires typed policy-name confirmation, explicit grant, reason, kill-switch, dedup.',
            array_merge(self::reasonProperties(), self::automationPolicySelectorProperties(), [
                'confirm_policy_name' => ['type' => 'string', 'description' => 'Typed Tactical automation policy name. Must match the current policy name.'],
            ]),
            ['reason', 'policy_id', 'confirm_policy_name'],
        );
    }

    /** @return array<string, mixed> */
    private static function getAutomationPolicyRelatedTool(): array
    {
        return self::tool(
            'tactical_get_automation_policy_related',
            'Read clients, sites, and agents related to one Tactical automation policy via GET automation/policies/{pk}/related/ after verifying policy_id with getPolicies. No policy changes are made.',
            array_merge(self::reasonProperties(), self::automationPolicySelectorProperties()),
            ['reason', 'policy_id'],
        );
    }

    /** @return array<string, mixed> */
    private static function assignAutomationPolicyTool(): array
    {
        return self::tool(
            'tactical_assign_automation_policy',
            'Assign a verified Tactical automation policy to a PSA-derived Tactical client, site, or agent. NO assign endpoint exists upstream: this uses PUT clients/{id}/, PUT clients/sites/{id}/, or PUT agents/{agent_id}/ with server-derived target ids. Assignment can change inherited checks/tasks for many devices; requires explicit grant, reason, kill-switch, dedup, and getPolicies validation.',
            array_merge(self::reasonProperties(), self::automationPolicySelectorProperties(), self::endpointSelectorProperties(), [
                'target_type' => ['type' => 'string', 'enum' => ['client', 'site', 'agent'], 'description' => 'Where to assign the policy. client/site are resolved from the PSA client Tactical site mapping; agent is resolved from PSA asset_id or hostname.'],
                'policy_kind' => ['type' => 'string', 'enum' => ['workstation', 'server'], 'description' => 'Required for client/site assignment; maps to workstation_policy or server_policy. Ignored for direct agent assignment.'],
                'block_policy_inheritance' => ['type' => 'boolean', 'description' => 'Optional Tactical block_policy_inheritance value to set with the assignment.'],
            ]),
            ['client_id', 'reason', 'target_type', 'policy_id'],
        );
    }

    /** @return array<string, mixed> */
    private static function checkBodyProperties(): array
    {
        return [
            'client_id' => ['type' => 'integer', 'description' => 'PSA client id. Required only when creating an agent check; policy checks do not require client scope.'],
            'policy_id' => ['type' => 'integer', 'description' => 'Tactical automation policy id from tactical_list_automation_policies. Use this for broad policy-level checks; the server verifies it with getPolicies.'],
            'asset_id' => ['type' => 'integer', 'description' => 'Optional PSA asset ID for an agent check. The server verifies it belongs to client_id and derives the Tactical agent.'],
            'hostname' => ['type' => 'string', 'description' => 'Optional hostname for an agent check. The server resolves it within client_id and derives the Tactical agent.'],
            'confirm_policy_name' => ['type' => 'string', 'description' => 'Typed Tactical automation policy name. Required for policy-level check creation.'],
            'confirm_hostname' => ['type' => 'string', 'description' => 'Typed Tactical hostname. Required for agent check creation.'],
            'check_type' => ['type' => 'string', 'enum' => ['script'], 'description' => 'Check type. Only script checks are exposed by this tool.'],
            'name' => ['type' => 'string', 'description' => 'Optional Tactical check name.'],
            'fails_b4_alert' => ['type' => 'integer', 'description' => 'Number of consecutive failures before Tactical alerts. Default 1.'],
            'timeout' => ['type' => 'integer', 'description' => 'Optional script check timeout seconds.'],
            'run_interval' => ['type' => 'integer', 'description' => 'Optional Tactical check interval.'],
            'script_args' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Script arguments sent upstream but withheld from audits.'],
            'env_vars' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Script environment variables sent upstream but withheld from audits.'],
            'success_return_codes' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Exit codes Tactical treats as success. Default [0].'],
            'info_return_codes' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Exit codes Tactical treats as info. Default [].'],
            'warning_return_codes' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Exit codes Tactical treats as warning. Default [].'],
            'email_alert' => ['type' => 'boolean', 'description' => 'Whether check failures email according to Tactical alert settings.'],
            'text_alert' => ['type' => 'boolean', 'description' => 'Whether check failures text according to Tactical alert settings.'],
            'dashboard_alert' => ['type' => 'boolean', 'description' => 'Whether check failures create dashboard alerts.'],
            'alert_severity' => ['type' => 'string', 'enum' => self::TASK_ALERT_SEVERITIES, 'description' => 'Alert severity for check failures.'],
        ];
    }

    /** @return array<string, mixed> */
    private static function createCheckTool(): array
    {
        return self::tool(
            'tactical_create_check',
            'Create one Tactical script check on a verified automation policy or PSA-derived agent using POST checks/. Policy-level checks can affect all policy agents and require typed policy-name confirmation; agent checks require typed hostname confirmation. The tool resolves scripts through getScripts and refuses caller-supplied Tactical agent/script aliases. PLATFORM SAFETY (psa-0pb9m): a wrong-platform script check fails on every run forever and reads as broken coverage, so creation FAILS CLOSED before any write — an agent whose platform is unknown to the PSA is refused (run tactical:sync-devices first), a script provably incompatible with the agent platform (or without verifiable platform metadata) is refused outright. On a POLICY, a script check whose script declares supported_platforms that are all exact Tactical platform values its own shell can run on is allowed regardless of membership — Tactical delivers a policy script check only to member agents on a declared platform, so incompatible members never receive it — while any other platform-bound check (a SHELL-ONLY script, whose empty supported_platforms is delivered to every member; a script declaring an unknown, mis-cased, or shell-incompatible platform, which is delivered to nobody or delivered where it always fails; or a non-script check) is allowed only on SERVER-DERIVED MEMBERSHIP PROOF: the policy\'s current member agents are enumerated live from Tactical and every one must be on a compatible platform. There is no caller-assertable override; a refusal names the incompatible members — declare the script\'s supported_platforms in Tactical, make the policy cover only compatible platforms, or target compatible agents directly.',
            array_merge(self::reasonProperties(), self::scriptSelectorProperties(), self::checkBodyProperties()),
            ['reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function checkSelectorProperties(): array
    {
        return [
            'check_id' => ['type' => 'integer', 'description' => 'Tactical check id. The server finds it in the live check list of the named agent or policy before anything is sent.'],
            'client_id' => ['type' => 'integer', 'description' => 'PSA client id. Required for a check on an agent; not needed for a check on a policy.'],
            'policy_id' => ['type' => 'integer', 'description' => 'Tactical automation policy id from tactical_list_automation_policies, for a check of that policy. Give either this or a device, not both.'],
            ...self::endpointSelectorProperties(),
            'confirm_policy_name' => ['type' => 'string', 'description' => 'Typed Tactical automation policy name. Required with policy_id.'],
            'confirm_hostname' => ['type' => 'string', 'description' => 'Typed Tactical hostname. Required for a check on an agent.'],
        ];
    }

    /** @return array<string, mixed> */
    private static function updateCheckTool(): array
    {
        return self::tool(
            'tactical_update_check',
            'Change one existing Tactical check on a verified automation policy or PSA-derived agent using PUT checks/{id}/. Only script_args, run_interval, alert_severity, email_alert, text_alert, dashboard_alert, success_return_codes, info_return_codes and warning_return_codes can be changed; fields left out keep their value. The three lists of return codes decide which exit codes make a script check pass and which make it fail with severity information or warning. A policy check changes on every device that gets it from the policy, so it is refused when an agent is named: name the policy and type its name. For an agent check, type the hostname. Unless Tactical refuses the edit, the check is read back, and the answer shows the values read and says so when they are not the ones sent. When the check already has the values, nothing is sent.',
            array_merge(self::reasonProperties(), self::checkSelectorProperties(), [
                'script_args' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Script checks only. Replaces the whole argument list. Sent to Tactical but withheld from audits and from the answer, which gives only the count.'],
                'run_interval' => ['type' => 'integer', 'description' => 'Seconds between runs. 0 means the check interval of the agent.'],
                'alert_severity' => ['type' => 'string', 'enum' => self::TASK_ALERT_SEVERITIES, 'description' => 'Ping, service and event log checks only. Refused for other types: Tactical takes the severity of a script check from its return code, and of a disk, CPU or memory check from the threshold that was passed.'],
                'email_alert' => ['type' => 'boolean', 'description' => 'Whether check failures email according to Tactical alert settings.'],
                'text_alert' => ['type' => 'boolean', 'description' => 'Whether check failures text according to Tactical alert settings.'],
                'dashboard_alert' => ['type' => 'boolean', 'description' => 'Whether check failures create dashboard alerts.'],
                'success_return_codes' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Script checks only. Replaces the list of exit codes with which the check passes. Exit code 0 passes even when it is not listed here, unless it is in the info or warning list. With a code that is in no list and is not 0, the check fails with severity error.'],
                'info_return_codes' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Script checks only. Replaces the list of exit codes with which the check fails with severity information. This list goes before the other two.'],
                'warning_return_codes' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Script checks only. Replaces the list of exit codes with which the check fails with severity warning. This list goes before the success list.'],
            ]),
            ['reason', 'check_id'],
        );
    }

    /** @return array<string, mixed> */
    private static function deleteCheckTool(): array
    {
        return self::tool(
            'tactical_delete_check',
            'Delete one Tactical check from a verified automation policy or PSA-derived agent using DELETE checks/{id}/. This cannot be undone. A policy check disappears from every device that gets it from the policy, so it is refused when an agent is named: name the policy and type its name. For an agent check, type the hostname. The check name must be typed too. Tasks assigned to the check stay in Tactical without a check: when there are any, their number must be typed in confirm_task_count. Without it, or with another number, the call is refused and the refusal gives the number. It is also refused when their number cannot be read. A task assigned between reading the number and the delete is not noticed. The answer says the check is gone only when a complete list read afterwards no longer has it or, when that list came back empty, when Tactical answers 404 for the check itself.',
            array_merge(self::reasonProperties(), self::checkSelectorProperties(), [
                'confirm_check_name' => ['type' => 'string', 'description' => "Typed check name: the check's name in Tactical or, when that is empty or cannot be read, its readable_desc."],
                'confirm_task_count' => ['type' => 'integer', 'description' => 'Typed number of tasks assigned to the check. Needed when there are any; the refusal gives the number. When it is given for a check without tasks, it must be 0.'],
            ]),
            ['reason', 'check_id', 'confirm_check_name'],
        );
    }

    /** @return array<string, mixed> */
    private static function getAlertSettingsTool(): array
    {
        return self::tool(
            'tactical_get_alert_settings',
            'Read the PSA settings that decide what a Tactical alert does here: the minimum alert severity, whether auto-ticket is on, and the minimum severity for an auto-ticket. Each has the value that takes effect and its source: stored, or the default with the reason. Other rules can still drop an alert or keep it from becoming a ticket. Changes nothing and does not call Tactical.',
            self::reasonProperties(),
            ['reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function taskSelectorProperties(): array
    {
        return [
            'task_id' => ['type' => 'integer', 'description' => 'Tactical task id from tactical_list_tasks, tactical_list_agent_tasks, or tactical_list_policy_tasks. The server verifies it against a Tactical get* task list before use.'],
        ];
    }

    /** @return array<string, mixed> */
    private static function taskBodyProperties(bool $includeAssignedCheck = false): array
    {
        $properties = [
            'name' => ['type' => 'string', 'description' => 'Task name. Required on create.'],
            'enabled' => ['type' => 'boolean', 'description' => 'Whether the task is enabled.'],
            'continue_on_error' => ['type' => 'boolean', 'description' => 'Whether Tactical should continue later actions after a failed action.'],
            'alert_severity' => ['type' => 'string', 'enum' => self::TASK_ALERT_SEVERITIES, 'description' => 'Alert severity for task failures.'],
            'email_alert' => ['type' => 'boolean', 'description' => 'Whether task failures email according to Tactical alert settings.'],
            'text_alert' => ['type' => 'boolean', 'description' => 'Whether task failures text according to Tactical alert settings.'],
            'dashboard_alert' => ['type' => 'boolean', 'description' => 'Whether task failures create dashboard alerts.'],
            'collector_all_output' => ['type' => 'boolean', 'description' => 'Whether collector tasks save all output.'],
            'task_type' => ['type' => 'string', 'enum' => self::TASK_TYPES, 'description' => 'Task schedule type. Include task_type whenever changing schedule fields on update; otherwise schedule fields are rejected to avoid Tactical silently ignoring them.'],
            'run_time_date' => ['type' => 'string', 'description' => 'ISO date/time required for daily, weekly, monthly, monthlydow, and runonce.'],
            'expire_date' => ['type' => 'string', 'description' => 'Optional ISO expiration date/time.'],
            'daily_interval' => ['type' => 'integer', 'description' => 'Daily interval required for daily tasks.'],
            'weekly_interval' => ['type' => 'integer', 'description' => 'Weekly interval required for weekly tasks.'],
            'run_time_bit_weekdays' => ['type' => 'integer', 'description' => 'Tactical weekday bitmask required for weekly and monthlydow tasks.'],
            'monthly_months_of_year' => ['type' => 'integer', 'description' => 'Tactical month bitmask required for monthly and monthlydow tasks.'],
            'monthly_days_of_month' => ['type' => 'integer', 'description' => 'Tactical day-of-month bitmask required for monthly tasks.'],
            'monthly_weeks_of_month' => ['type' => 'integer', 'description' => 'Tactical week-of-month bitmask required for monthlydow tasks.'],
            'task_repetition_duration' => ['type' => 'string', 'description' => 'Optional total repetition window in Tactical shorthand, e.g. "4h" or "1d2h" (d/h/m/s in order, max 10 chars; days need a following time component). Never ISO-8601 "PT…" — Tactical converts the stored shorthand to ISO itself and an ISO input silently breaks scheduling on the agent. Repetition only applies when task_repetition_interval is also set.'],
            'task_repetition_interval' => ['type' => 'string', 'description' => 'Optional gap between repetitions in Tactical shorthand, e.g. "30m" or "4h" (d/h/m/s in order, max 10 chars; days need a following time component). Never ISO-8601 "PT…". Repetition only applies when task_repetition_duration is also set.'],
            'stop_task_at_duration_end' => ['type' => 'boolean', 'description' => 'Whether repetition stops at duration end.'],
            'random_task_delay' => ['type' => 'string', 'description' => 'Optional random start delay in Tactical shorthand, e.g. "10m" (d/h/m/s in order, max 10 chars; days need a following time component). Never ISO-8601 "PT…".'],
            'remove_if_not_scheduled' => ['type' => 'boolean', 'description' => 'Delete expired scheduled task from agent when no longer scheduled.'],
            'run_asap_after_missed' => ['type' => 'boolean', 'description' => 'Run as soon as possible after missed schedule.'],
            'task_instance_policy' => ['type' => 'integer', 'description' => 'Tactical task multiple-instance policy value.'],
            'task_supported_platforms' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => self::TASK_SUPPORTED_PLATFORMS], 'description' => 'Supported agent platforms.'],
            'actions' => [
                'type' => 'array',
                'description' => 'Task actions. Script actions must use script_id (local PSA script catalog id) or unique script_name; the server resolves the Tactical script pk via getScripts. Command actions require shell from the allowlist and command text. Commands and script args are withheld from audits.',
                'items' => ['type' => 'object'],
            ],
        ];

        if ($includeAssignedCheck) {
            $properties['assigned_check'] = ['type' => 'integer', 'description' => 'Tactical check id for task_type=checkfailure. The server verifies it belongs to the selected policy via automation/policies/{policy}/checks/ before task creation.'];
        }

        return $properties;
    }

    /** @return array<string, mixed> */
    private static function taskConfirmProperties(): array
    {
        return [
            'confirm_task_name' => ['type' => 'string', 'description' => 'Typed Tactical task name. Must match the resolved current task name.'],
        ];
    }

    /** @return array<string, mixed> */
    private static function listTasksTool(): array
    {
        return self::tool(
            'tactical_list_tasks',
            'List metadata for all visible Tactical automated tasks via GET tasks/. No task changes are made. Task action command text and script arguments are withheld from the response and audits.',
            self::reasonProperties(),
            ['reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function listAgentTasksTool(): array
    {
        return self::tool(
            'tactical_list_agent_tasks',
            'List Tactical automated tasks visible on one PSA-derived agent via GET agents/{agent}/tasks/. The upstream agent id is resolved from PSA asset_id or hostname; caller-supplied Tactical agent ids are refused.',
            array_merge(self::reasonProperties(), self::endpointSelectorProperties()),
            ['client_id', 'reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function listPolicyTasksTool(): array
    {
        return self::tool(
            'tactical_list_policy_tasks',
            'List Tactical automated tasks attached to one verified automation policy via GET automation/policies/{policy}/tasks/. No task changes are made.',
            array_merge(self::reasonProperties(), self::automationPolicySelectorProperties()),
            ['reason', 'policy_id'],
        );
    }

    /** @return array<string, mixed> */
    private static function createAgentTaskTool(): array
    {
        return self::tool(
            'tactical_create_agent_task',
            'Create one Tactical automated task on a PSA-derived agent using POST tasks/ with the agent field set server-side. Tasks can run scripts or commands on a schedule, so this requires explicit grant, reason, kill-switch, dedup, narrowed TaskSerializer fields, shell allowlists, and getScripts validation for script actions.',
            array_merge(self::reasonProperties(), self::endpointSelectorProperties(), self::taskBodyProperties()),
            ['client_id', 'reason', 'name', 'task_type', 'actions'],
        );
    }

    /** @return array<string, mixed> */
    private static function createPolicyTaskTool(): array
    {
        return self::tool(
            'tactical_create_policy_task',
            'Create one Tactical automated task under a verified automation policy using POST tasks/ with the policy field set server-side. This can schedule scripts or commands for policy-affected devices or bind a checkfailure task to a verified policy check through assigned_check; it requires explicit grant, reason, kill-switch, dedup, narrowed TaskSerializer fields, shell allowlists, getPolicies validation, and getScripts/check validation.',
            array_merge(self::reasonProperties(), self::automationPolicySelectorProperties(), self::taskBodyProperties(includeAssignedCheck: true)),
            ['reason', 'policy_id', 'name', 'task_type', 'actions'],
        );
    }

    /** @return array<string, mixed> */
    private static function getTaskTool(): array
    {
        return self::tool(
            'tactical_get_task',
            'Read one Tactical automated task via GET tasks/{pk}/ after verifying task_id against GET tasks/. Existing task actions can contain secrets, so command text and script arguments are withheld from the response and audits.',
            array_merge(self::reasonProperties(), self::taskSelectorProperties()),
            ['reason', 'task_id'],
        );
    }

    /** @return array<string, mixed> */
    private static function updateTaskTool(): array
    {
        return self::tool(
            'tactical_update_task',
            'Update one Tactical automated task using PUT tasks/{pk}/ after verifying task_id against GET tasks/. Sends only narrowed TaskSerializer fields. To change schedule fields, include task_type and the required schedule fields for that type; metadata-only edits omit task_type so the existing schedule is preserved.',
            array_merge(self::reasonProperties(), self::taskSelectorProperties(), self::taskBodyProperties()),
            ['reason', 'task_id'],
        );
    }

    /** @return array<string, mixed> */
    private static function deleteTaskTool(): array
    {
        return self::tool(
            'tactical_delete_task',
            'Delete one Tactical automated task using DELETE tasks/{pk}/ after verifying task_id against GET tasks/. This can remove a scheduled script/command from an agent or policy and cannot be undone; requires typed task-name confirmation, explicit grant, reason, kill-switch, dedup.',
            array_merge(self::reasonProperties(), self::taskSelectorProperties(), self::taskConfirmProperties()),
            ['reason', 'task_id', 'confirm_task_name'],
        );
    }

    /** @return array<string, mixed> */
    private static function runAgentTaskTool(): array
    {
        return self::tool(
            'tactical_run_agent_task',
            'Run one Tactical agent task now via POST tasks/{pk}/run/ after verifying the task belongs to the PSA-derived agent from GET agents/{agent}/tasks/. This can execute scripts or commands immediately; requires typed hostname and typed task-name confirmation, explicit grant, reason, kill-switch, dedup.',
            array_merge(self::reasonProperties(), self::endpointSelectorProperties(), self::taskSelectorProperties(), self::taskConfirmProperties(), [
                'confirm_hostname' => ['type' => 'string', 'description' => 'Typed Tactical hostname. Must match the PSA-derived Tactical agent.'],
            ]),
            ['client_id', 'reason', 'task_id', 'confirm_hostname', 'confirm_task_name'],
        );
    }

    /** @return array<string, mixed> */
    private static function runPolicyTaskOnAgentTool(): array
    {
        return self::tool(
            'tactical_run_policy_task_on_agent',
            'Run one verified Tactical policy task on one PSA-derived agent via POST tasks/{pk}/run/ with {agent_id} set server-side. Caller-supplied Tactical agent ids are refused. This can execute scripts or commands immediately on the target device; requires typed hostname and task-name confirmation, explicit grant, reason, kill-switch, dedup.',
            array_merge(self::reasonProperties(), self::endpointSelectorProperties(), self::automationPolicySelectorProperties(), self::taskSelectorProperties(), self::taskConfirmProperties(), [
                'confirm_hostname' => ['type' => 'string', 'description' => 'Typed Tactical hostname. Must match the PSA-derived Tactical agent.'],
            ]),
            ['client_id', 'reason', 'policy_id', 'task_id', 'confirm_hostname', 'confirm_task_name'],
        );
    }

    /** @return array<string, mixed> */
    private static function runPolicyTaskAllTool(): array
    {
        return self::tool(
            'tactical_run_policy_task_all',
            'BROAD IMPACT: run one verified Tactical policy task on ALL affected agents under that automation policy via POST automation/tasks/{task}/run/. This can execute scripts or commands across many devices; requires typed policy name, typed task name, exact all-agents confirmation phrase, explicit grant, reason, kill-switch, dedup.',
            array_merge(self::reasonProperties(), self::automationPolicySelectorProperties(), self::taskSelectorProperties(), self::taskConfirmProperties(), [
                'confirm_policy_name' => ['type' => 'string', 'description' => 'Typed Tactical automation policy name. Must match the resolved policy.'],
                'confirm_run_all' => ['type' => 'string', 'description' => "Must exactly be '".self::TASK_RUN_ALL_CONFIRMATION."'."],
            ]),
            ['reason', 'policy_id', 'task_id', 'confirm_policy_name', 'confirm_task_name', 'confirm_run_all'],
        );
    }

    /** @return array<string, mixed> */
    private static function stageRunPolicyTaskAllTool(): array
    {
        return self::tool(
            'tactical_stage_run_policy_task_all',
            'Stage the broad-impact Tactical policy task run for cockpit approval instead of executing immediately. Approval revalidates getPolicies and automation/policies/{policy}/tasks/ before POST automation/tasks/{task}/run/. This can execute scripts or commands on ALL affected agents, so it requires a ticket, typed policy/task confirmation, exact all-agents phrase, explicit grant, reason, kill-switch, dedup.',
            array_merge(self::reasonProperties(), self::automationPolicySelectorProperties(), self::taskSelectorProperties(), self::taskConfirmProperties(), [
                'client_id' => ['type' => 'integer', 'description' => 'PSA client id for the ticket used to hold this staged action.'],
                'ticket_id' => ['type' => 'integer', 'description' => 'PSA ticket id that will receive the cockpit approval item. Must belong to client_id.'],
                'confirm_policy_name' => ['type' => 'string', 'description' => 'Typed Tactical automation policy name. Must match the resolved policy.'],
                'confirm_run_all' => ['type' => 'string', 'description' => "Must exactly be '".self::TASK_RUN_ALL_CONFIRMATION."'."],
            ]),
            ['client_id', 'ticket_id', 'reason', 'policy_id', 'task_id', 'confirm_policy_name', 'confirm_task_name', 'confirm_run_all'],
        );
    }

    /** @return array<string, mixed> */
    private static function patchPolicyProperties(bool $includePolicy = true): array
    {
        $properties = [
            'critical' => ['type' => 'string', 'enum' => self::PATCH_APPROVAL_VALUES, 'description' => 'Approval behavior for critical updates.'],
            'important' => ['type' => 'string', 'enum' => self::PATCH_APPROVAL_VALUES, 'description' => 'Approval behavior for important updates.'],
            'moderate' => ['type' => 'string', 'enum' => self::PATCH_APPROVAL_VALUES, 'description' => 'Approval behavior for moderate updates.'],
            'low' => ['type' => 'string', 'enum' => self::PATCH_APPROVAL_VALUES, 'description' => 'Approval behavior for low updates.'],
            'other' => ['type' => 'string', 'enum' => self::PATCH_APPROVAL_VALUES, 'description' => 'Approval behavior for other updates.'],
            'run_time_hour' => ['type' => 'integer', 'description' => 'Patch run hour. Sent only when supplied.'],
            'run_time_frequency' => ['type' => 'string', 'enum' => self::PATCH_FREQUENCIES, 'description' => 'Patch run frequency.'],
            'run_time_days' => ['type' => 'integer', 'description' => 'Patch run days bitmask/value accepted by Tactical.'],
            'run_time_day' => ['type' => 'integer', 'description' => 'Patch run day accepted by Tactical.'],
            'reboot_after_install' => ['type' => 'string', 'enum' => self::PATCH_REBOOT_VALUES, 'description' => 'Reboot behavior after patch install.'],
            'reprocess_failed_inherit' => ['type' => 'boolean', 'description' => 'Whether failed-update reprocessing inherits.'],
            'reprocess_failed' => ['type' => 'boolean', 'description' => 'Whether to reprocess failed updates.'],
            'reprocess_failed_times' => ['type' => 'integer', 'description' => 'Failed-update reprocess attempts.'],
            'email_if_fail' => ['type' => 'boolean', 'description' => 'Whether Tactical emails on patch failure.'],
        ];

        if ($includePolicy) {
            $properties = ['policy_id' => ['type' => 'integer', 'description' => 'Tactical automation policy id from tactical_list_policies. The server verifies it with getPolicies before using it.']] + $properties;
        }

        return $properties;
    }

    /** @return array<string, mixed> */
    private static function createPatchPolicyTool(): array
    {
        return self::tool(
            'tactical_create_patch_policy',
            'Create a Tactical patch policy attached to one verified automation policy using POST automation/patchpolicy/. The upstream serializer is broad; this tool narrows writes to the confirmed patch-policy field set and verifies policy_id against getPolicies before sending.',
            array_merge(self::reasonProperties(), self::patchPolicyProperties(includePolicy: true)),
            ['reason', 'policy_id'],
        );
    }

    /** @return array<string, mixed> */
    private static function updatePatchPolicyTool(): array
    {
        return self::tool(
            'tactical_update_patch_policy',
            'Update the patch policy currently attached to one verified Tactical automation policy using PUT automation/patchpolicy/{pk}/. The server resolves the patch-policy id from getPolicies and sends only allowlisted patch-policy fields.',
            array_merge(self::reasonProperties(), self::patchPolicyProperties(includePolicy: true)),
            ['reason', 'policy_id'],
        );
    }

    /** @return array<string, mixed> */
    private static function deletePatchPolicyTool(): array
    {
        return self::tool(
            'tactical_delete_patch_policy',
            'Delete the patch policy currently attached to one verified Tactical automation policy using DELETE automation/patchpolicy/{pk}/. This can remove Windows update automation behavior; requires explicit grant, reason, typed policy-name confirmation, kill-switch, dedup, and server-side patch-policy id resolution.',
            array_merge(self::reasonProperties(), [
                'policy_id' => ['type' => 'integer', 'description' => 'Tactical automation policy id from tactical_list_policies. The server resolves its patch-policy id from getPolicies.'],
                'confirm_policy_name' => ['type' => 'string', 'description' => 'Typed Tactical automation policy name.'],
            ]),
            ['reason', 'policy_id', 'confirm_policy_name'],
        );
    }

    /** @return array<string, mixed> */
    private static function resetPatchPoliciesTool(): array
    {
        return self::tool(
            'tactical_reset_patch_policies',
            'Directly bulk reset Tactical patch policies to inherit for the PSA client-derived Tactical client or site using POST automation/patchpolicy/reset/. This can affect many endpoints; the global empty-body reset is intentionally not exposed. Requires explicit grant, reason, typed client-name confirmation, kill-switch, dedup, and server-derived client/site ids.',
            array_merge(self::reasonProperties(), [
                'scope' => ['type' => 'string', 'enum' => ['site', 'client'], 'description' => 'Reset scope derived from the PSA client Tactical site mapping. Default site.'],
                'confirm_client_name' => ['type' => 'string', 'description' => 'Typed PSA client name for direct bulk reset confirmation.'],
            ]),
            ['reason', 'confirm_client_name'],
        );
    }

    /** @return array<string, mixed> */
    private static function stageResetPatchPoliciesTool(): array
    {
        return self::tool(
            'tactical_stage_reset_patch_policies',
            'Stage a bulk reset of Tactical patch policies to inherit for the PSA client-derived Tactical client or site. The MCP call makes no reset call; cockpit approval re-derives the Tactical client/site scope, re-checks kill-switch, then POSTs automation/patchpolicy/reset/.',
            array_merge(self::reasonProperties(), [
                'ticket_id' => ['type' => 'integer', 'description' => 'Required ticket ID anchoring the cockpit approval. The ticket must belong to client_id.'],
                'scope' => ['type' => 'string', 'enum' => ['site', 'client'], 'description' => 'Reset scope derived from the PSA client Tactical site mapping. Default site.'],
            ]),
            ['ticket_id', 'reason'],
        );
    }
}
