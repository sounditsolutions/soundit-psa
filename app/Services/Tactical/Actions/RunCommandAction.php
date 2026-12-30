<?php

namespace App\Services\Tactical\Actions;

use App\Services\Tactical\TacticalClient;

/**
 * Ad-hoc command — the headline DESTRUCTIVE action and the most dangerous
 * capability in the integration: it runs an arbitrary command on an endpoint
 * (arbitrary remote code execution). isDestructive() === true, so the bus
 * requires a confirm token; and because cmd has free-text payload, the token is
 * bound to payloadHash() = sha256 of the canonical {shell,cmd,timeout} (spec
 * §11.3 / amendment A2) — a confirm minted for `whoami` cannot be replayed to
 * run `format C:`.
 *
 * Defenses (all server-side, fail-closed):
 *   - shell is allow-listed to exactly Tactical's set (C2); absent/empty rejects.
 *   - timeout is bounded 10..30 (C2, #3971); 0/huge rejects. TacticalClient::cmd()
 *     waits timeout + 15s for Tactical's answer, capped at 45s under nginx's 60s
 *     default, so a longer timeout would end the request before Tactical answers
 *     and leave the command's outcome unknown.
 *   - the command is a DISCRETE opaque field — NO PSA-side tokenization or shell
 *     concatenation (A2); only an outer trim() for the empty-check. The trimmed
 *     string is what is hashed AND executed (hashed==run). Staff see it as summary()
 *     or approvalText() shows it, with secrets hidden.
 *   - the dangerous body fields (custom_shell / env_vars / run_as_user) are
 *     pinned in TacticalClient::cmd, never threaded from input (C1).
 *
 * Side-effect-free w.r.t. PSA models (m5): it talks only to TacticalClient; the
 * bus owns audit (redacted) and the controller owns any ticket-note side effect.
 */
class RunCommandAction implements TacticalAction
{
    /** The message TacticalActionService puts in the result of a run_command that ends `outcome_unknown` (#3971, #9584). */
    public const OUTCOME_UNKNOWN_MESSAGE = 'The command was sent, but Tactical gave no answer that shows whether it ran. It may have run. Do not run it again before checking the device.';

    private const TIMEOUT_MIN = 10;

    /** #3971: timeout + TacticalClient's 15s margin must fit its 45s cmd() budget. */
    private const TIMEOUT_MAX = 30;

    /** #3971: the maximum before it was lowered; proposals and schedules stored earlier may carry up to this. */
    private const PREVIOUS_TIMEOUT_MAX = 600;

    /** Tactical's exact accepted shell set (parity, no PSA-side OS narrowing). */
    private const ALLOWED_SHELLS = ['cmd', 'powershell', 'shell'];

    /** Stands in front of each line that approvalText() shows of the command. The command can hold it too. */
    public const LINE_MARK = '│';

    /** The most lines of the command that approvalText() shows, counted after secrets are hidden. */
    private const SHOWN_LINES = 40;

    /** The most characters approvalText() shows of the command, counted as they stand on the card: each character of a code counts, each line break counts as one, the mark and the space in front of each line do not count. */
    private const SHOWN_MAX = 2000;

    public function __construct(
        private readonly ActionRedactor $redactor = new ActionRedactor,
    ) {}

    public function key(): string
    {
        return 'tactical.run_command';
    }

    public function isDestructive(): bool
    {
        return true;
    }

