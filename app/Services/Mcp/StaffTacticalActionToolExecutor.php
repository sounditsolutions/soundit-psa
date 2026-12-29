<?php

namespace App\Services\Mcp;

use App\Enums\TechnicianRunState;
use App\Enums\TechnicianTier;
use App\Models\Asset;
use App\Models\TacticalActionLog;
use App\Models\TacticalScript;
use App\Models\TechnicianActionLog;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\User;
use App\Rules\SafeTacticalWebUrl;
use App\Services\Tactical\Actions\ActionRedactor;
use App\Services\Tactical\Actions\InvalidActionParams;
use App\Services\Tactical\Actions\PatchAction;
use App\Services\Tactical\Actions\PatchInstallAction;
use App\Services\Tactical\Actions\PatchScanAction;
use App\Services\Tactical\Actions\RebootAction;
use App\Services\Tactical\Actions\RecoverAction;
use App\Services\Tactical\Actions\RemoteControlAction;
use App\Services\Tactical\Actions\RunCommandAction;
use App\Services\Tactical\Actions\RunScriptAction;
use App\Services\Tactical\Actions\ServiceControlAction;
use App\Services\Tactical\Actions\ServiceStartTypeAction;
use App\Services\Tactical\Actions\SetMaintenanceAction;
use App\Services\Tactical\Actions\ShutdownAction;
use App\Services\Tactical\Actions\TacticalAction;
use App\Services\Tactical\Actions\TacticalActionResult;
use App\Services\Tactical\DetailSyncResult;
use App\Services\Tactical\MatchingSendLock;
use App\Services\Tactical\TacticalActionConfirmToken;
use App\Services\Tactical\TacticalActionService;
use App\Services\Tactical\TacticalClient;
use App\Services\Tactical\TacticalClientException;
use App\Services\Tactical\TacticalDeviceSyncService;
use App\Services\Technician\Scheduled\ExecuteAt;
use App\Services\Technician\TechnicianApprovalResult;
use App\Support\TacticalConfig;
use App\Support\TechnicianConfig;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class StaffTacticalActionToolExecutor
{
    private const DIRECT_DEDUP_HOURS = 24;

    /**
     * #6312: the note appended to the offline-queue result when its technician_action_logs insert
     * threw. #6507: it names that row, because the bus has already written a tactical_action_logs
     * row for the same request.
     */
    private const AUDIT_NOT_WRITTEN = 'The technician action log row for this request was not written.';

    /**
     * #6508 / #6516: the decline when enqueueOfflineRun() finds a database transaction open
     * around it, so a queue write could not commit on its own.
     */
    private const NOT_QUEUED_OUTER_TRANSACTION = 'The Tactical call was classified as device offline, and the action was not queued: this request was running inside an open database transaction. Check the run\'s current state before acting on it again.';

    /**
     * #6508 / #6516: the same decline on a reconnect-run. That run was queued before this request
     * and is released back to QueuedOffline with its queue fields untouched, so it is not told it
     * was not queued.
     */
    private const QUEUE_NOT_UPDATED_OUTER_TRANSACTION = 'The Tactical call was classified as device offline on a queued re-run, and this request did not update the offline queue: it was running inside an open database transaction. Check the run\'s current state before acting on it again.';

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
        'tactical_script_id',
        'service_id',
        'svcname',
        'upstream_service_name',
        'tactical_service_name',
        'winupdate_id',
        'update_id',
        'update_pk',
        'patch_pk',
        'upstream_winupdate_id',
        'tactical_patch_id',
    ];

    /** @var array<string, int> */
    private const COOLDOWNS = [
        'tactical_run_script' => 0,
        'tactical_stage_script' => 0,
        // 0 = no dispatch cooldown, per Charlie's ruling 2026-08-25 (T-22782: a failed
        // dispatch armed the window and blocked the live retry). Keep explicit zero
        // keys. B1 also zeros every fallback and the per-ticket proposal timers:
        // direct dispatch, staging and approval-time timer checks are all disabled.
        'tactical_run_command' => 0,
        'tactical_stage_command' => 0,
        'tactical_reboot_device' => 0,
        'tactical_stage_reboot' => 0,
        'tactical_shutdown_device' => 0,
        'tactical_stage_shutdown' => 0,
        'tactical_recover_mesh' => 0,
        'tactical_stage_recover_mesh' => 0,
        'tactical_set_maintenance' => 0,
        'tactical_stage_maintenance' => 0,
        'tactical_open_remote_control' => 0,
        'tactical_stage_open_remote_control' => 0,
        'tactical_refresh_device_snapshot' => 0,
        'tactical_start_service' => 0,
        'tactical_stage_start_service' => 0,
        'tactical_stop_service' => 0,
        'tactical_stage_stop_service' => 0,
        'tactical_restart_service' => 0,
        'tactical_stage_restart_service' => 0,
        'tactical_set_service_start_type' => 0,
        'tactical_scan_patches' => 0,
        'tactical_set_patch_action' => 0,
        'tactical_install_approved_patches' => 0,
        'tactical_stage_install_approved_patches' => 0,
    ];

    /** @var array<string, string> */
    private const STAGED_TO_DIRECT = [
        'tactical_stage_script' => 'tactical_run_script',
        'tactical_stage_command' => 'tactical_run_command',
        'tactical_stage_reboot' => 'tactical_reboot_device',
        'tactical_stage_shutdown' => 'tactical_shutdown_device',
        'tactical_stage_recover_mesh' => 'tactical_recover_mesh',
        'tactical_stage_maintenance' => 'tactical_set_maintenance',
        'tactical_stage_open_remote_control' => 'tactical_open_remote_control',
        'tactical_stage_start_service' => 'tactical_start_service',
        'tactical_stage_stop_service' => 'tactical_stop_service',
        'tactical_stage_restart_service' => 'tactical_restart_service',
        'tactical_stage_install_approved_patches' => 'tactical_install_approved_patches',
    ];

    public function __construct(
        private readonly TacticalActionService $bus,
        private readonly TacticalClient $client,
        private readonly TacticalDeviceSyncService $sync,
        private readonly ActionRedactor $redactor,
    ) {}

    /** @return array<int, array<string, mixed>> */
    public static function definitions(): array
    {
        return [
            self::runScriptTool(),
            self::stageScriptTool(),
            self::runCommandTool(),
            self::stageCommandTool(),
            self::rebootTool(),
            self::stageRebootTool(),
            self::shutdownTool(),
            self::stageShutdownTool(),
            self::recoverTool(),
            self::stageRecoverTool(),
            self::setMaintenanceTool(),
            self::stageMaintenanceTool(),
            self::remoteControlTool(),
            self::stageOpenRemoteControlTool(),
            self::refreshSnapshotTool(),
            self::startServiceTool(),
            self::stageStartServiceTool(),
            self::stopServiceTool(),
            self::stageStopServiceTool(),
            self::restartServiceTool(),
            self::stageRestartServiceTool(),
            self::setServiceStartTypeTool(),
            self::scanPatchesTool(),
            self::setPatchActionTool(),
            self::installApprovedPatchesTool(),
            self::stageInstallApprovedPatchesTool(),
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
        return self::handles($toolName);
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
    public function execute(string $name, array $arguments, int $clientId, string $actorLabel, ?int $scheduledTokenId = null, ?ExecuteAt $executeAt = null, ?string $tokenLabel = null): array
    {
        if (! TacticalConfig::isEnabled()) {
            return ['error' => 'Tactical RMM is disabled or not configured'];
        }

        if (isset(self::STAGED_TO_DIRECT[$name])) {
            $staged = $this->stageAction($name, $arguments, $clientId, $actorLabel, $scheduledTokenId, $executeAt, $tokenLabel);

            return $this->admitDirectlyIfRequested($staged, $scheduledTokenId, $executeAt);
        }
        if ($executeAt !== null) {
            // The controller strips execute_at on the staged path only; a direct call
            // carrying one is a programming error, never a silent run-now.
            return ['error' => ExecuteAt::refusalFor($name)];
        }

        return match ($name) {
            'tactical_run_script',
            'tactical_run_command',
            'tactical_reboot_device',
            'tactical_shutdown_device',
            'tactical_recover_mesh',
            'tactical_set_maintenance',
            'tactical_start_service',
            'tactical_stop_service',
            'tactical_restart_service',
            'tactical_set_service_start_type',
            'tactical_scan_patches',
            'tactical_set_patch_action',
            'tactical_install_approved_patches' => $this->executeBusTool($name, $arguments, $clientId, $actorLabel),
            'tactical_open_remote_control' => $this->openRemoteControl($arguments, $clientId, $actorLabel),
            'tactical_refresh_device_snapshot' => $this->refreshSnapshot($arguments, $clientId, $actorLabel),
            default => ['error' => "Unknown Tactical action tool: {$name}"],
        };
    }

    public function approveStagedRun(TechnicianRun $run, int $approverId): TechnicianApprovalResult
    {
        if (! TacticalConfig::isEnabled()) {
            return new TechnicianApprovalResult('gate_declined', message: 'Tactical RMM is disabled or not configured');
        }

        if (! self::isStagedActionType($run->action_type) || ! $run->claimForExecution()) {
            return new TechnicianApprovalResult('already_handled');
        }

        return $this->executeClaimedRun($run, $approverId, TechnicianRunState::AwaitingApproval);
    }

    /**
     * Re-run a queued_offline action when its device returns online (bd psa-xr84).
     * Claims the queued run and drives it through the SAME gate-checked execution as
     * a live approval (kill-switch, cooldown, payload revalidation, asset/ticket
     * links all re-verified), so a delayed run is indistinguishable from a direct
     * one. Attribution reuses the original approver stored at enqueue. A gate decline
     * or a still-offline device releases the run back to the queue for the next sweep
     * rather than the human approval lane.
     */
    public function runQueuedOnReconnect(TechnicianRun $run): TechnicianApprovalResult
    {
        if (! TacticalConfig::isEnabled()) {
            return new TechnicianApprovalResult('gate_declined', message: 'Tactical RMM is disabled or not configured');
        }

        $approverId = (int) ($run->proposed_meta['queued_approver_id'] ?? 0);

        if (! self::isStagedActionType($run->action_type) || ! $run->claimQueuedForExecution()) {
            return new TechnicianApprovalResult('already_handled');
        }

        return $this->executeClaimedRun($run, $approverId, TechnicianRunState::QueuedOffline);
    }

    /**
     * The gate-checked execution shared by a live approval and a reconnect-run. The
     * run is already claimed (executing); $releaseState is where a gate decline or
     * error returns it — AwaitingApproval for a live approval, QueuedOffline for a
     * reconnect-run so the queue keeps waiting for the device.
     */
    private function executeClaimedRun(TechnicianRun $run, int $approverId, TechnicianRunState $releaseState): TechnicianApprovalResult
    {
        try {
            $payload = $this->decryptRunPayload($run);
            if ($payload === null) {
                $run->releaseClaimTo($releaseState);

                return new TechnicianApprovalResult('gate_declined');
            }

            $directTool = (string) ($payload['direct_tool'] ?? '');
            if (! isset(self::STAGED_TO_DIRECT[$run->action_type]) || self::STAGED_TO_DIRECT[$run->action_type] !== $directTool) {
                $run->releaseClaimTo($releaseState);

                return new TechnicianApprovalResult('gate_declined');
            }

            $asset = Asset::with('tacticalAsset')->find((int) ($payload['asset_id'] ?? 0));
            $ticket = Ticket::automationVisible()->find((int) ($payload['ticket_id'] ?? 0));
            if (! $asset || ! $ticket || (int) $ticket->client_id !== (int) $run->client_id) {
                $run->releaseClaimTo($releaseState);

                return new TechnicianApprovalResult('gate_declined');
            }

            if (! $ticket->assets()->where('assets.id', $asset->id)->exists()) {
                $run->releaseClaimTo($releaseState);

                return new TechnicianApprovalResult('gate_declined');
            }

            if ($error = $this->linkedAgentError($asset)) {
                $this->auditAttempt($run->action_type, 'rejected', (int) $run->client_id, $ticket, $asset, $run->content_hash, $error, $this->approverLabel($approverId), $run->id, $approverId);
                $run->releaseClaimTo($releaseState);

                return new TechnicianApprovalResult('gate_declined');
            }

            if (TechnicianConfig::killSwitchEngaged()) {
                $this->auditAttempt($run->action_type, 'blocked', (int) $run->client_id, $ticket, $asset, $run->content_hash, 'Technician kill-switch engaged; staged Tactical action refused.', $this->approverLabel($approverId), $run->id, $approverId);
                $run->releaseClaimTo($releaseState);

                return new TechnicianApprovalResult('gate_declined');
            }

            $payload = $this->revalidateStagedPayload($payload, $asset);
            if (isset($payload['error'])) {
                $this->auditAttempt($run->action_type, 'rejected', (int) $run->client_id, $ticket, $asset, $run->content_hash, (string) $payload['error'], $this->approverLabel($approverId), $run->id, $approverId);
                $run->releaseClaimTo($releaseState);

                return new TechnicianApprovalResult('gate_declined');
            }

            if ($this->cooldownActive($directTool, $asset, $ticket, self::COOLDOWNS[$directTool] ?? 0)) {
                $this->auditAttempt($run->action_type, 'blocked', (int) $run->client_id, $ticket, $asset, $run->content_hash, 'Tactical staged action cooldown active; approval refused before upstream call.', $this->approverLabel($approverId), $run->id, $approverId);
                $run->releaseClaimTo($releaseState);

                return new TechnicianApprovalResult('gate_declined');
            }

            [$action, $params] = $this->actionAndParamsFromPayload($directTool, $payload);
            $approver = User::find($approverId);
            $token = $this->confirmTokenFor($action, $asset, $params, $approver?->id);
            $result = $this->bus->dispatch(
                $action,
                $asset,
                $approver,
                $params,
                $token,
                $this->approverLabel($approverId),
                $ticket->id,
            );

            // Offline device (bd psa-xr84): instead of the silent dead-end, park the
            // approved action in the queue to auto-run on reconnect. v1 = scripts only.
            $agentId = (string) ($asset->tacticalAsset->agent_id ?? '');
            $willQueue = $result->isOffline()
                && $agentId !== ''
                && $directTool === 'tactical_run_script'
                && TacticalConfig::offlineQueueEnabled();

            // #6254: the queue attempt is audited by enqueueOfflineRun() once its outcome is
            // known, so a lost claim-owner fence never leaves a queued_offline row behind.
            if ($willQueue) {
                return $this->enqueueOfflineRun($run, $agentId, $directTool, $params, $approverId, $ticket, $asset, $result, $releaseState);
            }

            $status = $result->isOk() ? 'executed' : $result->status;
            $this->auditAttempt(
                $run->action_type,
                $status,
                (int) $run->client_id,
                $ticket,
                $asset,
                $run->content_hash,
                $this->approvalSummary($run, $result),
                $this->approverLabel($approverId),
                $run->id,
                $approverId,
            );

            // #3971: the action may have run, so the run is NOT released for
            // re-approval or re-queue. It is landed Done rather than left in
            // Executing, where no cockpit lane shows it and the stale-claim
            // reaper only logs it; the outcome_unknown audit row above records
            // what happened.
            // #8354, #9584: a script or a command can also end here after an answer that did not
            // show whether it ran, so the text does not say that Tactical never answered.
            if ($result->isOutcomeUnknown()) {
                $unknownText = $directTool === 'tactical_run_script'
                    ? 'The approved script was sent, but Tactical gave no answer that shows whether it ran; it may have run.'
                    : 'The approved command was sent, but Tactical gave no answer that shows whether it ran; it may have run.';

                // #6197: advanceTo() refuses when another claim now holds the run. Then this
                // request neither closed nor reopened it, and the text says only that.
                if (! $run->advanceTo(TechnicianRunState::Done)) {
                    return new TechnicianApprovalResult('gate_declined', message: $unknownText.' The run was not closed: this request no longer holds it, and this request did not reopen it. Check the device to find out whether it ran, and check the run before acting on it again.');
                }

                return new TechnicianApprovalResult('gate_declined', message: $unknownText.' The run is closed, not reopened for re-approval. Check the device to find out whether it ran.');
            }

            // Card 6b0dadb1: no_output means the command was sent and the agent answered with
            // no output and no numeric retcode, so it may have run. Like the #3971 arm above, the run
            // is landed Done, never released for re-approval; the no_output audit row above
            // records what happened.
            if ($result->status === 'no_output') {
                // #6197: advanceTo() refuses when another claim now holds the run. Then this
                // request neither closed nor reopened it, and the text says only that.
                if (! $run->advanceTo(TechnicianRunState::Done)) {
                    return new TechnicianApprovalResult('gate_declined', message: 'The approved command was sent and the agent answered, but no output was captured (retcode unknown); the command may have run. The run was not closed: this request no longer holds it, and this request did not reopen it. Check the device to see what it did, and check the run before acting on it again.');
                }

                return new TechnicianApprovalResult('gate_declined', message: 'The approved command was sent and the agent answered, but no output was captured (retcode unknown); the command may have run. The run is closed, not reopened for re-approval. Check the device to see what it did.');
            }

            if (! $result->isOk()) {
                $run->releaseClaimTo($releaseState);

                // #3971: the bus rejects only at parameter validation, and the stored
                // parameters cannot change at approval, so every later approval is
                // rejected the same way (e.g. a command staged under the old 600s max).
                if ($result->status === 'rejected' && $releaseState === TechnicianRunState::AwaitingApproval) {
                    return new TechnicianApprovalResult('gate_declined', message: 'The approved parameters are no longer accepted, so nothing was sent: '.$result->message.' Approving again will be refused the same way; deny this proposal and stage it again with accepted parameters.');
                }

                // #3971: the bus blocks only before execute(), so nothing was sent. Its
                // message is the reason; for the outcome_unknown hold, that reason is
                // that the command may already have run, which the approver must see.
                if ($result->status === 'blocked') {
                    return new TechnicianApprovalResult('gate_declined', message: 'Nothing was sent: '.$result->message);
                }

                return new TechnicianApprovalResult('gate_declined');
            }

            // #6197: the action executed, but a lost claim-owner fence means the run was not
            // closed here. Not a retry either, so it goes out on the error channel
            // (executed_with_fault), which carries no one-time secret.
            if (! $run->advanceTo(TechnicianRunState::Done)) {
                return new TechnicianApprovalResult('executed_with_fault', message: 'The approved Tactical action executed, but the run was not closed because this request no longer holds it. Do NOT re-approve it; check the device and the run.');
            }

            // psa-5s4r2 Increment 2 — remote-control is the one staged action that
            // returns a LIVE MeshCentral URL, minted fresh at THIS approval. It rides
            // on the result's TRANSIENT sessionUrl (never stdout), so the bus audit
            // above did not persist it. Hand it to the approver over the one-time
            // credential channel: the cockpit controller emits it JSON-only +
            // Cache-Control:no-store and never flashes it to the session. Every other
            // staged action has no such value and returns the plain 'executed'.
            if ($directTool === 'tactical_open_remote_control' && $result->sessionUrl !== null && $result->sessionUrl !== '') {
                return new TechnicianApprovalResult(
                    'executed',
                    message: 'Remote-control session link is ready — open it now. It is shown once and is never stored.',
                    secret: $result->sessionUrl,
                );
            }

            return new TechnicianApprovalResult('executed');
        } catch (\Throwable $e) {
            $run->releaseClaimTo($releaseState);

            throw $e;
        }
    }

    /**
     * Park a claimed (executing) run in the offline queue, or coalesce onto an
     * identical one already waiting (bd psa-xr84 §5). Dedup key = (agent, script,
     * args): a duplicate approval bumps the existing row's coalesce_count and this
     * run supersedes rather than creating a second queued row. The approver is
     * persisted so the eventual reconnect-run attributes its audit correctly.
     *
     * #6254: the audit row is written after the queue attempt: queued_offline when the run was
     * queued or coalesced, and the bus status with a not-queued summary when the claim-owner
     * fence was lost.
     *
     * #6312 / #6508 / #6516: the catch around the audit insert below relies on one premise: no
     * database transaction is open around this method, so parkOrCoalesce()'s DB::transaction is
     * the outermost one and has committed before the audit row is written. The premise is
     * enforced, not assumed: outerTransactionOpen() checks it before the queue write, and when it
     * fails this request writes nothing to the queue, the bus status is audited, the claim release
     * to $releaseState is attempted as when the offline queue is disabled, and the result is a
     * decline. #6675: when that fenced release returns false, a best-effort warning names the run
     * as not released (a log call that throws is swallowed, as for #6664); the decline and the
     * audit row say nothing about the release either way.
     * A live approval is told it was not queued (NOT_QUEUED_OUTER_TRANSACTION); a reconnect-run,
     * released back to QueuedOffline with its queue fields untouched, is told that the queue was
     * not updated (QUEUE_NOT_UPDATED_OUTER_TRANSACTION), and its audit summary says the same.
     * With the premise holding, an audit insert failure cannot
     * undo the queue outcome: it is caught and logged by class only (C-56: a QueryException's
     * message carries the INSERT's bound values), and the result is the normal-path result with
     * the AUDIT_NOT_WRITTEN note appended to its message (#6512). #6521: the cockpit renders
     * fixed text for queued_offline and does not show that message, so on the queued arm the
     * note reaches the result, not the approver.
     *
     * The guard arm's audit insert is best-effort like the other two (r1 diff:4): if it throws,
     * its class is logged, the claim release is still attempted and the decline still returned,
     * with the AUDIT_NOT_WRITTEN note appended to its message. #6664: that error log is itself
     * best-effort, so a log call that throws there does not skip the release or the decline.
     *
     * #6312 scenario (b): when parkOrCoalesce() itself throws, a best-effort audit row records
     * the bus status and that the queue write raised an error; the exception is then rethrown
     * unchanged, and executeClaimedRun()'s catch releases the claim as before.
     */
    private function enqueueOfflineRun(TechnicianRun $run, string $agentId, string $directTool, array $params, int $approverId, Ticket $ticket, Asset $asset, TacticalActionResult $busResult, TechnicianRunState $releaseState): TechnicianApprovalResult
    {
        if ($this->outerTransactionOpen($run)) {
            // A reconnect-run is released back to QueuedOffline with its queue fields intact, so
            // only a live approval may be told it was not queued.
            $requeued = $releaseState === TechnicianRunState::QueuedOffline;
            Log::error('[Tactical] offline queue refused: a database transaction is open around the queue write', [
                'run_id' => $run->id, 'status' => $busResult->status,
            ]);
            $declined = new TechnicianApprovalResult('gate_declined', message: $requeued ? self::QUEUE_NOT_UPDATED_OUTER_TRANSACTION : self::NOT_QUEUED_OUTER_TRANSACTION);
            try {
                $this->auditAttempt(
                    $run->action_type,
                    $busResult->status,
                    (int) $run->client_id,
                    $ticket,
                    $asset,
                    $run->content_hash,
                    $requeued
                        ? "Operator-approved {$run->action_type} {$busResult->status}; offline queue not updated: a database transaction was open around this request."
                        : "Operator-approved {$run->action_type} {$busResult->status}; not queued: a database transaction was open around this request.",
                    $this->approverLabel($approverId),
                    $run->id,
                    $approverId,
                );
            } catch (\Throwable $auditError) {
                // #6664: this log is best-effort: if it throws, the release below still runs and
                // the decline is still returned.
                try {
                    Log::error('[Tactical] offline queue audit row not written', [
                        'run_id' => $run->id, 'status' => $busResult->status, 'exception' => $auditError::class,
                    ]);
                } catch (\Throwable) {
                }
                $declined = self::withAuditNotWritten($declined);
            }
            // #6675: releaseClaimTo() is a claim-owner-fenced compare-and-set. When it returns
            // false this request did not release the run, so a best-effort warning records that:
            // like the #6664 log, a log call that throws is swallowed and the decline is still returned.
            if (! $run->releaseClaimTo($releaseState)) {
                try {
                    Log::warning('[Tactical] offline queue refused and the run was not released', [
                        'run_id' => $run->id, 'status' => $busResult->status,
                    ]);
                } catch (\Throwable) {
                }
            }

            return $declined;
        }

        $dedupKey = $this->queueDedupKey($agentId, $directTool, $params);

        try {
            $queued = $this->parkOrCoalesce($run, $agentId, $dedupKey, $approverId);
        } catch (\Throwable $e) {
            Log::error('[Tactical] offline queue write failed', ['run_id' => $run->id, 'exception' => $e::class]);
            try {
                $this->auditAttempt(
                    $run->action_type,
                    $busResult->status,
                    (int) $run->client_id,
                    $ticket,
                    $asset,
                    $run->content_hash,
                    "Operator-approved {$run->action_type} {$busResult->status}; the offline queue write raised an error.",
                    $this->approverLabel($approverId),
                    $run->id,
                    $approverId,
                );
            } catch (\Throwable $auditError) {
                Log::error('[Tactical] offline queue audit row not written', [
                    'run_id' => $run->id, 'status' => $busResult->status, 'exception' => $auditError::class,
                ]);
            }

            throw $e;
        }

        $status = $queued ? 'queued_offline' : $busResult->status;
        $result = $queued ? new TechnicianApprovalResult('queued_offline') : self::notQueuedOffline();

        try {
            $this->auditAttempt(
                $run->action_type,
                $status,
                (int) $run->client_id,
                $ticket,
                $asset,
                $run->content_hash,
                $queued ? $this->approvalSummary($run, $busResult) : "Operator-approved {$run->action_type} {$busResult->status}; not queued: this request no longer holds the run.",
                $this->approverLabel($approverId),
                $run->id,
                $approverId,
            );
        } catch (\Throwable $e) {
            Log::error('[Tactical] offline queue audit row not written', [
                'run_id' => $run->id, 'status' => $status, 'exception' => $e::class,
            ]);

            return self::withAuditNotWritten($result);
        }

        return $result;
    }

    /**
     * #6508 / #6516: whether a database transaction is open around the caller on the run's
     * connection. When the container has a 'db.transactions' binding, it calls
     * callbackApplicableTransactions() on that bound manager and looks for an entry whose
     * connection name is the run's; the call is the same whichever manager class is bound.
     * When nothing is bound, it falls back to the connection's raw transactionLevel() > 0.
     *
     * Measured: TacticalOfflineQueueProductionTransactionTest asserts the base
     * DatabaseTransactionsManager is bound and the default connection is at level 0, then shows
     * that no outer transaction does not fire the guard and exactly one outer DB::transaction
     * does. In TacticalOfflineQueueApprovalTest, the four tests that call assertTestingManager()
     * assert the RefreshDatabase testing DatabaseTransactionsManager is bound and the default
     * connection is at level 1, and with one outer DB::transaction the guard fires (in all four).
     * Two of them also approve with no outer transaction,
     * test_the_outer_transaction_guard_does_not_fire_without_one_and_guards_the_reconnect_run and
     * test_a_reconnect_run_decline_whose_audit_insert_fails_still_declines_and_ends_queued_offline;
     * in both, that the guard does not fire is read from the approval's queued_offline result
     * status. Both test classes read the default connection
     * (DB::connection()), not the run's own: that the guard's connection is the default one, and
     * that the one transaction at level 1 is the RefreshDatabase wrapper, are inferred, not
     * asserted. Not measured: the no-bound-manager fallback; no test reaches it.
     */
    private function outerTransactionOpen(TechnicianRun $run): bool
    {
        $connection = $run->getConnection();
        if (! app()->bound('db.transactions')) {
            return $connection->transactionLevel() > 0;
        }
        $connection = $connection->getName();

        return app('db.transactions')->callbackApplicableTransactions()
            ->contains(fn ($transaction) => $transaction->connection === $connection);
    }

    /** #6512: the normal-path result with the audit-not-written note appended to its message. */
    private static function withAuditNotWritten(TechnicianApprovalResult $result): TechnicianApprovalResult
    {
        return new TechnicianApprovalResult(
            $result->status,
            noteId: $result->noteId,
            message: ltrim(($result->message ?? '').' '.self::AUDIT_NOT_WRITTEN),
            secret: $result->secret,
        );
    }

    /** Park the run, or coalesce it onto an identical queued row. False when the fence was lost. */
    private function parkOrCoalesce(TechnicianRun $run, string $agentId, string $dedupKey, int $approverId): bool
    {
        return DB::transaction(function () use ($run, $agentId, $dedupKey, $approverId): bool {
            // Coalesce onto an identical queued action already waiting. lockForUpdate +
            // the transaction serialize near-concurrent enqueues on MariaDB (no-op on
            // SQLite, which serializes writes anyway); sweepAgent additionally de-dups
            // by key at run time, and the per-asset cooldown re-check blocks a duplicate
            // run — so a duplicate queued row cannot fire the same script twice.
            $existing = TechnicianRun::query()
                ->where('state', TechnicianRunState::QueuedOffline->value)
                ->where('queued_dedup_key', $dedupKey)
                ->whereKeyNot($run->getKey())
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                // #6197 / #6263: supersede first, under the claim-owner fence, which holds only
                // while the run is still Executing under this request's claim. A holder whose run
                // was claimed again, or moved on by another path, neither supersedes it nor
                // counts onto the queued row.
                if (! $run->advanceTo(TechnicianRunState::Superseded)) {
                    return false;
                }
                $existing->increment('coalesce_count');

                return true;
            }

            // Preserve the original window on a re-queue (failed reconnect-run); a fresh
            // approval (queued_at/expires_at null, incl. after a reconfirm) starts a new one.
            $queuedAt = $run->queued_at ?? now();
            $expiresAt = $run->expires_at ?? now()->addDays(TacticalConfig::offlineQueueExpiryDays());

            // Approver folded into the CAS update — no second write to race a concurrent
            // cancel/expire. A false result means this request no longer holds the claim:
            // the run left Executing, or (#6197) another claim now holds it. Nothing queued.
            return $run->queueForOffline($agentId, $dedupKey, $queuedAt, $expiresAt, ['queued_approver_id' => $approverId]);
        });
    }

    /**
     * #6197: the decline when the offline queue write lost its claim-owner CAS. #6255 / #6271:
     * it says only what holds on every path that reaches it: the bus classified the call as
     * offline (a transport failure is classified so too), and the run was not queued by this
     * request, which is a live approval or the reconnect sweep.
     */
    private static function notQueuedOffline(): TechnicianApprovalResult
    {
        return new TechnicianApprovalResult('gate_declined', message: 'The Tactical call was classified as device offline, and the action was not queued: this request no longer holds the run. Check its current state before acting on it again.');
    }

    /** sha256 of (agent, direct tool, canonical params) — one queued row per identical action. */
    private function queueDedupKey(string $agentId, string $directTool, array $params): string
    {
        return hash('sha256', (string) json_encode([
            'agent' => $agentId,
            'tool' => $directTool,
            'params' => $this->canonical($params),
        ]));
    }

    /** @return array<string, mixed> */
    private function executeBusTool(string $tool, array $arguments, int $clientId, string $actorLabel): array
    {
        $context = $this->context($tool, $arguments, $clientId, $actorLabel, requireTicket: false);
        if (isset($context['error'])) {
            return ['error' => $context['error']];
        }

        /** @var Asset $asset */
        $asset = $context['asset'];
        /** @var Ticket|null $ticket */
        $ticket = $context['ticket'];
        $reason = $context['reason'];

        if ($error = $this->confirmHostnameError($tool, $arguments, $asset)) {
            $contentHash = $this->contentHash($tool, $clientId, $asset->id, $ticket?->id, $arguments);
            $this->auditAttempt($tool, 'rejected', $clientId, $ticket, $asset, $contentHash, $error, $actorLabel);

            return ['error' => $error];
        }

        $prepared = $this->prepareArgumentsForTool($tool, $arguments, $asset);
        if (isset($prepared['error'])) {
            $contentHash = $this->contentHash($tool, $clientId, $asset->id, $ticket?->id, $arguments);
            $this->auditAttempt($tool, 'rejected', $clientId, $ticket, $asset, $contentHash, (string) $prepared['error'], $actorLabel);

            return ['error' => $prepared['error']];
        }
        $arguments = $prepared['arguments'] ?? $arguments;

        [$action, $params, $paramError] = $this->actionAndParamsFromArguments($tool, $arguments);
        $contentHash = $this->contentHash($tool, $clientId, $asset->id, $ticket?->id, $params ?: $arguments);

        if ($paramError !== null) {
            $result = $this->bus->dispatch($action, $asset, null, $params ?: $arguments, null, $actorLabel, $ticket?->id);
            $this->auditAttempt($tool, $result->status, $clientId, $ticket, $asset, $contentHash, $paramError, $actorLabel);

            return ['error' => $paramError, 'tactical_status' => $result->status];
        }

        if ($error = $this->confirmServiceNameError($tool, $arguments, $params)) {
            $this->auditAttempt($tool, 'rejected', $clientId, $ticket, $asset, $contentHash, $error, $actorLabel);

            return ['error' => $error];
        }

        if ($error = $this->confirmPatchInstallError($tool, $arguments)) {
            $this->auditAttempt($tool, 'rejected', $clientId, $ticket, $asset, $contentHash, $error, $actorLabel);

            return ['error' => $error];
        }

        // Taken before the checks on earlier calls and held while this call writes its own
        // technician_action_logs row, which is what those checks read. It is given back without
        // that row when the send throws, or when the row of a refused call cannot be written.
        // When a send was tried and its row, here or in the bus, cannot be written, the lock stays
        // until it ends by itself. When the lock is busy or unavailable, dispatch() refuses and says why.
        $matchingSend = $this->bus->takeMatchingSendLock($action, $asset, $params);
        try {
            if ($matchingSend === null || $matchingSend->isHeld()) {
                $refusal = $this->refusalFromEarlierCalls($tool, $clientId, $ticket, $asset, $contentHash, $actorLabel);
                if ($refusal !== null) {
                    return $refusal;
                }
            }

            return $this->dispatchAndAudit($tool, $action, $params, $clientId, $ticket, $asset, $contentHash, $reason, $actorLabel, $matchingSend);
        } finally {
            $matchingSend?->release();
        }
    }

    /**
     * The direct lane's own checks: an identical call in the last 24 hours, or a cooldown.
     *
     * @return array<string, mixed>|null the answer to the caller, or null when nothing holds the call
     */
    private function refusalFromEarlierCalls(string $tool, int $clientId, ?Ticket $ticket, Asset $asset, string $contentHash, string $actorLabel): ?array
    {
        if ($this->alreadyExecuted($tool, $clientId, $contentHash)) {
            $this->auditAttempt($tool, 'blocked', $clientId, $ticket, $asset, $contentHash, "Duplicate {$tool} suppressed; no {$tool} was sent.", $actorLabel);

            return [
                'success' => true,
                'idempotent' => true,
                'message' => "Already executed identical Tactical action recently; no {$tool} was sent.",
            ];
        }

        // #3971: an identical action whose last send ended outcome_unknown
        // may have run, so it is not re-sent on the assumption that it did not.
        if ($unknownAt = $this->outcomeUnknownRecently($tool, $clientId, $contentHash)) {
            $message = "An identical {$tool} was sent within the last ".self::DIRECT_DEDUP_HOURS." hours and its outcome is unknown; it may have run. No {$tool} was sent: identical re-sends are refused for ".self::DIRECT_DEDUP_HOURS.' hours after an unknown outcome. Check the device to find out whether it ran.'.$this->scriptHoldEnd($tool, $unknownAt);
            $this->auditAttempt($tool, 'blocked', $clientId, $ticket, $asset, $contentHash, $message, $actorLabel);

            return ['error' => $message, 'tactical_status' => 'blocked'];
        }

        if ($this->cooldownActive($tool, $asset, $ticket, self::COOLDOWNS[$tool] ?? 0)) {
            $this->auditAttempt($tool, 'blocked', $clientId, $ticket, $asset, $contentHash, "{$tool} cooldown active; no {$tool} was sent.", $actorLabel);

            return ['error' => "{$tool} cooldown active for this target; no {$tool} was sent."];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function dispatchAndAudit(string $tool, TacticalAction $action, array $params, int $clientId, ?Ticket $ticket, Asset $asset, string $contentHash, string $reason, string $actorLabel, ?MatchingSendLock $matchingSend): array
    {
        $token = $this->confirmTokenFor($action, $asset, $params, null);
        $result = $this->bus->dispatch($action, $asset, null, $params, $token, $actorLabel, $ticket?->id, $matchingSend);
        $status = $result->isOk() ? 'executed' : $result->status;
        try {
            $this->auditAttempt($tool, $status, $clientId, $ticket, $asset, $contentHash, $this->directSummary($tool, $asset, $reason, $result), $actorLabel);
        } catch (\Throwable $e) {
            // The 24-hour check of this tool has no row to read, so the lock is not given back
            // unless the bus refused the call before a send.
            if (! in_array($result->status, ['denied', 'rejected', 'blocked'], true)) {
                $matchingSend?->keepUntilItEnds();
            }

            throw $e;
        }

        if (! $result->isOk()) {
            return [
                'error' => $result->message ?? "Tactical action failed ({$result->status}).",
                'tactical_status' => $result->status,
                // #8354: the text of an answer that did not show whether the script ran.
                ...($result->isOutcomeUnknown() && $result->stdout !== null ? ['stdout' => $result->stdout] : []),
            ];
        }

        return [
            'success' => true,
            'tactical_status' => $result->status,
            'stdout' => $result->stdout,
            'stderr' => $result->stderr,
            'retcode' => $result->retcode,
            'message' => $result->stdout ?: 'Tactical action executed.',
        ];
    }

    /**
     * The immediate lane (ruled design point 3): a token that already holds
     * `<tool>:immediate` and passed `execute_at` gets its proposal admitted straight into
     * scheduled_authorizations with no cockpit approval.
     *
     * The branch is HERE, after staging, and not in the controller: staging is what builds
     * the content hash, encrypted payload, provenance and sealed confirmation inputs that
     * admission and both evidence providers read, and it is what enforces the duplicate,
     * cooldown and pending-proposal rails. Admitting from the controller would mean a
     * second construction of the same authorization payload, free to drift from the
     * cockpit lane's. Every refusal stageAction() already returns — an unsupported tool,
     * a missing ticket, a conflicting pending proposal — is returned unchanged, so this
     * lane can only ever act on a proposal the ordinary path would have accepted.
     *
     * @param  array<string, mixed>  $staged
     * @return array<string, mixed>
     */
    private function admitDirectlyIfRequested(array $staged, ?int $scheduledTokenId, ?ExecuteAt $executeAt): array
    {
        if ($executeAt === null || ! $executeAt->direct || $scheduledTokenId === null
            || ! ($staged['success'] ?? false) || isset($staged['error'])) {
            return $staged;
        }

        // An idempotent stage result names a run this call did NOT create: either a Done run
        // for identical content, or a proposal still live in the cockpit that may have been
        // staged natively by a technician or by another token. Admitting it would put this
        // token's authority on someone else's row, and a refused admission would WITHDRAW
        // their live decision. Refuse by name and touch nothing — UNLESS the run is this
        // token's OWN live proposal for this same instant, which is what a retry looks like
        // after the first call died between stageAction()'s commit and admission. Refusing
        // that one forever strands the caller's own destructive proposal AwaitingApproval in
        // the cockpit: the converted lane this class must never produce.
        if (($staged['idempotent'] ?? false) && ! $this->ownsLiveDirectProposal($staged['run_id'] ?? null, $scheduledTokenId, $executeAt)) {
            return ['error' => 'execute_at_conflicts_with_existing_run'];
        }

        return app(\App\Services\Technician\Scheduled\ScheduledDirectAdmission::class)
            ->admit($staged, $scheduledTokenId, $executeAt);
    }

    /**
     * Whether the run an idempotent stage result names is THIS caller's own live direct-lane
     * proposal for THIS instant — the provenance the direct admission would itself demand.
     * A Done run, a technician's proposal, another token's proposal AND the caller's own
     * cockpit-lane proposal (staged=true, which an `:immediate` grant also permits) all
     * fail it and are refused by name, untouched; only the caller's own DIRECT-lane orphan,
     * marked as such in its provenance at staging time, is allowed through to be finished.
     */
    private function ownsLiveDirectProposal(mixed $runId, int $scheduledTokenId, ExecuteAt $executeAt): bool
    {
        $run = is_int($runId) ? TechnicianRun::find($runId) : null;
        if ($run === null || $run->state !== TechnicianRunState::AwaitingApproval) {
            return false;
        }
        $provenance = is_array($run->proposed_meta) ? ($run->proposed_meta['scheduled_provenance'] ?? null) : null;

        return is_array($provenance) && ($provenance['kind'] ?? null) === 'mcp'
            && ($provenance['token_id'] ?? null) === $scheduledTokenId
            && ($provenance['execute_at_direct'] ?? null) === true
            && ($provenance['execute_at'] ?? null) === $executeAt->utc;
    }

    /** @return array<string, mixed> */
    private function stageAction(string $tool, array $arguments, int $clientId, string $actorLabel, ?int $scheduledTokenId = null, ?ExecuteAt $executeAt = null, ?string $tokenLabel = null): array
    {
        if ($executeAt !== null && ($scheduledTokenId === null || ! ExecuteAt::supportsStaged($tool))) {
            return ['error' => $scheduledTokenId === null ? 'execute_at_requires_mcp_token_lineage' : ExecuteAt::refusalFor($tool)];
        }
        $context = $this->context($tool, $arguments, $clientId, $actorLabel, requireTicket: true);
        if (isset($context['error'])) {
            return ['error' => $context['error']];
        }

        /** @var Asset $asset */
        $asset = $context['asset'];
        /** @var Ticket $ticket */
        $ticket = $context['ticket'];
        $reason = $context['reason'];
        $directTool = self::STAGED_TO_DIRECT[$tool];

        [$action, $params, $paramError, $display] = $this->stagePayload($tool, $directTool, $arguments, $asset);
        $contentHash = $this->contentHash($tool, $clientId, $asset->id, $ticket->id, $params ?: $arguments);

        if ($paramError !== null) {
            $this->auditAttempt($tool, 'rejected', $clientId, $ticket, $asset, $contentHash, $paramError, $actorLabel);

            return ['error' => $paramError];
        }

        // The audit log is IMMUTABLE and stays authoritative ONLY for "was this exact
        // content already executed" — an 'executed' row can never go stale the way an
        // 'awaiting_approval' row can (bd psa-k4s0 Root B).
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

        // #3971: an approved identical proposal whose send ended outcome_unknown
        // may have run; staging it again would invite a second run.
        if ($unknownAt = $this->outcomeUnknownRecently($tool, $clientId, $contentHash)) {
            $message = 'An identical approved action was sent within the last '.self::DIRECT_DEDUP_HOURS.' hours and its outcome is unknown; it may have run. No new proposal was staged: identical proposals are refused for '.self::DIRECT_DEDUP_HOURS.' hours after an unknown outcome. Check the device to find out whether it ran.'.$this->scriptHoldEnd($directTool, $unknownAt);
            $this->auditAttempt($tool, 'blocked', $clientId, $ticket, $asset, $contentHash, $message, $actorLabel);

            return ['error' => $message, 'tactical_status' => 'blocked'];
        }

        // "Still awaiting approval" is decided by the LIVE runs table ONLY, never the
        // audit log — a stale 'awaiting_approval' audit row survives supersede/deny by
        // design and can never be used to infer that a run is still live (bd psa-k4s0
        // Root B). Checked before the cooldown so a legitimate identical re-send is
        // reported idempotent rather than refused as a cooldown hit.
        $liveAwaitingRun = $this->liveAwaitingRun($ticket->id, $tool, $contentHash);
        if ($liveAwaitingRun !== null) {
            // A pending proposal is idempotent only for the SAME instant: a second call
            // naming a different execute_at (or none) must not be reported as staged.
            if (($liveAwaitingRun->proposed_meta['scheduled_provenance']['execute_at'] ?? null) !== $executeAt?->utc) {
                return ['error' => 'execute_at_conflicts_with_pending_proposal'];
            }

            return [
                'success' => true,
                'idempotent' => true,
                'ticket_id' => $ticket->id,
                'ticket_display_id' => $ticket->display_id,
                'run_id' => $liveAwaitingRun->id,
                'message' => 'Already staged; awaiting approval.',
            ];
        }

        if ($this->proposalCooldownActive($tool, $ticket, self::COOLDOWNS[$tool] ?? 0)) {
            $this->auditAttempt($tool, 'blocked', $clientId, $ticket, $asset, $contentHash, "{$tool} cooldown active; staged proposal refused.", $actorLabel);

            return ['error' => "{$tool} cooldown active for this target; no proposal was staged."];
        }

        $meta = [
            ...DraftedByToken::meta($actorLabel, $tokenLabel),
            'reasons' => [$reason],
            'direct_tool' => $directTool,
            'asset_id' => $asset->id,
            'asset_hostname' => $this->targetHostname($asset),
            'redacted_params' => $this->redactor->redactParams($params),
            'encrypted_payload' => Crypt::encryptString(json_encode([
                'direct_tool' => $directTool,
                'asset_id' => $asset->id,
                'ticket_id' => $ticket->id,
                'client_id' => $clientId,
                'params' => $params,
            ], JSON_THROW_ON_ERROR)),
        ];
        if ($scheduledTokenId !== null && \App\Services\Technician\Scheduled\ActionRegistry::directTool($tool) !== null) {
            $meta['scheduled_provenance'] = ['version' => 1, 'kind' => 'mcp', 'token_id' => $scheduledTokenId];
            if ($executeAt !== null) {
                // The instant rides in the provenance the cockpit already reads; Approve
                // derives the admission window from it (ruled design point 2).
                $meta['scheduled_provenance']['execute_at'] = $executeAt->utc;
                $meta['scheduled_provenance']['execute_at_offset'] = $executeAt->offset;
                // The LANE is recorded, not just the instant. An `:immediate` grant also
                // permits an explicit staged=true, and THAT proposal is a cockpit card a
                // human must approve; with no marker its provenance is identical to a
                // direct-lane orphan's, so a later staged=false call for the same instant
                // would admit the card under the token's own authority with approver_user_id
                // NULL — resolving a human-approval decision the caller had asked for. Only
                // the direct lane is marked; the cockpit lane's provenance is unchanged.
                if ($executeAt->direct) {
                    $meta['scheduled_provenance']['execute_at_direct'] = true;
                }
                // The AI's confirmation inputs are the sealed human_inputs at approval.
                $meta['scheduled_human_inputs'] = $this->scheduledHumanInputs($directTool, $arguments);
            }
            // Immediate staging historically normalizes bool-like values/service aliases.
            // Do not silently carry that coercion into a future authorization.
            if (\App\Services\Technician\Scheduled\TacticalPlan::supports($tool)) {
                try {
                    $raw = $this->rawParamsForTool($directTool, $arguments);
                    if (array_intersect(['custom_shell', 'env_vars', 'run_as_user'], array_keys($arguments))
                        || (isset($arguments['mode']) && $arguments['mode'] !== 'mesh')
                        || \App\Services\Technician\Scheduled\ApprovalEnvelope::canonical(\App\Services\Technician\Scheduled\TacticalPlan::params($tool, $raw)) !== \App\Services\Technician\Scheduled\ApprovalEnvelope::canonical($params)) {
                        $meta['scheduled_argument_refusal'] = true;
                    }
                } catch (\Throwable) {
                    $meta['scheduled_argument_refusal'] = true;
                }
            }
        }
        // On the card of a held command only the lines of the command carry the mark.
        $proposedContent = $display."\nReason: ".($directTool === 'tactical_run_command' ? RunCommandAction::withoutLineMark($reason) : $reason);

        // Keyed on the DB's own idempotency invariant (technician_runs_idempotency:
        // ticket_id + action_type + content_hash is UNIQUE) — a run with this EXACT
        // content either doesn't exist yet (create it) or exists but is no longer live
        // (superseded/denied, per the liveAwaitingRun() check above finding nothing), in
        // which case we revive THAT SAME row rather than attempt a second row with the
        // same key, which the DB would reject outright. firstOrCreate (rather than a bare
        // create()) also closes the TOCTOU gap against the liveAwaitingRun() check above.
        // Distinct content (e.g. a different asset or different script/command) always
        // gets its own content_hash and therefore its own row — never colliding with, and
        // never superseding, an unrelated sibling (bd psa-k4s0 Root A).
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

        // Scheduled is a permanent tombstone even after settlement: never revive/replay it.
        if (! $run->wasRecentlyCreated && $run->state === TechnicianRunState::Scheduled) {
            return ['error' => 'This proposal already has a scheduled authorization; inspect its result.'];
        }
        if (! $run->wasRecentlyCreated && $run->state !== TechnicianRunState::AwaitingApproval) {
            // Race winner: another request staged this exact content between the
            // liveAwaitingRun() check and this firstOrCreate() call. Never a false
            // idempotent dead end (bd psa-k4s0 Root B) — revive it as a fresh proposal.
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

        $this->auditAttempt($tool, 'awaiting_approval', $clientId, $ticket, $asset, $contentHash, "MCP staged {$tool} for {$this->targetHostname($asset)}: {$reason}", $actorLabel, $run->id);

        return [
            'success' => true,
            'ticket_id' => $ticket->id,
            'ticket_display_id' => $ticket->display_id,
            'run_id' => $run->id,
            'message' => $executeAt !== null
                ? 'Staged for cockpit approval. Runs at '.$executeAt->display().' once approved; nothing executes before then.'
                : 'Staged for cockpit approval.',
        ];
    }

    /**
     * The confirmation fields the scheduled path seals as human_inputs, exactly the keys
     * assertScheduledTacticalConfirmation() demands for this tool — no more, no less.
     *
     * @return array<string, string>
     */
    private function scheduledHumanInputs(string $directTool, array $arguments): array
    {
        $keys = [];
        if (in_array($directTool, ['tactical_run_command', 'tactical_reboot_device', 'tactical_shutdown_device', 'tactical_stop_service', 'tactical_restart_service'], true)) {
            $keys[] = 'confirm_hostname';
        }
        if (in_array($directTool, ['tactical_stop_service', 'tactical_restart_service'], true)) {
            $keys[] = 'confirm_service_name';
        }
        $human = [];
        foreach ($keys as $key) {
            $human[$key] = is_scalar($arguments[$key] ?? null) ? (string) $arguments[$key] : '';
        }

        return $human;
    }

    /** @return array<string, mixed> */
    private function openRemoteControl(array $arguments, int $clientId, string $actorLabel): array
    {
        $context = $this->context('tactical_open_remote_control', $arguments, $clientId, $actorLabel, requireTicket: false);
        if (isset($context['error'])) {
            return ['error' => $context['error']];
        }

        /** @var Asset $asset */
        $asset = $context['asset'];
        /** @var Ticket|null $ticket */
        $ticket = $context['ticket'];
        $type = $this->linkType($arguments['type'] ?? null);
        $contentHash = $this->contentHash('tactical_open_remote_control', $clientId, $asset->id, $ticket?->id, ['type' => $type]);

        if ($type === null) {
            $this->auditAttempt('tactical_open_remote_control', 'rejected', $clientId, $ticket, $asset, $contentHash, 'type must be one of: control, terminal, file.', $actorLabel);

            return ['error' => 'type must be one of: control, terminal, file'];
        }

        if ($this->alreadyExecuted('tactical_open_remote_control', $clientId, $contentHash)) {
            $this->auditAttempt('tactical_open_remote_control', 'blocked', $clientId, $ticket, $asset, $contentHash, 'Duplicate remote-control request suppressed before upstream call.', $actorLabel);

            return ['error' => 'Duplicate remote-control request suppressed; open a fresh session after the cooldown.'];
        }

        if ($this->cooldownActive('tactical_open_remote_control', $asset, $ticket, self::COOLDOWNS['tactical_open_remote_control'])) {
            $this->auditAttempt('tactical_open_remote_control', 'blocked', $clientId, $ticket, $asset, $contentHash, 'Remote-control cooldown active; upstream call refused.', $actorLabel);

            return ['error' => 'tactical_open_remote_control cooldown active for this target; no upstream call was made.'];
        }

        $agentId = (string) $asset->tacticalAsset->agent_id;

        try {
            $links = $this->client->getMeshCentralLinks($agentId);
        } catch (TacticalClientException) {
            $this->auditRemoteControl($asset, $ticket, $actorLabel, $type, 'error');
            $this->auditAttempt('tactical_open_remote_control', 'error', $clientId, $ticket, $asset, $contentHash, 'Could not reach Tactical to open a remote session.', $actorLabel);

            return ['error' => 'Could not reach Tactical to open a remote session.'];
        }

        $url = $links[$type] ?? null;
        $valid = $url !== null && Validator::make(['u' => $url], ['u' => [new SafeTacticalWebUrl]])->passes();
        if (! $valid) {
            $this->auditRemoteControl($asset, $ticket, $actorLabel, $type, 'error');
            $this->auditAttempt('tactical_open_remote_control', 'error', $clientId, $ticket, $asset, $contentHash, "MeshCentral {$type} link is not available for this device.", $actorLabel);

            return ['error' => "MeshCentral {$type} link is not available for this device."];
        }

        $this->auditRemoteControl($asset, $ticket, $actorLabel, $type, 'ok');
        $this->auditAttempt('tactical_open_remote_control', 'executed', $clientId, $ticket, $asset, $contentHash, "Remote-control {$type} session opened for {$this->targetHostname($asset)}.", $actorLabel);

        return [
            'success' => true,
            'url' => $url,
            'message' => 'Remote-control session opened.',
        ];
    }

    /** @return array<string, mixed> */
    private function refreshSnapshot(array $arguments, int $clientId, string $actorLabel): array
    {
        $context = $this->context('tactical_refresh_device_snapshot', $arguments, $clientId, $actorLabel, requireTicket: false);
        if (isset($context['error'])) {
            return ['error' => $context['error']];
        }

        /** @var Asset $asset */
        $asset = $context['asset'];
        /** @var Ticket|null $ticket */
        $ticket = $context['ticket'];
        $contentHash = $this->contentHash('tactical_refresh_device_snapshot', $clientId, $asset->id, $ticket?->id, ['refresh' => true]);

        if ($this->cooldownActive('tactical_refresh_device_snapshot', $asset, $ticket, self::COOLDOWNS['tactical_refresh_device_snapshot'])) {
            $this->auditAttempt('tactical_refresh_device_snapshot', 'blocked', $clientId, $ticket, $asset, $contentHash, 'Snapshot refresh cooldown active; upstream read refused.', $actorLabel);

            return ['error' => 'tactical_refresh_device_snapshot cooldown active for this target; no upstream call was made.'];
        }

        $result = $this->sync->syncDeviceDetail($asset);
        $status = $result->ok ? 'executed' : 'error';
        $this->auditAttempt('tactical_refresh_device_snapshot', $status, $clientId, $ticket, $asset, $contentHash, $this->refreshSummary($asset, $result), $actorLabel);

        if (! $result->ok) {
            return [
                'error' => $result->message ?? 'Could not refresh Tactical snapshot.',
                'degraded' => true,
            ];
        }

        return [
            'success' => true,
            'status' => $result->status,
            'fresh_as_of' => $result->freshAsOf?->toISOString(),
            'message' => 'Tactical snapshot refreshed.',
        ];
    }

    /**
     * @return array{asset?: Asset, ticket?: Ticket|null, reason?: string, error?: string}
     */
    private function context(string $tool, array $arguments, int $clientId, string $actorLabel, bool $requireTicket): array
    {
        if ($keys = $this->upstreamIdentifierKeys($arguments)) {
            $this->auditAttempt($tool, 'rejected', $clientId, null, null, $this->contentHash($tool, $clientId, null, null, $arguments), 'Caller-supplied upstream Tactical identifiers are not accepted: '.implode(', ', $keys).'.', $actorLabel);

            return ['error' => 'Caller-supplied upstream Tactical identifiers are not accepted; provide PSA asset_id or hostname instead.'];
        }

        $reason = $this->requiredString($arguments, 'reason');
        if ($reason === null) {
            $this->auditAttempt($tool, 'rejected', $clientId, null, null, $this->contentHash($tool, $clientId, null, null, $arguments), 'reason is required.', $actorLabel);

            return ['error' => 'reason is required'];
        }

        if (TechnicianConfig::killSwitchEngaged()) {
            $this->auditAttempt($tool, 'blocked', $clientId, null, null, $this->contentHash($tool, $clientId, null, null, $arguments), 'Technician kill-switch engaged; Tactical MCP action refused.', $actorLabel);

            return ['error' => 'Technician kill-switch engaged; Tactical MCP action refused'];
        }

        $asset = $this->resolveAsset($arguments, $clientId);
        if (is_array($asset)) {
            $this->auditAttempt($tool, 'rejected', $clientId, null, null, $this->contentHash($tool, $clientId, null, null, $arguments), $asset['error'], $actorLabel);

            return $asset;
        }

        if ($error = $this->linkedAgentError($asset)) {
            $this->auditAttempt($tool, 'rejected', $clientId, null, $asset, $this->contentHash($tool, $clientId, $asset->id, null, $arguments), $error, $actorLabel);

            return ['error' => $error];
        }

        $ticket = $this->ticketForContext($arguments['ticket_id'] ?? null, $clientId, $asset, $requireTicket);
        if (is_array($ticket)) {
            $this->auditAttempt($tool, 'rejected', $clientId, null, $asset, $this->contentHash($tool, $clientId, $asset->id, null, $arguments), $ticket['error'], $actorLabel);

            return $ticket;
        }

        return [
            'asset' => $asset,
            'ticket' => $ticket,
            'reason' => $reason,
        ];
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

    /** @return Ticket|null|array{error: string} */
    private function ticketForContext(mixed $ticketIdValue, int $clientId, Asset $asset, bool $required): Ticket|array|null
    {
        $ticketId = $this->positiveInteger($ticketIdValue);
        if ($ticketId === null) {
            return $required ? ['error' => 'ticket_id is required for staged Tactical actions'] : null;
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

        if (! $ticket->assets()->where('assets.id', $asset->id)->exists()) {
            return ['error' => 'Asset is not linked to this ticket'];
        }

        return $ticket;
    }

    /**
     * @return array{0: TacticalAction, 1: array<string, mixed>, 2: string|null}
     */
    private function actionAndParamsFromArguments(string $tool, array $arguments): array
    {
        try {
            return match ($tool) {
                'tactical_run_script' => $this->scriptAction($arguments),
                'tactical_run_command' => $this->commandAction($arguments),
                'tactical_reboot_device' => [new RebootAction, [], null],
                'tactical_shutdown_device' => [new ShutdownAction, [], null],
                'tactical_recover_mesh' => [new RecoverAction, ['mode' => 'mesh'], null],
                'tactical_set_maintenance' => [new SetMaintenanceAction, ['enabled' => $arguments['enabled'] ?? null], null],
                'tactical_start_service' => [new ServiceControlAction('start'), ['service_name' => $arguments['service_name'] ?? null], null],
                'tactical_open_remote_control' => [new RemoteControlAction, ['type' => $arguments['type'] ?? null], null],
                'tactical_stop_service' => [new ServiceControlAction('stop'), ['service_name' => $arguments['service_name'] ?? null], null],
                'tactical_restart_service' => [new ServiceControlAction('restart'), ['service_name' => $arguments['service_name'] ?? null], null],
                'tactical_set_service_start_type' => [new ServiceStartTypeAction, ['service_name' => $arguments['service_name'] ?? null, 'start_type' => $arguments['start_type'] ?? null], null],
                'tactical_scan_patches' => [new PatchScanAction, [], null],
                'tactical_set_patch_action' => [new PatchAction, ['patch_id' => $arguments['patch_id'] ?? null, 'action' => $arguments['action'] ?? null], null],
                'tactical_install_approved_patches' => [new PatchInstallAction, [], null],
                default => throw new \InvalidArgumentException("Unsupported Tactical action tool {$tool}"),
            };
        } catch (\InvalidArgumentException|InvalidActionParams $e) {
            return [$this->fallbackAction($tool), $this->rawParamsForTool($tool, $arguments), $e->getMessage()];
        }
    }

    /**
     * @return array{0: TacticalAction, 1: array<string, mixed>, 2: string|null, 3: string}
     */
    private function stagePayload(string $stageTool, string $directTool, array $arguments, Asset $asset): array
    {
        $prepared = $this->prepareArgumentsForTool($directTool, $arguments, $asset);
        if (isset($prepared['error'])) {
            return [$this->fallbackAction($directTool), $this->rawParamsForTool($directTool, $arguments), (string) $prepared['error'], ''];
        }
        $arguments = $prepared['arguments'] ?? $arguments;

        [$action, $params, $error] = $this->actionAndParamsFromArguments($directTool, $arguments);
        if ($error !== null) {
            return [$action, $params, $error, ''];
        }

        $display = $this->stagedDisplay($stageTool, $directTool, $asset, $action, $params);

        return [$action, $params, null, $display];
    }

    /**
     * @return array{0: TacticalAction, 1: array<string, mixed>}
     */
    private function actionAndParamsFromPayload(string $directTool, array $payload): array
    {
        $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];

        return match ($directTool) {
            'tactical_run_script' => [new RunScriptAction($this->redactor), $params],
            'tactical_run_command' => [new RunCommandAction($this->redactor), $params],
            'tactical_reboot_device' => [new RebootAction, $params],
            'tactical_shutdown_device' => [new ShutdownAction, $params],
            'tactical_recover_mesh' => [new RecoverAction, $params],
            'tactical_set_maintenance' => [new SetMaintenanceAction, $params],
            'tactical_start_service' => [new ServiceControlAction('start'), $params],
            'tactical_open_remote_control' => [new RemoteControlAction, $params],
            'tactical_stop_service' => [new ServiceControlAction('stop'), $params],
            'tactical_restart_service' => [new ServiceControlAction('restart'), $params],
            'tactical_set_service_start_type' => [new ServiceStartTypeAction, $params],
            'tactical_scan_patches' => [new PatchScanAction, $params],
            'tactical_set_patch_action' => [new PatchAction, $params],
            'tactical_install_approved_patches' => [new PatchInstallAction, $params],
            default => throw new \InvalidArgumentException("Unsupported staged Tactical direct tool {$directTool}"),
        };
    }

    /**
     * @return array{0: RunCommandAction, 1: array{cmd: string, shell: string, timeout: int}, 2: null}
     */
    private function commandAction(array $arguments): array
    {
        $action = new RunCommandAction($this->redactor);
        $params = $action->validateParams([
            'shell' => $arguments['shell'] ?? null,
            'cmd' => $arguments['cmd'] ?? null,
            'timeout' => $arguments['timeout'] ?? null,
        ]);

        return [$action, $params, null];
    }

    /**
     * The script's name goes to the action for its summary only. It is not in the params, which are hashed, stored and run.
     *
     * @return array{0: RunScriptAction, 1: array{tactical_script_id: int, args: string, timeout: int}, 2: null}
     */
    private function scriptAction(array $arguments): array
    {
        $script = $this->scriptFromArguments($arguments);
        $timeout = $this->positiveInteger($arguments['timeout'] ?? null)
            ?? (int) ($script->default_timeout ?? 120);

        return [new RunScriptAction($this->redactor, $script->name), [
            'tactical_script_id' => (int) $script->tactical_script_id,
            'args' => (string) ($arguments['args'] ?? ''),
            'timeout' => $timeout,
        ], null];
    }

    private function scriptFromArguments(array $arguments): TacticalScript
    {
        $scriptId = $this->positiveInteger($arguments['script_id'] ?? null);
        $scriptName = trim((string) ($arguments['script_name'] ?? ''));

        $query = TacticalScript::query()->where('hidden', false);
        if ($scriptId !== null) {
            $script = (clone $query)->whereKey($scriptId)->first();
        } elseif ($scriptName !== '') {
            $script = (clone $query)->whereRaw('LOWER(name) = ?', [mb_strtolower($scriptName)])->first();
        } else {
            throw new \InvalidArgumentException('script_id or script_name is required');
        }

        if (! $script || (int) $script->tactical_script_id <= 0) {
            throw new \InvalidArgumentException('Tactical script not found in the local visible catalog');
        }

        return $script;
    }

    private function fallbackAction(string $tool): TacticalAction
    {
        return match ($tool) {
            'tactical_run_script' => new RunScriptAction($this->redactor),
            'tactical_run_command' => new RunCommandAction($this->redactor),
            'tactical_reboot_device' => new RebootAction,
            'tactical_shutdown_device' => new ShutdownAction,
            'tactical_recover_mesh' => new RecoverAction,
            'tactical_set_maintenance' => new SetMaintenanceAction,
            'tactical_start_service' => new ServiceControlAction('start'),
            'tactical_stop_service' => new ServiceControlAction('stop'),
            'tactical_restart_service' => new ServiceControlAction('restart'),
            'tactical_set_service_start_type' => new ServiceStartTypeAction,
            'tactical_scan_patches' => new PatchScanAction,
            'tactical_set_patch_action' => new PatchAction,
            'tactical_install_approved_patches' => new PatchInstallAction,
            default => new RecoverAction,
        };
    }

    /** @return array<string, mixed> */
    private function rawParamsForTool(string $tool, array $arguments): array
    {
        return match ($tool) {
            'tactical_run_script' => [
                'tactical_script_id' => $arguments['script_id'] ?? null,
                'args' => $arguments['args'] ?? '',
                'timeout' => $arguments['timeout'] ?? null,
            ],
            'tactical_run_command' => [
                'shell' => $arguments['shell'] ?? null,
                'cmd' => $arguments['cmd'] ?? null,
                'timeout' => $arguments['timeout'] ?? null,
            ],
            'tactical_set_maintenance' => ['enabled' => $arguments['enabled'] ?? null],
            'tactical_recover_mesh' => ['mode' => 'mesh'],
            'tactical_start_service', 'tactical_stop_service', 'tactical_restart_service' => [
                'service_name' => $arguments['service_name'] ?? null,
            ],
            'tactical_set_service_start_type' => [
                'service_name' => $arguments['service_name'] ?? null,
                'start_type' => $arguments['start_type'] ?? null,
            ],
            'tactical_set_patch_action' => [
                'patch_id' => $arguments['patch_id'] ?? null,
                'action' => $arguments['action'] ?? null,
            ],
            default => [],
        };
    }

    private function confirmTokenFor(TacticalAction $action, Asset $asset, array $params, ?int $actorId): ?string
    {
        if (! $action->isDestructive()) {
            return null;
        }

        $payloadHash = null;
        if (method_exists($action, 'payloadHash')) {
            $payloadHash = $action->payloadHash($params);
        }

        return TacticalActionConfirmToken::issue(
            $action->key(),
            (string) $asset->tacticalAsset->agent_id,
            $actorId,
            $payloadHash,
        );
    }

    /** Scheduled admission/fire-time reuse existing confirmations and cooldown, no mutation. */
    public function assertScheduledTacticalConfirmation(TechnicianRun $run, Asset $asset, array $params, array $human): void
    {
        $tool = \App\Services\Technician\Scheduled\ActionRegistry::directTool($run->action_type);
        $keys = [];
        if (in_array($tool, ['tactical_run_command', 'tactical_reboot_device', 'tactical_shutdown_device', 'tactical_stop_service', 'tactical_restart_service'], true)) {
            $keys[] = 'confirm_hostname';
        }
        if (in_array($tool, ['tactical_stop_service', 'tactical_restart_service'], true)) {
            $keys[] = 'confirm_service_name';
        }
        if (array_diff(array_keys($human), $keys) || array_diff($keys, array_keys($human))) {
            throw new \InvalidArgumentException('confirmation_fields_invalid');
        }
        foreach ($human as $value) {
            if (! is_string($value)) {
                throw new \InvalidArgumentException('confirmation_fields_invalid');
            }
        }
        if ($this->confirmHostnameError($tool, $human, $asset) || $this->confirmServiceNameError($tool, $human, $params)) {
            throw new \InvalidArgumentException('confirmation_mismatch');
        }
        if ($this->cooldownActive($tool, $asset, Ticket::find($run->ticket_id), self::COOLDOWNS[$tool] ?? 0)) {
            throw new \App\Services\Technician\Scheduled\ScheduledUnavailable('cooldown');
        }
    }

    private function confirmHostnameError(string $tool, array $arguments, Asset $asset): ?string
    {
        if (! in_array($tool, ['tactical_run_command', 'tactical_reboot_device', 'tactical_shutdown_device', 'tactical_stop_service', 'tactical_restart_service', 'tactical_install_approved_patches'], true)) {
            return null;
        }

        $typed = trim((string) ($arguments['confirm_hostname'] ?? ''));
        $expected = $this->targetHostname($asset);
        if ($expected === '' || strcasecmp($expected, $typed) !== 0) {
            return 'The typed hostname does not match this device. Tactical action cancelled.';
        }

        return null;
    }

    private function confirmPatchInstallError(string $tool, array $arguments): ?string
    {
        if ($tool !== 'tactical_install_approved_patches') {
            return null;
        }

        $typed = mb_strtolower(trim((string) ($arguments['confirm_install'] ?? '')));
        if ($typed !== 'install approved patches') {
            return 'Type "install approved patches" to confirm this Windows patch install. Tactical patch install cancelled.';
        }

        return null;
    }

    private function confirmServiceNameError(string $tool, array $arguments, array $params): ?string
    {
        if (! in_array($tool, ['tactical_stop_service', 'tactical_restart_service'], true)) {
            return null;
        }

        $typed = trim((string) ($arguments['confirm_service_name'] ?? ''));
        $expected = trim((string) ($params['service_name'] ?? ''));
        if ($expected === '' || strcasecmp($expected, $typed) !== 0) {
            return 'The typed service name does not match this service. Tactical service action cancelled.';
        }

        return null;
    }

    private function linkedAgentError(Asset $asset): ?string
    {
        $asset->loadMissing('tacticalAsset');

        return empty($asset->tacticalAsset?->agent_id)
            ? 'Device has no Tactical agent'
            : null;
    }

    /**
     * @return array{arguments?: array<string, mixed>, error?: string}
     */
    private function prepareArgumentsForTool(string $tool, array $arguments, Asset $asset): array
    {
        if ($tool === 'tactical_open_remote_control' && $this->linkType($arguments['type'] ?? null) === null) {
            return ['error' => 'type must be one of: control, terminal, file.'];
        }

        if ($tool === 'tactical_set_service_start_type' && ServiceStartTypeAction::normalizeStartType($arguments['start_type'] ?? null) === null) {
            return ['error' => 'start_type must be one of: '.implode(', ', ServiceStartTypeAction::ALLOWED_START_TYPES).'.'];
        }

        if ($tool === 'tactical_set_patch_action') {
            if (PatchAction::normalizeAction($arguments['action'] ?? null) === null) {
                return ['error' => 'action must be one of: '.implode(', ', PatchAction::ALLOWED_ACTIONS).'.'];
            }

            $resolved = $this->resolvePatchId($asset, $arguments);
            if (isset($resolved['error'])) {
                return ['error' => $resolved['error']];
            }

            $arguments['patch_id'] = $resolved['patch_id'];
        }

        if (! $this->isServiceTool($tool)) {
            return ['arguments' => $arguments];
        }

        $resolved = $this->resolveServiceName($asset, $arguments);
        if (isset($resolved['error'])) {
            return ['error' => $resolved['error']];
        }

        $arguments['service_name'] = $resolved['service_name'];

        return ['arguments' => $arguments];
    }

    /**
     * @return array{patch_id?: int, error?: string}
     */
    private function resolvePatchId(Asset $asset, array $arguments): array
    {
        $patchId = $this->positiveInteger($arguments['patch_id'] ?? null);
        $guid = isset($arguments['guid']) && is_scalar($arguments['guid']) ? trim((string) $arguments['guid']) : '';
        $kb = isset($arguments['kb']) && is_scalar($arguments['kb']) ? trim((string) $arguments['kb']) : '';
        $title = isset($arguments['title']) && is_scalar($arguments['title']) ? trim((string) $arguments['title']) : '';

        if ($patchId === null && $guid === '' && $kb === '' && $title === '') {
            return ['error' => 'patch_id, guid, kb, or title is required'];
        }

        try {
            $patches = $this->client->getPatches((string) $asset->tacticalAsset->agent_id);
        } catch (TacticalClientException) {
            return ['error' => 'Could not read Tactical Windows updates to resolve patch scope; no patch action was sent.'];
        }

        foreach ($patches as $patch) {
            if (! is_array($patch)) {
                continue;
            }

            $rowId = $this->positiveInteger($patch['id'] ?? null);
            if ($rowId === null) {
                continue;
            }

            $rowGuid = isset($patch['guid']) && is_scalar($patch['guid']) ? trim((string) $patch['guid']) : '';
            $rowKb = isset($patch['kb']) && is_scalar($patch['kb']) ? trim((string) $patch['kb']) : '';
            $rowTitle = isset($patch['title']) && is_scalar($patch['title']) ? trim((string) $patch['title']) : '';

            if (
                ($patchId !== null && $rowId === $patchId)
                || ($guid !== '' && strcasecmp($rowGuid, $guid) === 0)
                || ($kb !== '' && strcasecmp($rowKb, $kb) === 0)
                || ($title !== '' && strcasecmp($rowTitle, $title) === 0)
            ) {
                return ['patch_id' => $rowId];
            }
        }

        return ['error' => 'Windows update was not found on the server-derived Tactical agent; no patch action was sent.'];
    }

    /**
     * @return array{service_name?: string, error?: string}
     */
    private function resolveServiceName(Asset $asset, array $arguments): array
    {
        $selector = isset($arguments['service_name']) && is_scalar($arguments['service_name'])
            ? trim((string) $arguments['service_name'])
            : '';
        if ($selector === '') {
            return ['error' => 'service_name is required'];
        }

        try {
            $services = $this->client->getServices((string) $asset->tacticalAsset->agent_id);
        } catch (TacticalClientException) {
            return ['error' => 'Could not read Tactical services to resolve service scope; no service action was sent.'];
        }

        $selectorLower = mb_strtolower($selector);
        foreach ($services as $service) {
            if (! is_array($service)) {
                continue;
            }

            $name = isset($service['name']) && is_scalar($service['name']) ? trim((string) $service['name']) : '';
            $displayName = isset($service['display_name']) && is_scalar($service['display_name']) ? trim((string) $service['display_name']) : '';
            if ($name === '') {
                continue;
            }

            if (mb_strtolower($name) === $selectorLower || ($displayName !== '' && mb_strtolower($displayName) === $selectorLower)) {
                return ['service_name' => $name];
            }
        }

        return ['error' => 'Service was not found on the server-derived Tactical agent; no service action was sent.'];
    }

    /** @return array<string, mixed> */
    private function revalidateStagedPayload(array $payload, Asset $asset): array
    {
        $directTool = (string) ($payload['direct_tool'] ?? '');
        if (! $this->isServiceTool($directTool)) {
            return $payload;
        }

        $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];
        $prepared = $this->prepareArgumentsForTool($directTool, $params, $asset);
        if (isset($prepared['error'])) {
            return ['error' => $prepared['error']];
        }

        $payload['params'] = $prepared['arguments'] ?? $params;

        return $payload;
    }

    private function isServiceTool(string $tool): bool
    {
        return in_array($tool, [
            'tactical_start_service',
            'tactical_stop_service',
            'tactical_restart_service',
            'tactical_set_service_start_type',
        ], true);
    }

    /** @return array<int, string> */
    private function upstreamIdentifierKeys(array $arguments): array
    {
        $keys = [];
        foreach (self::UPSTREAM_IDENTIFIER_KEYS as $key) {
            if (array_key_exists($key, $arguments)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    private function alreadyExecuted(string $tool, int $clientId, string $contentHash): bool
    {
        return TechnicianActionLog::query()
            ->where('action_type', $tool)
            ->where('client_id', $clientId)
            ->where('content_hash', $contentHash)
            ->where('result_status', 'executed')
            ->where('created_at', '>=', now()->subHours(self::DIRECT_DEDUP_HOURS))
            ->exists();
    }

    /** #8354: for a script, the sentence that says when the refusal ends; empty for other tools. */
    private function scriptHoldEnd(string $directTool, CarbonInterface $unknownAt): string
    {
        return $directTool === 'tactical_run_script'
            ? ' This refusal ends '.TacticalActionService::holdEndText($unknownAt->copy()->addHours(self::DIRECT_DEDUP_HOURS)).'.'
            : '';
    }

    /** #3971: when a matching direct dispatch was last audited outcome_unknown inside the dedup window, else null. */
    private function outcomeUnknownRecently(string $tool, int $clientId, string $contentHash): ?CarbonInterface
    {
        return TechnicianActionLog::query()
            ->where('action_type', $tool)
            ->where('client_id', $clientId)
            ->where('content_hash', $contentHash)
            ->where('result_status', 'outcome_unknown')
            ->where('created_at', '>=', now()->subHours(self::DIRECT_DEDUP_HOURS))
            ->latest('created_at')
            ->first(['id', 'created_at'])
            ?->created_at;
    }

    /** The run_id of the most recent matching EXECUTED audit row, if any (bd psa-k4s0: never surface idempotent:true with a null run_id). */
    private function executedRunId(string $tool, int $clientId, string $contentHash): ?int
    {
        return TechnicianActionLog::query()
            ->where('action_type', $tool)
            ->where('client_id', $clientId)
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

    private function cooldownActive(string $tool, Asset $asset, ?Ticket $ticket, int $cooldownSeconds): bool
    {
        if ($cooldownSeconds <= 0) {
            return false;
        }

        $since = now()->subSeconds($cooldownSeconds);

        if ($actionKey = $this->tacticalActionKey($tool)) {
            // A merged duplicate is the same machine record, so its recent action
            // counts toward the survivor's cooldown (Asset::tacticalHistoryAssetIds, #8646).
            return TacticalActionLog::query()
                ->where('action_key', $actionKey)
                ->whereIn('asset_id', $asset->tacticalHistoryAssetIds())
                ->where('created_at', '>=', $since)
                ->exists();
        }

        $query = TechnicianActionLog::query()
            ->where('action_type', $tool)
            ->where('client_id', $asset->client_id)
            ->where('created_at', '>=', $since)
            ->whereIn('result_status', ['executed', 'awaiting_approval']);

        if ($ticket !== null) {
            $query->where('ticket_id', $ticket->id);
        }

        return $query->exists();
    }

    private function proposalCooldownActive(string $tool, Ticket $ticket, int $cooldownSeconds): bool
    {
        if ($cooldownSeconds <= 0) {
            return false;
        }

        return TechnicianActionLog::query()
            ->where('action_type', $tool)
            ->where('ticket_id', $ticket->id)
            ->where('created_at', '>=', now()->subSeconds($cooldownSeconds))
            ->whereIn('result_status', ['awaiting_approval', 'executed'])
            ->exists();
    }

    private function tacticalActionKey(string $tool): ?string
    {
        return match ($tool) {
            'tactical_run_script', 'tactical_stage_script' => 'tactical.run_script',
            'tactical_run_command', 'tactical_stage_command' => 'tactical.run_command',
            'tactical_reboot_device', 'tactical_stage_reboot' => 'tactical.reboot',
            'tactical_shutdown_device', 'tactical_stage_shutdown' => 'tactical.shutdown',
            'tactical_recover_mesh', 'tactical_stage_recover_mesh' => 'tactical.recover',
            'tactical_set_maintenance', 'tactical_stage_maintenance' => 'tactical.set_maintenance',
            'tactical_open_remote_control' => 'tactical.remote_control',
            'tactical_start_service' => 'tactical.service_start',
            'tactical_stop_service', 'tactical_stage_stop_service' => 'tactical.service_stop',
            'tactical_restart_service', 'tactical_stage_restart_service' => 'tactical.service_restart',
            'tactical_set_service_start_type' => 'tactical.service_start_type',
            'tactical_scan_patches' => 'tactical.patch_scan',
            'tactical_set_patch_action' => 'tactical.patch_action',
            'tactical_install_approved_patches', 'tactical_stage_install_approved_patches' => 'tactical.patch_install',
            default => null,
        };
    }

    private function auditAttempt(
        string $actionType,
        string $resultStatus,
        ?int $clientId,
        ?Ticket $ticket,
        ?Asset $asset,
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
            'ticket_id' => $ticket?->id,
            'client_id' => $clientId,
            'run_id' => $runId,
            'content_hash' => $contentHash,
            'summary' => mb_substr($this->redactor->redactString($this->summaryWithTarget($summary, $asset)), 0, 1000),
            'correlation_id' => (string) Str::uuid(),
        ]);
    }

    private function auditRemoteControl(Asset $asset, ?Ticket $ticket, string $actorLabel, string $type, string $status): void
    {
        TacticalActionLog::create([
            'actor_id' => null,
            'actor_label' => $actorLabel,
            'action_key' => 'tactical.remote_control',
            'agent_id' => (string) $asset->tacticalAsset->agent_id,
            'asset_id' => $asset->id,
            'ticket_id' => $ticket?->id,
            'target_label' => $this->redactor->redactString($this->targetHostname($asset)),
            'params' => ['link_type' => $type],
            'result_status' => $status,
            'message' => $status === 'ok' ? 'Remote session opened.' : 'Remote session open failed.',
            'correlation_id' => (string) Str::uuid(),
        ]);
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

    private function contentHash(string $tool, int $clientId, ?int $assetId, ?int $ticketId, array $params): string
    {
        return hash('sha256', json_encode([
            'tool' => $tool,
            'client_id' => $clientId,
            'asset_id' => $assetId,
            'ticket_id' => $ticketId,
            'params' => $this->canonical($params),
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

    private function linkType(mixed $value): ?string
    {
        return is_string($value) && in_array($value, ['control', 'terminal', 'file'], true)
            ? $value
            : null;
    }

    private function targetHostname(Asset $asset): string
    {
        return trim((string) ($asset->tacticalAsset?->hostname ?? $asset->hostname ?? $asset->name ?? ''));
    }

    private function summaryWithTarget(string $summary, ?Asset $asset): string
    {
        if ($asset === null) {
            return $summary;
        }

        return "asset #{$asset->id} ({$this->targetHostname($asset)}): ".$summary;
    }

    private function directSummary(string $tool, Asset $asset, string $reason, TacticalActionResult $result): string
    {
        return "{$tool} for {$this->targetHostname($asset)} {$result->status}: {$reason}";
    }

    private function approvalSummary(TechnicianRun $run, TacticalActionResult $result): string
    {
        return "Operator-approved {$run->action_type} {$result->status}.";
    }

    private function refreshSummary(Asset $asset, DetailSyncResult $result): string
    {
        return $result->ok
            ? 'Refreshed Tactical snapshot for '.$this->targetHostname($asset).'.'
            : 'Tactical snapshot refresh degraded for '.$this->targetHostname($asset).': '.($result->message ?? 'unknown error');
    }

    private function stagedDisplay(string $stageTool, string $directTool, Asset $asset, TacticalAction $action, array $params): string
    {
        // summary() hides secrets in the arguments itself, by redactParams(). So redactString() runs only over the part with the device name, not over what summary() returns.
        if ($directTool === 'tactical_run_script') {
            return $this->redactor->redactString('Run script on '.$this->targetHostname($asset)).': '.$action->summary($params);
        }

        // approvalText() hides secrets itself, before it adds the marks and the fixed words.
        if ($directTool === 'tactical_run_command') {
            return $action->approvalText($params, $this->targetHostname($asset));
        }

        $summary = match ($directTool) {
            'tactical_reboot_device' => 'Reboot '.$this->targetHostname($asset).'.',
            'tactical_shutdown_device' => (new ShutdownAction)->summary([]).' Target: '.$this->targetHostname($asset).'.',
            'tactical_recover_mesh' => 'Recover Mesh agent services on '.$this->targetHostname($asset).'.',
            'tactical_set_maintenance' => (new SetMaintenanceAction)->summary($params).' on '.$this->targetHostname($asset).'.',
            'tactical_open_remote_control', 'tactical_start_service', 'tactical_stop_service', 'tactical_restart_service' => $action->summary($params).' on '.$this->targetHostname($asset).'.',
            'tactical_install_approved_patches' => 'Install approved Windows patches on '.$this->targetHostname($asset).'.',
            default => "{$stageTool} for ".$this->targetHostname($asset).'.',
        };

        return $this->redactor->redactString($summary);
    }

    private function approverLabel(int $approverId): string
    {
        $user = User::find($approverId);

        return $user?->email ?? $user?->name ?? "approver:{$approverId}";
    }

    /** @return array<string, mixed> */
    private static function targetProperties(bool $ticket = false): array
    {
        $properties = [
            'asset_id' => [
                'type' => 'integer',
                'description' => 'Optional PSA asset ID. The server verifies it belongs to client_id and derives the Tactical agent.',
            ],
            'hostname' => [
                'type' => 'string',
                'description' => 'Optional device hostname. The server resolves it within client_id and derives the Tactical agent.',
            ],
            'reason' => [
                'type' => 'string',
                'description' => 'Specific operational reason for this Tactical action.',
            ],
        ];

        if ($ticket) {
            $properties['ticket_id'] = [
                'type' => 'integer',
                'description' => 'Required ticket ID for cockpit-held actions. The asset must already be linked to this ticket.',
            ];
        } else {
            $properties['ticket_id'] = [
                'type' => 'integer',
                'description' => 'Optional ticket ID for incident attribution. If supplied, the asset must already be linked to this ticket.',
            ];
        }

        return $properties;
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
    private static function runScriptTool(): array
    {
        return self::tool(
            'tactical_run_script',
            'Run a visible local-catalog Tactical script on one server-derived endpoint immediately. Requires an explicit token grant, a concrete reason, kill-switch gate, and writes both TechnicianActionLog and TacticalActionLog audit rows before returning the result.',
            array_merge(self::targetProperties(), [
                'script_id' => ['type' => 'integer', 'description' => 'Local PSA tactical_scripts.id. Upstream Tactical script IDs are rejected.'],
                'script_name' => ['type' => 'string', 'description' => 'Optional exact visible local script name when script_id is not known.'],
                'args' => ['type' => 'string', 'description' => 'Optional script arguments. Avoid inline secrets; audits are redacted.'],
                'timeout' => ['type' => 'integer', 'description' => 'Timeout seconds, 10 to 600.'],
            ]),
            ['reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function stageScriptTool(): array
    {
        return self::tool(
            'tactical_stage_script',
            'Stage a Tactical script run for cockpit approval. The MCP call makes no upstream Tactical call. Approval revalidates the ticket/asset scope and dispatches through the audited TacticalActionService bus.',
            array_merge(self::targetProperties(ticket: true), [
                'script_id' => ['type' => 'integer', 'description' => 'Local PSA tactical_scripts.id. Upstream Tactical script IDs are rejected.'],
                'script_name' => ['type' => 'string', 'description' => 'Optional exact visible local script name when script_id is not known.'],
                'args' => ['type' => 'string', 'description' => 'Optional script arguments. The held execution payload is encrypted at rest.'],
                'timeout' => ['type' => 'integer', 'description' => 'Timeout seconds, 10 to 600.'],
            ]),
            ['ticket_id', 'reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function runCommandTool(): array
    {
        return self::tool(
            'tactical_run_command',
            'Run an arbitrary command on one endpoint immediately. This is arbitrary remote code execution: it can change or destroy data, alter security posture, and disrupt service. Requires an explicit token grant, kill-switch, reason, confirm_hostname friction, identical-content dedup, and audited TacticalActionService dispatch. No dispatch cooldown: distinct commands may be sent back-to-back.',
            array_merge(self::targetProperties(), [
                'confirm_hostname' => ['type' => 'string', 'description' => 'Typed target hostname. Defense-in-depth friction only; grant, held/default posture, and kill-switch are the real gates.'],
                'shell' => ['type' => 'string', 'enum' => ['cmd', 'powershell', 'shell'], 'description' => 'Command shell.'],
                'cmd' => ['type' => 'string', 'description' => 'Command body to execute. Avoid inline secrets; audits redact known credential shapes.'],
                'timeout' => ['type' => 'integer', 'description' => 'Timeout seconds, 10 to 30.'],
            ]),
            ['reason', 'confirm_hostname', 'shell', 'cmd', 'timeout'],
        );
    }

    /** @return array<string, mixed> */
    private static function stageCommandTool(): array
    {
        return self::tool(
            'tactical_stage_command',
            'Stage an arbitrary endpoint command for cockpit approval instead of running it now. The MCP call makes no upstream Tactical call; the execution payload is encrypted at rest and approval revalidates scope before audited dispatch.',
            array_merge(self::targetProperties(ticket: true), [
                'shell' => ['type' => 'string', 'enum' => ['cmd', 'powershell', 'shell'], 'description' => 'Command shell.'],
                'cmd' => ['type' => 'string', 'description' => 'Command body to hold for approval. Avoid inline secrets.'],
                'timeout' => ['type' => 'integer', 'description' => 'Timeout seconds, 10 to 30.'],
            ]),
            ['ticket_id', 'reason', 'shell', 'cmd', 'timeout'],
        );
    }

    /** @return array<string, mixed> */
    private static function rebootTool(): array
    {
        return self::tool(
            'tactical_reboot_device',
            'Reboot one server-derived endpoint immediately. This disrupts the user and active services. Requires an explicit token grant, reason, confirm_hostname friction, kill-switch, and audited TacticalActionService dispatch.',
            array_merge(self::targetProperties(), [
                'confirm_hostname' => ['type' => 'string', 'description' => 'Typed target hostname. Defense-in-depth friction only.'],
            ]),
            ['reason', 'confirm_hostname'],
        );
    }

    /** @return array<string, mixed> */
    private static function stageRebootTool(): array
    {
        return self::tool(
            'tactical_stage_reboot',
            'Stage an endpoint reboot for cockpit approval. The MCP call makes no upstream Tactical call; approval revalidates scope and dispatches through TacticalActionService.',
            self::targetProperties(ticket: true),
            ['ticket_id', 'reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function shutdownTool(): array
    {
        return self::tool(
            'tactical_shutdown_device',
            'Shut down one server-derived endpoint immediately. The device powers off and cannot be powered back on remotely; recovery requires physical/IPMI access. Requires an explicit token grant, reason, confirm_hostname friction, kill-switch, and audited TacticalActionService dispatch.',
            array_merge(self::targetProperties(), [
                'confirm_hostname' => ['type' => 'string', 'description' => 'Typed target hostname. Defense-in-depth friction only.'],
            ]),
            ['reason', 'confirm_hostname'],
        );
    }

    /** @return array<string, mixed> */
    private static function stageShutdownTool(): array
    {
        return self::tool(
            'tactical_stage_shutdown',
            'Stage an endpoint shutdown for cockpit approval. Shutdown powers off the device and it cannot be powered back on remotely; approval revalidates scope before dispatch.',
            self::targetProperties(ticket: true),
            ['ticket_id', 'reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function recoverTool(): array
    {
        return self::tool(
            'tactical_recover_mesh',
            'Recover Mesh agent services on one server-derived endpoint immediately. Requires an explicit token grant, reason, kill-switch, and audited TacticalActionService dispatch.',
            self::targetProperties(),
            ['reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function stageRecoverTool(): array
    {
        return self::tool(
            'tactical_stage_recover_mesh',
            'Stage a Mesh agent service recovery for cockpit approval. The MCP call makes no upstream Tactical call; approval revalidates scope before dispatch.',
            self::targetProperties(ticket: true),
            ['ticket_id', 'reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function setMaintenanceTool(): array
    {
        return self::tool(
            'tactical_set_maintenance',
            'Enable or disable Tactical maintenance mode for one server-derived endpoint immediately. This suppresses or resumes alerting. Requires an explicit token grant, reason, kill-switch, and audited TacticalActionService dispatch.',
            array_merge(self::targetProperties(), [
                'enabled' => ['type' => 'boolean', 'description' => 'true to enable maintenance mode, false to disable it.'],
            ]),
            ['reason', 'enabled'],
        );
    }

    /** @return array<string, mixed> */
    private static function stageMaintenanceTool(): array
    {
        return self::tool(
            'tactical_stage_maintenance',
            'Stage a Tactical maintenance-mode change for cockpit approval. The MCP call makes no upstream Tactical call; approval revalidates scope before dispatch.',
            array_merge(self::targetProperties(ticket: true), [
                'enabled' => ['type' => 'boolean', 'description' => 'true to enable maintenance mode, false to disable it.'],
            ]),
            ['ticket_id', 'reason', 'enabled'],
        );
    }

    /** @return array<string, mixed> */
    private static function remoteControlTool(): array
    {
        return self::tool(
            'tactical_open_remote_control',
            'Mint a one-time MeshCentral remote-control link for one server-derived endpoint. Requires an explicit token grant, reason, kill-switch, URL-free audits, and returns the URL with no-store response headers.',
            array_merge(self::targetProperties(), [
                'type' => ['type' => 'string', 'enum' => ['control', 'terminal', 'file'], 'description' => 'Remote session link type.'],
            ]),
            ['reason', 'type'],
        );
    }

    /** @return array<string, mixed> */
    private static function stageOpenRemoteControlTool(): array
    {
        return self::tool(
            'tactical_stage_open_remote_control',
            'Stage a MeshCentral remote-control session for cockpit approval instead of opening it now. On approval the link is minted fresh and surfaced to the approver; approval revalidates ticket, asset, kill-switch first.',
            array_merge(self::targetProperties(ticket: true), [
                'type' => ['type' => 'string', 'enum' => ['control', 'terminal', 'file'], 'description' => 'Remote session link type.'],
            ]),
            ['ticket_id', 'reason', 'type'],
        );
    }

    /** @return array<string, mixed> */
    private static function refreshSnapshotTool(): array
    {
        return self::tool(
            'tactical_refresh_device_snapshot',
            'Refresh the local Tactical device snapshot for one server-derived endpoint. This is a live read plus local write, not an endpoint mutation; it still requires an explicit token grant, reason, kill-switch.',
            self::targetProperties(),
            ['reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function serviceSelectorProperties(): array
    {
        return [
            'service_name' => [
                'type' => 'string',
                'description' => 'Service selector. The server resolves this against the current service list for the server-derived Tactical agent and then sends the canonical service name upstream.',
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function destructiveServiceConfirmProperties(): array
    {
        return [
            'confirm_hostname' => [
                'type' => 'string',
                'description' => 'Typed target hostname. Defense-in-depth friction only.',
            ],
            'confirm_service_name' => [
                'type' => 'string',
                'description' => 'Typed canonical service name. The server compares it after resolving service_name from the current service list.',
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function startServiceTool(): array
    {
        return self::tool(
            'tactical_start_service',
            'Start one Windows service on a server-derived endpoint immediately using Tactical POST services/{agent_id}/{svcname}/ with sv_action=start. Requires an explicit token grant, reason, kill-switch, current service-list resolution, dedup, and audited TacticalActionService dispatch.',
            array_merge(self::targetProperties(), self::serviceSelectorProperties()),
            ['reason', 'service_name'],
        );
    }

    /** @return array<string, mixed> */
    private static function stageStartServiceTool(): array
    {
        return self::tool(
            'tactical_stage_start_service',
            'Stage a Windows service start for cockpit approval instead of starting it now. Approval revalidates ticket, asset, kill-switch, and current service scope before dispatch.',
            array_merge(self::targetProperties(ticket: true), self::serviceSelectorProperties()),
            ['ticket_id', 'reason', 'service_name'],
        );
    }

    /** @return array<string, mixed> */
    private static function stopServiceTool(): array
    {
        return self::tool(
            'tactical_stop_service',
            'Stop one Windows service on a server-derived endpoint immediately. This can interrupt applications or dependent services. Requires an explicit token grant, reason, confirm_hostname, confirm_service_name, kill-switch, current service-list resolution, dedup, and audited TacticalActionService dispatch.',
            array_merge(self::targetProperties(), self::serviceSelectorProperties(), self::destructiveServiceConfirmProperties()),
            ['reason', 'service_name', 'confirm_hostname', 'confirm_service_name'],
        );
    }

    /** @return array<string, mixed> */
    private static function stageStopServiceTool(): array
    {
        return self::tool(
            'tactical_stage_stop_service',
            'Stage a Windows service stop for cockpit approval instead of stopping it now. Stopping a service can interrupt applications or dependent services; approval revalidates ticket, asset, kill-switch, and current service scope before dispatch.',
            array_merge(self::targetProperties(ticket: true), self::serviceSelectorProperties()),
            ['ticket_id', 'reason', 'service_name'],
        );
    }

    /** @return array<string, mixed> */
    private static function restartServiceTool(): array
    {
        return self::tool(
            'tactical_restart_service',
            'Restart one Windows service on a server-derived endpoint immediately. Tactical stops then starts the service, which can interrupt applications or dependent services. Requires an explicit token grant, reason, confirm_hostname, confirm_service_name, kill-switch, current service-list resolution, dedup, and audited TacticalActionService dispatch.',
            array_merge(self::targetProperties(), self::serviceSelectorProperties(), self::destructiveServiceConfirmProperties()),
            ['reason', 'service_name', 'confirm_hostname', 'confirm_service_name'],
        );
    }

    /** @return array<string, mixed> */
    private static function stageRestartServiceTool(): array
    {
        return self::tool(
            'tactical_stage_restart_service',
            'Stage a Windows service restart for cockpit approval instead of restarting it now. Tactical stops then starts the service; approval revalidates ticket, asset, kill-switch, and current service scope before dispatch.',
            array_merge(self::targetProperties(ticket: true), self::serviceSelectorProperties()),
            ['ticket_id', 'reason', 'service_name'],
        );
    }

    /** @return array<string, mixed> */
    private static function setServiceStartTypeTool(): array
    {
        return self::tool(
            'tactical_set_service_start_type',
            'Set one Windows service start type on a server-derived endpoint using Tactical PUT services/{agent_id}/{svcname}/ with startType. This can affect service startup after reboot or recovery. Requires an explicit token grant, reason, kill-switch, current service-list resolution, start_type allowlist, dedup, and audited TacticalActionService dispatch.',
            array_merge(self::targetProperties(), self::serviceSelectorProperties(), [
                'start_type' => [
                    'type' => 'string',
                    'enum' => ServiceStartTypeAction::ALLOWED_START_TYPES,
                    'description' => 'Allowed Tactical startType value.',
                ],
            ]),
            ['reason', 'service_name', 'start_type'],
        );
    }

    /** @return array<string, mixed> */
    private static function patchSelectorProperties(): array
    {
        return [
            'patch_id' => [
                'type' => 'integer',
                'description' => 'Optional Windows update id from tactical_get_device_patches. The server re-reads current patches for the derived Tactical agent and sends the matching id upstream.',
            ],
            'guid' => [
                'type' => 'string',
                'description' => 'Optional Windows update GUID selector. The server resolves it against the current patch list for the derived Tactical agent.',
            ],
            'kb' => [
                'type' => 'string',
                'description' => 'Optional KB selector such as KB5000001. The server resolves it against the current patch list for the derived Tactical agent.',
            ],
            'title' => [
                'type' => 'string',
                'description' => 'Optional exact patch title selector. The server resolves it against the current patch list for the derived Tactical agent.',
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function scanPatchesTool(): array
    {
        return self::tool(
            'tactical_scan_patches',
            'Start a Windows update scan on one server-derived endpoint using Tactical POST winupdate/{agent_id}/scan/. Requires explicit grant, reason, kill-switch, dedup, and audited TacticalActionService dispatch.',
            self::targetProperties(),
            ['reason'],
        );
    }

    /** @return array<string, mixed> */
    private static function setPatchActionTool(): array
    {
        return self::tool(
            'tactical_set_patch_action',
            'Set one visible Windows update action on a server-derived endpoint using Tactical PUT winupdate/{pk}/ with action only. The upstream serializer accepts broad fields; this tool narrows it to action=approve|ignore|nothing|inherit after resolving the update from the current agent patch list.',
            array_merge(self::targetProperties(), self::patchSelectorProperties(), [
                'action' => [
                    'type' => 'string',
                    'enum' => PatchAction::ALLOWED_ACTIONS,
                    'description' => 'Allowed Tactical WinUpdate action value.',
                ],
            ]),
            ['reason', 'action'],
        );
    }

    /** @return array<string, mixed> */
    private static function installApprovedPatchesTool(): array
    {
        return self::tool(
            'tactical_install_approved_patches',
            'Install all approved Windows updates on one server-derived endpoint immediately using Tactical POST winupdate/{agent_id}/install/. Approved Windows updates can reboot, interrupt users, and change system state. Requires explicit grant, reason, confirm_hostname, confirm_install, kill-switch, dedup, and audited TacticalActionService dispatch.',
            array_merge(self::targetProperties(), [
                'confirm_hostname' => ['type' => 'string', 'description' => 'Typed target hostname. Defense-in-depth friction only.'],
                'confirm_install' => ['type' => 'string', 'description' => 'Type exactly: install approved patches'],
            ]),
            ['reason', 'confirm_hostname', 'confirm_install'],
        );
    }

    /** @return array<string, mixed> */
    private static function stageInstallApprovedPatchesTool(): array
    {
        return self::tool(
            'tactical_stage_install_approved_patches',
            'Stage installation of all approved Windows updates on one endpoint for cockpit approval. Approved Windows updates can reboot, interrupt users, and change system state; approval revalidates ticket, asset, kill-switch, and server-derived agent scope before dispatch.',
            self::targetProperties(ticket: true),
            ['ticket_id', 'reason'],
        );
    }
}
