<?php

namespace App\Services\Tactical;

use App\Models\Asset;
use App\Models\TacticalActionLog;
use App\Models\User;
use App\Services\Tactical\Actions\ActionRedactor;
use App\Services\Tactical\Actions\InvalidActionParams;
use App\Services\Tactical\Actions\RunCommandAction;
use App\Services\Tactical\Actions\RunScriptAction;
use App\Services\Tactical\Actions\TacticalAction;
use App\Services\Tactical\Actions\TacticalActionResult;
use App\Support\TacticalConfig;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The Tactical action bus (spec §5.1, §5.2) — the single chokepoint EVERY
 * endpoint-affecting action flows through. One pipeline for all of them:
 *
 *   1. resolve   — Asset → linked tactical_assets.agent_id (else `error`)
 *   2. authorize — single-tier capability gate (else `denied`)
 *   3. validate  — action->validateParams (InvalidActionParams ⇒ `rejected`)
 *   4. confirm   — destructive actions require a valid confirm token (else `blocked`)
 *   5. execute   — a run_command matching one that ended `outcome_unknown`
 *                  on this agent within the hold window is `blocked`, not
 *                  sent (#3971); a run_script with the same script id and
 *                  matching arguments likewise (#8354). Otherwise action->execute, catching
 *                  TacticalClientException and classifying it on the
 *                  STRUCTURED signal (M2): transport failure ⇒ `offline`,
 *                  except a run_command timeout after the request was sent
 *                  ⇒ `outcome_unknown` (#3971). A run_command whose send got
 *                  HTTP 502, 503, 504 or 524 is `outcome_unknown` too (#9584);
 *                  a scheduled command catches its own send errors, so none
 *                  of them is classified here. A run_script is also
 *                  `outcome_unknown` when it was sent and got no answer, or got
 *                  an HTTP 400 that names a NATS failure (#8354), or HTTP 502,
 *                  503, 504 or 524 (#9581). Otherwise an HTTP 400 that says the
 *                  agent cannot be reached ⇒ `offline`, and an HTTP error that
 *                  none of these rules covers ⇒ `error`
 *   6. audit     — write exactly ONE immutable, redacted TacticalActionLog row
 *                  on EVERY path, with a correlation id
 *   7. return    — the normalized result (never an unhandled exception)
 *
 * Authenticated-hit denials only — Laravel's auth middleware rejects truly
 * unauthenticated requests before the bus, so those live in the app log (the
 * "audit all" claim is scoped to what reaches the bus; spec §11.2).
 */
class TacticalActionService
{
    /**
     * #3971: how long a run_command that ended `outcome_unknown` holds a
     * matching command to the same agent (see commandOutcomeUnknownRecently()).
     * #8354: a run_script holds a matching script run for as long.
     */
    public const OUTCOME_UNKNOWN_HOLD_HOURS = 24;

    /** #3971: the action key every run_command lane dispatches under. */
    private const RUN_COMMAND_KEY = 'tactical.run_command';

    /** #8354: the action key every script lane dispatches under. */
    private const RUN_SCRIPT_KEY = 'tactical.run_script';

    public function __construct(
        private readonly TacticalClient $client,
        private readonly ActionRedactor $redactor = new ActionRedactor,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     * @param  string|null  $actorLabel  attribution when there is no User (M1:
     *                                   the AI-triage path passes 'ai-triage')
     * @param  int|null  $ticketId  ticket-originated paths pass the ticket id so
     *                              the audit row carries per-incident ITIL history (m1)
     */
    public function dispatch(
        TacticalAction $action,
        Asset $target,
        ?User $actor,
        array $params,
        ?string $confirmToken = null,
        ?string $actorLabel = null,
        ?int $ticketId = null,
    ): TacticalActionResult {
        $correlationId = (string) Str::uuid();
        $agentId = $target->tacticalAsset?->agent_id;
        $label = $this->resolveActorLabel($actor, $actorLabel);

        // 1. resolve
        if (empty($agentId)) {
            return $this->audit(
                $action, $target, $actor, $label, null, $params, $ticketId, $correlationId,
                TacticalActionResult::error('Asset is not linked to a Tactical agent'),
            );
        }

        // 2. authorize — single-tier: any authenticated staff OR a system label.
        if ($actor === null && $actorLabel === null) {
            return $this->audit(
                $action, $target, null, $label, $agentId, $params, $ticketId, $correlationId,
                TacticalActionResult::denied('Not authorized to dispatch Tactical actions'),
            );
        }

        if (! TacticalConfig::isEnabled()) {
            return $this->audit(
                $action, $target, $actor, $label, $agentId, $params, $ticketId, $correlationId,
                TacticalActionResult::blocked('Tactical integration is disabled or not configured'),
            );
        }

        // 3. validate + normalize params.
        try {
            $params = $action->validateParams($params);
        } catch (InvalidActionParams $e) {
            return $this->audit(
                $action, $target, $actor, $label, $agentId, $params, $ticketId, $correlationId,
                TacticalActionResult::rejected($e->getMessage()),
            );
        }

        // 4. confirm — destructive actions require a token bound to {action,agent,actor}.
        if ($action->isDestructive()) {
            $ok = $confirmToken !== null && TacticalActionConfirmToken::verify(
                $confirmToken,
                $action->key(),
                $agentId,
                $actor?->id,
                $this->payloadHash($action, $params),
            );

            if (! $ok) {
                return $this->audit(
                    $action, $target, $actor, $label, $agentId, $params, $ticketId, $correlationId,
                    TacticalActionResult::blocked('Confirmation required (or it expired) for this destructive action'),
                );
            }
        }

        // #3971: a run_command whose last matching send to this agent ended
        // `outcome_unknown` may have run, so it is not sent again on the
        // assumption that it did not. Held here, at the chokepoint every lane
        // dispatches through, so a retry from another surface is held too. The
        // action is matched by key (isRunCommand()), so the scheduled lane is too.
        if ($this->isRunCommand($action) && $this->commandOutcomeUnknownRecently($action, $agentId, $params)) {
            return $this->audit(
                $action, $target, $actor, $label, $agentId, $params, $ticketId, $correlationId,
                TacticalActionResult::blocked('A matching command was sent to this device within the last '.self::OUTCOME_UNKNOWN_HOLD_HOURS.' hours and may have run. No answer showed whether it did. It was not sent again. Check the device to find out whether it ran.'),
            );
        }

        // #8354: the same hold for a script run.
        if ($this->isRunScript($action) && ($heldUntil = $this->scriptHeldUntil($action, $agentId, $params)) !== null) {
            return $this->audit(
                $action, $target, $actor, $label, $agentId, $params, $ticketId, $correlationId,
                TacticalActionResult::blocked('This script was sent to this device with matching arguments and may have run. No answer showed whether it did. It was not sent again. Refused until '.self::holdEndText($heldUntil).'. Check the device.'),
            );
        }

        // 5. execute + classify.
        try {
            $result = $action->execute($this->client, $agentId, $params);
        } catch (TacticalClientException $e) {
            // #3971: scoped to run_command, the verb this defect covers; other
            // actions are classified as before. Checked before isAgentOffline(),
            // which is true for every transport failure, this one included.
            // #9584: a proxy's error answer does not show whether the command ran.
            if ($this->isRunCommand($action) && ($e->timedOutAfterSend() || $e->isProxyError())) {
                $result = TacticalActionResult::outcomeUnknown(RunCommandAction::OUTCOME_UNKNOWN_MESSAGE);
            } elseif ($this->isRunScript($action) && ($e->sentWithoutAnswer() || $e->isProxyError() || $this->isNatsMarker($e))) {
                // #8354: a script that was sent is never `offline`, which the approval
                // path queues to run again. #9581: after a proxy's error answer it is not
                // `error` either, which sets no hold.
                $result = TacticalActionResult::outcomeUnknown(RunScriptAction::OUTCOME_UNKNOWN_MESSAGE);
            } elseif ($this->isAgentOffline($e)) {
                $result = TacticalActionResult::offline('Tactical agent is unreachable (offline)');
            } else {
                // M2: a genuine HTTP error (auth/4xx/5xx) is NEVER collapsed to offline.
                Log::error('[TacticalActionService] action failed with an HTTP error', [
                    'action' => $action->key(),
                    'agent_id' => $agentId,
                    'status' => $e->statusCode(),
                    'correlation_id' => $correlationId,
                ]);
                $result = TacticalActionResult::error(
                    'Tactical API error'.($e->statusCode() ? " (HTTP {$e->statusCode()})" : '')
                );
            }
        }

        // 6 + 7. audit and return.
        return $this->audit(
            $action, $target, $actor, $label, $agentId, $params, $ticketId, $correlationId, $result,
        );
    }

    /**
     * Is this failure the agent being unreachable (offline) vs. a genuine error?
     *
     * Transport failures (no HTTP response) are always offline. Additionally,
     * Tactical signals an unreachable agent with an HTTP 400 whose body is a
     * known marker (e.g. "Unable to contact the agent" / "natsdown") — confirmed
     * against a live agent. Those classify as offline; everything else
     * (401/403/404/5xx, or any other status) stays a real error to surface.
     *
     * The marker body-sniff is SCOPED to HTTP 400 (code-review M2 hardening):
     * the markers are matched as substrings, so a genuine auth/permission error
     * (401/403) or a 5xx whose body merely CONTAINS "agent is offline" must NOT
     * be reclassified as a safe offline no-op — that would mask a key compromise
     * or RBAC failure. Only Tactical's 400 natsdown carries the marker.
     */
    private function isAgentOffline(TacticalClientException $e): bool
    {
        if ($e->isTransportFailure()) {
            return true;
        }

        if ($e->statusCode() !== 400) {
            return false;
        }

        $body = strtolower((string) $e->responseBody());

        if ($body === '') {
            return false;
        }

        foreach (['unable to contact the agent', 'natsdown', 'agent is offline', 'nats timeout'] as $marker) {
            if (str_contains($body, $marker)) {
                return true;
            }
        }

        return false;
    }

    /**
     * #8354: an HTTP 400 whose body names a NATS failure. For a script this is the
     * same answer as the bare "natsdown" string, which is outcome_unknown.
     */
    private function isNatsMarker(TacticalClientException $e): bool
    {
        $body = strtolower((string) $e->responseBody());

        return $e->statusCode() === 400
            && (str_contains($body, 'natsdown') || str_contains($body, 'nats timeout'));
    }

    private function isRunScript(TacticalAction $action): bool
    {
        return $action->key() === self::RUN_SCRIPT_KEY;
    }

    /** #8354: when a hold ends, in the app timezone, rounded up to the minute. */
    public static function holdEndText(CarbonInterface $heldUntil): string
    {
        return $heldUntil->copy()->ceilMinute()->toAppTz()->format('M j, Y g:i A T');
    }

    /**
     * #8354: when the hold on this script run ends, or null when it is not held.
     * Held when a run of the same script id with the same arguments on this agent
     * ended `outcome_unknown` within the hold window; the latest such run sets the
     * end. As for run_command, the timeout, actor, ticket and lane are not compared,
     * and the redacted arguments are: arguments that redact alike are held together.
     *
     * @param  array<string, mixed>  $params  post-validateParams
     */
    private function scriptHeldUntil(TacticalAction $action, string $agentId, array $params): ?CarbonInterface
    {
        $redacted = $this->redactor->redactParams($params);

        $row = TacticalActionLog::query()
            ->where('action_key', $action->key())
            ->where('agent_id', $agentId)
            ->where('result_status', 'outcome_unknown')
            ->where('created_at', '>=', now()->subHours(self::OUTCOME_UNKNOWN_HOLD_HOURS))
            ->orderByDesc('created_at')
            ->get(['params', 'created_at'])
            ->first(fn (TacticalActionLog $row): bool => is_array($row->params)
                && ($row->params['tactical_script_id'] ?? null) === ($redacted['tactical_script_id'] ?? null)
                && ($row->params['args'] ?? null) === ($redacted['args'] ?? null));

        return $row?->created_at?->copy()->addHours(self::OUTCOME_UNKNOWN_HOLD_HOURS);
    }

    /**
     * #3971: matched on the key, not the class: the scheduled lane sends the
     * same command as a TacticalScheduledAction keyed tactical.run_command.
     */
    private function isRunCommand(TacticalAction $action): bool
    {
        return $action->key() === self::RUN_COMMAND_KEY;
    }

    /**
     * #3971: whether a run_command with the same shell and command text went to
     * this agent within the hold window and ended `outcome_unknown`. Timeout,
     * actor, ticket and lane are not compared: a changed timeout or a retry from
     * another surface is still the same command on the same device. The audit
     * row stores params redacted, so the redacted forms are compared; commands
     * that redact alike are held together, which holds more, never less.
     *
     * @param  array<string, mixed>  $params  post-validateParams
     */
    private function commandOutcomeUnknownRecently(TacticalAction $action, string $agentId, array $params): bool
    {
        $redacted = $this->redactor->redactParams($params);

        return TacticalActionLog::query()
            ->where('action_key', $action->key())
            ->where('agent_id', $agentId)
            ->where('result_status', 'outcome_unknown')
            ->where('created_at', '>=', now()->subHours(self::OUTCOME_UNKNOWN_HOLD_HOURS))
            ->get(['params'])
            ->contains(fn (TacticalActionLog $row): bool => is_array($row->params)
                && ($row->params['shell'] ?? null) === ($redacted['shell'] ?? null)
                && ($row->params['cmd'] ?? null) === ($redacted['cmd'] ?? null));
    }

    /**
     * Hook for a payload-bound confirm token (amendment M8). Reboot has no
     * free-text payload (null); P3's ad-hoc `cmd` will override an action method
     * to return sha256 of the canonical resolved command. Kept here so the bus
     * binds the hash uniformly without each action re-deriving it.
     *
     * @param  array<string, mixed>  $params
     */
    private function payloadHash(TacticalAction $action, array $params): ?string
    {
        if (method_exists($action, 'payloadHash')) {
            /** @var string|null $hash */
            $hash = $action->payloadHash($params);

            return $hash;
        }

        return null;
    }

    private function resolveActorLabel(?User $actor, ?string $actorLabel): string
    {
        if ($actorLabel !== null && $actorLabel !== '') {
            return $actorLabel;
        }

        return $actor?->email ?? $actor?->name ?? 'unknown';
    }

    /**
     * Write exactly one immutable, redacted audit row and return the result
     * unchanged. Redaction (B1) is applied PER VALUE before building the JSON
     * column — never redact(json_encode(...)).
     *
     * @param  array<string, mixed>  $params
     */
    private function audit(
        TacticalAction $action,
        Asset $target,
        ?User $actor,
        string $actorLabel,
        ?string $agentId,
        array $params,
        ?int $ticketId,
        string $correlationId,
        TacticalActionResult $result,
    ): TacticalActionResult {
        $audit = $result->audit();

        TacticalActionLog::create([
            'actor_id' => $actor?->id,
            'actor_label' => $actorLabel,
            'action_key' => $action->key(),
            'agent_id' => $agentId,
            'asset_id' => $target->id,
            'ticket_id' => $ticketId,
            'target_label' => $this->redactor->redactString((string) ($target->hostname ?? $target->name ?? 'unknown')),
            'params' => $this->redactor->redactParams($params),
            'result_status' => $audit['result_status'],
            'retcode' => $audit['retcode'],
            'output' => $this->redactor->redactOutput($audit['output']),
            'message' => $audit['message'] !== null
                ? $this->redactor->redactString($audit['message'])
                : null,
            'correlation_id' => $correlationId,
        ]);

        return $result;
    }
}