    /**
     * Fail-closed validation → the ONE canonical {shell, cmd, timeout} the
     * payloadHash, confirm token, display, and execution all derive from
     * (amendment A1/A2). Order is canonical so json_encode is stable.
     *
     * @param  array<string, mixed>  $params
     * @return array{cmd: string, shell: string, timeout: int}
     */
    public function validateParams(array $params): array
    {
        $shell = $params['shell'] ?? null;
        if (! is_string($shell) || ! in_array($shell, self::ALLOWED_SHELLS, true)) {
            throw new InvalidActionParams(
                'shell must be one of: '.implode(', ', self::ALLOWED_SHELLS).'.'
            );
        }

        $rawCmd = $params['cmd'] ?? null;
        if (! is_string($rawCmd)) {
            throw new InvalidActionParams('A command is required.');
        }
        // A2: an OUTER trim only — the command content is NOT otherwise altered.
        $cmd = trim($rawCmd);
        if ($cmd === '') {
            throw new InvalidActionParams('A command is required.');
        }

        $timeout = $params['timeout'] ?? null;
        if (! is_numeric($timeout)) {
            throw new InvalidActionParams('timeout must be an integer.');
        }
        $timeout = (int) $timeout;
        if ($timeout < self::TIMEOUT_MIN || $timeout > self::TIMEOUT_MAX) {
            $message = 'timeout must be between '.self::TIMEOUT_MIN.' and '.self::TIMEOUT_MAX.' seconds.';
            // #3971: a staged proposal or scheduled run stored under the old maximum
            // is refused here at approval; the refusal says why.
            if ($timeout > self::TIMEOUT_MAX && $timeout <= self::PREVIOUS_TIMEOUT_MAX) {
                $message .= ' The maximum was lowered from '.self::PREVIOUS_TIMEOUT_MAX.' to '.self::TIMEOUT_MAX.' seconds.';
            }

            throw new InvalidActionParams($message);
        }

        // Exactly the canonical triplet — the dangerous body keys (custom_shell /
        // env_vars / run_as_user) are dropped here and pinned in the client (C1/C2).
        return [
            'cmd' => $cmd,
            'shell' => $shell,
            'timeout' => $timeout,
        ];
    }

    /**
     * The confirm-token binding (amendment A2): sha256 over the canonical typed
     * array [shell, cmd, timeout]. Stable for a given command; changes the instant
     * the command (or shell/timeout) changes, so a token can't be reused for a
     * different command. Receives post-validateParams params.
     *
     * @param  array<string, mixed>  $params
     */
    public function payloadHash(array $params): ?string
    {
        $shell = (string) ($params['shell'] ?? '');
        $cmd = (string) ($params['cmd'] ?? '');
        $timeout = (int) ($params['timeout'] ?? 0);

        return hash('sha256', json_encode([$shell, $cmd, $timeout]));
    }

    /**
     * The exact resolved command, secret-redacted (B1/B2). Routed through
     * ActionRedactor::redactCommandString — WikiRedactor + the bare-credential
     * backstop + the command-line credential shapes — because a free-text cmd is
     * one opaque string the argv-flag layer can't help with.
     *
     * @param  array<string, mixed>  $params  post-validateParams
     */
    public function summary(array $params): string
    {
        $shell = (string) ($params['shell'] ?? '?');
        $cmd = (string) ($params['cmd'] ?? '');

        return '['.$shell.'] '.$this->redactor->redactCommandString($cmd);
    }

    /**
     * The device and the command, for staff who decide on a held run. Secrets are hidden
     * first, then characters are coded by VisibleCodes, then the command is cut. Each line
     * of it that is left stands behind LINE_MARK. The number of lines of the command, and
     * what is said about it, stand in front of them. When markedLines() gives null, the
     * text says that the command could not be shown, and has no line of it.
     *
     * @param  array<string, mixed>  $params  post-validateParams
     */
    public function approvalText(array $params, string $device): string
    {
        $shell = '['.($params['shell'] ?? '?').'] ';
        $command = (string) ($params['cmd'] ?? '');

        return 'Run command on '.$this->deviceName($device).': '.$shell
            .($this->markedLines($command, "Run command on {$device}: {$shell}") ?? 'the command could not be shown');
    }

    /** $text without the mark, which is shown as its code: for text that stands beside the marked lines. */
    public static function withoutLineMark(string $text): string
    {
        return str_replace(self::LINE_MARK, '\u{2502}', $text);
    }

    private function deviceName(string $device): string
    {
        try {
            $name = $this->redactor->redactString($device);
        } catch (\Throwable) {
            return '(name not available)';
        }
        $coded = VisibleCodes::in($name);
        if ($coded === null) {
            return '(name not available)';
        }
        $shown = self::withoutLineMark($coded);

        return $shown === $name ? $shown : '('.VisibleCodes::SHOWN.': '.$shown.')';
    }

