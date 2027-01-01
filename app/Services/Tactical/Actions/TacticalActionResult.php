<?php

namespace App\Services\Tactical\Actions;

/**
 * The normalized outcome of a Tactical action dispatch (spec §5.1/§5.2).
 *
 * Every path through the bus — happy, offline, auth-denied, param-rejected,
 * confirm-blocked, or upstream error — returns one of these, never an
 * unhandled exception to the caller. The status set (amendment m2):
 *
 *   ok       — executed, agent responded
 *   offline  — transport/NATS failure; the agent is unreachable (a normal,
 *              safe result, NOT an error page)
 *   error    — an upstream/HTTP error (e.g. 4xx/5xx) — distinct from offline so
 *              auth failures / key compromise are never masked
 *   denied   — the actor failed the capability gate
 *   rejected — params failed validation (action NOT executed)
 *   blocked  — refused before execution, e.g. a destructive action lacked a
 *              valid confirm token, a #3971 hold, or the matching-send lock, in
 *              which case $matchingSend says which of its two states (NOT executed)
 *   outcome_unknown — (#3971) the request was sent and no answer came back
 *              before the timeout; the action may have run. For run_script
 *              and run_command also an HTTP 502, 503, 504 or 524 on the send
 *              (#9581, #9584). For run_script (#8354)
 *              also a connection lost after sending, and an answer that
 *              does not show whether the script ran. RunScriptAction puts the
 *              text of such an answer in stdout; an HTTP 400 that names a NATS
 *              failure is classified in the bus and leaves stdout null
 *   no_output — run_command only: Tactical answered, but the reply carried
 *              no stdout, no stderr and no numeric retcode, so nothing shows whether
 *              the command ran or what it returned. Not ok, and not an empty
 *              result. Distinct from outcome_unknown: the agent did answer,
 *              so it does not trigger the #3971 re-run hold.
 *
 * It is immutable and side-effect-free.
 */
final class TacticalActionResult
{
    public function __construct(
        public readonly string $status,
        public readonly ?string $stdout = null,
        public readonly ?int $retcode = null,
        public readonly ?string $message = null,
        public readonly ?string $stderr = null,
        public readonly ?string $sessionUrl = null,
        /** MatchingSendLock::BUSY or ::UNAVAILABLE when that lock refused the send, else null. Not stored. */
        public readonly ?string $matchingSend = null,
    ) {}

    public static function ok(?string $stdout = null, ?int $retcode = null, ?string $stderr = null): self
    {
        return new self('ok', $stdout, $retcode, null, $stderr);
    }

    /**
     * A live, credential-bearing session URL (e.g. a MeshCentral remote-control
     * link). It rides in $sessionUrl, NOT $stdout, precisely so audit() cannot
     * persist it: the staged-approval path routes through the bus's audit(), and
     * a live session URL must reach the approver exactly once and never be stored.
     * status is 'ok' so the caller's isOk() branch surfaces it. Only
     * RemoteControlAction sets this (psa-5s4r2 / so-1jq4).
     */
    public static function session(string $url): self
    {
        return new self('ok', null, null, null, null, $url);
    }

    public static function offline(string $message): self
    {
        return new self('offline', null, null, $message);
    }

    /**
     * Sent, and nothing shows whether the action ran, so it may have (#3971, #8354).
     * $answer is the text of an answer that did not show it, when the caller kept one.
     */
    public static function outcomeUnknown(string $message, ?string $answer = null): self
    {
        return new self('outcome_unknown', $answer, null, $message);
    }

    /** An answered run_command whose reply had no output and no numeric retcode — not ok, not an empty result. */
    public static function noOutput(): self
    {
        return new self('no_output', null, null, 'no output captured (retcode unknown); the command may have run');
    }

    public static function error(string $message): self
    {
        return new self('error', null, null, $message);
    }

    public static function denied(string $message): self
    {
        return new self('denied', null, null, $message);
    }

    /** Params failed validation — the action was not executed. */
    public static function rejected(string $message): self
    {
        return new self('rejected', null, null, $message);
    }

    /** Refused before execution (e.g. a missing/expired confirm token, a #3971 hold) — not executed. */
    public static function blocked(string $message, ?string $matchingSend = null): self
    {
        return new self('blocked', null, null, $message, matchingSend: $matchingSend);
    }

    public function isOk(): bool
    {
        return $this->status === 'ok';
    }

    public function isOffline(): bool
    {
        return $this->status === 'offline';
    }

    public function isOutcomeUnknown(): bool
    {
        return $this->status === 'outcome_unknown';
    }

    /**
     * The columns the bus (T5) writes onto the tactical_action_logs row,
     * keyed to match the table. The bus is responsible for redacting/truncating
     * `output` before persistence; the keys here are the canonical shape.
     *
     * The audit table has no stderr column, so stderr is folded into `output`
     * under a clear marker — it is still redacted + persisted as one blob.
     *
     * @return array{result_status: string, output: ?string, retcode: ?int, message: ?string}
     */
    public function audit(): array
    {
        // NOTE: $sessionUrl is DELIBERATELY absent here. A live session URL is a
        // one-time credential surfaced to the approver, never a persisted field —
        // adding it to this row would leak it into tactical_action_logs.output.
        $output = $this->stdout;
        if ($this->stderr !== null && $this->stderr !== '') {
            $output = ($output ?? '')."\n[stderr]\n".$this->stderr;
        }

        return [
            'result_status' => $this->status,
            'output' => $output,
            'retcode' => $this->retcode,
            'message' => $this->message,
        ];
    }
}