    /** Null when hiding, coding or cutting fails, when hiding leaves nothing, or when the text in front changes what is hidden. */
    private function markedLines(string $command, string $before): ?string
    {
        try {
            $hidden = $this->redactor->redactCommandString($command);
            $kept = $this->redactor->redactString($hidden);
            // The text in front can make a hiding rule reach into the command. Then $kept is not the end of this text.
            $inContext = $this->redactor->redactString($before.$hidden);
        } catch (\Throwable) {
            return null;
        }
        if ($kept === '' || ! str_ends_with($inContext, $kept)) {
            return null;
        }

        $lines = [];
        foreach (preg_split('~\r?\n~', $kept) as $line) {
            $lines[] = VisibleCodes::in($line);
        }
        if (in_array(null, $lines, true)) {
            return null;
        }
        $first = implode("\n", array_slice($lines, 0, self::SHOWN_LINES));
        $shown = VisibleCodes::cut($first, self::SHOWN_MAX);
        if ($shown === null) {
            return null;
        }

        $count = preg_match_all('~\n~', $command) + 1;
        $words = implode('; ', array_filter([
            $kept !== $command ? 'some values are hidden' : null,
            str_contains($shown, '\\') ? VisibleCodes::SHOWN : null,
            match (true) {
                $shown !== $first => 'cut after '.self::SHOWN_MAX.' characters',
                count($lines) > self::SHOWN_LINES => 'cut after '.self::SHOWN_LINES.' lines',
                default => null,
            },
        ]));

        return $count.($count === 1 ? ' line' : ' lines').($words !== '' ? " ({$words})" : '')
            ."\n".self::LINE_MARK.' '.str_replace("\n", "\n".self::LINE_MARK.' ', $shown);
    }

    public function execute(TacticalClient $client, string $agentId, array $params): TacticalActionResult
    {
        $raw = $client->cmd(
            $agentId,
            (string) $params['cmd'],
            (string) $params['shell'],
            (int) $params['timeout'],
        );

        // D1: the cmd endpoint returns a bare STRING as the PRIMARY shape (spec
        // §3), so a non-array result is the EXPECTED case — normalize it to stdout.
        // An object reply is the secondary/defensive case.
        //
        // Fail closed on an empty reply that carries no numeric retcode (card 6b0dadb1,
        // reversing D1's empty-string-is-ok rule). Inferred from code, not measured
        // on a live agent: Tactical's posix agent replies with stdout + stderr only
        // and drops the exit code and any start error, so a command that never
        // started would answer exactly like one that printed nothing. With no
        // output and no numeric retcode, nothing shows the command ran, so the result is
        // `no_output`, never `ok`. A numeric retcode does show it ran, so an empty
        // reply WITH a numeric retcode stays `ok`. TacticalClient::post() maps a
        // null or empty body to [], so that shape lands in the array branch.
        if (is_array($raw)) {
            $stdout = $raw['stdout'] ?? $raw['output'] ?? $raw['results'] ?? '';
            if (! is_scalar($stdout)) {
                $stdout = '';
            }
            $stderr = $raw['stderr'] ?? null;
            if (! is_scalar($stderr)) {
                $stderr = null;
            }

            $stdout = (string) $stdout;
            $stderr = $stderr !== null && (string) $stderr !== '' ? (string) $stderr : null;
            $retcode = $this->retcode($raw);

            if ($stdout === '' && $stderr === null && $retcode === null) {
                return TacticalActionResult::noOutput();
            }

            return TacticalActionResult::ok($stdout, $retcode, $stderr);
        }

        $stdout = is_scalar($raw) ? (string) $raw : '';
        if ($stdout === '') {
            return TacticalActionResult::noOutput();
        }

        return TacticalActionResult::ok($stdout);
    }

    /** @param array<string, mixed> $payload */
    private function retcode(array $payload): ?int
    {
        foreach (['retcode', 'return_code', 'exit_code'] as $key) {
            if (array_key_exists($key, $payload) && is_numeric($payload[$key])) {
                return (int) $payload[$key];
            }
        }

        return null;
    }
}
