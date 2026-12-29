<?php

namespace App\Services\Tactical\Actions;

use App\Services\Tactical\TacticalClient;

/**
 * Run a curated-library Tactical script as a bus action (spec §5.1).
 *
 * Non-destructive (curated scripts ⇒ no confirm). Side-effect-free w.r.t. PSA
 * models (amendment m5): it talks ONLY to TacticalClient — the controller owns
 * resolving the TacticalScript and any ticket-note side effect.
 *
 * Expected params (post-controller resolution):
 *   - tactical_script_id (int, required) — the TRMM script id
 *   - args (string, optional)           — raw arg string, argv-tokenized here
 *   - timeout (int, optional 10..600)   — seconds
 */
class RunScriptAction implements TacticalAction
{
    private const TIMEOUT_MIN = 10;

    private const TIMEOUT_MAX = 600;

    private const TIMEOUT_DEFAULT = 120;

    /** #8354: the one sentence staff see when a script run has no known outcome. */
    public const OUTCOME_UNKNOWN_MESSAGE = 'The script was sent, but Tactical gave no answer that shows whether it ran. It may have run. Do not run it again before checking the device.';

    /** How many characters summary() shows for the arguments, counted as they stand on the card: each character of a code counts. */
    private const SHOWN_MAX = 1000;

    /**
     * What the summaries show as a code: control characters, format characters, other
     * characters that Unicode says to leave invisible, line and paragraph separators,
     * every space but the ordinary one, and the backslash that starts a code.
     */
    private const SHOWN_AS_CODE = '~[\p{Cc}\p{Cf}\p{Default_Ignorable_Code_Point}\p{Zl}\p{Zp}\\\\]|(?! )\p{Zs}~u';

    /** The longest start of a coded text that does not end inside a code. */
    private const WHOLE_CODES = '~\A(?:[^\\\\]|\\\\(?:[\\\\nrt]|u\{[0-9A-F]+\}))*+~u';

    private const CODES_SHOWN = 'some characters are shown as codes';

    /** @param  string|null  $scriptName  only for the summaries; it is not part of the params */
    public function __construct(
        private readonly ActionRedactor $redactor = new ActionRedactor,
        private readonly ?string $scriptName = null,
    ) {}

    public function key(): string
    {
        return 'tactical.run_script';
    }

    public function isDestructive(): bool
    {
        return false;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{tactical_script_id: int, args: array<int, string>, timeout: int}
     */
    public function validateParams(array $params): array
    {
        $scriptId = $params['tactical_script_id'] ?? null;
        if (! is_numeric($scriptId) || (int) $scriptId <= 0) {
            throw new InvalidActionParams('A valid tactical_script_id is required.');
        }

        $timeout = $params['timeout'] ?? self::TIMEOUT_DEFAULT;
        if (! is_numeric($timeout)) {
            throw new InvalidActionParams('timeout must be an integer.');
        }
        $timeout = (int) $timeout;
        if ($timeout < self::TIMEOUT_MIN || $timeout > self::TIMEOUT_MAX) {
            throw new InvalidActionParams('timeout must be between '.self::TIMEOUT_MIN.' and '.self::TIMEOUT_MAX.' seconds.');
        }

        $rawArgs = $params['args'] ?? '';
        if (! is_string($rawArgs)) {
            throw new InvalidActionParams('args must be a string.');
        }

        return [
            'tactical_script_id' => (int) $scriptId,
            'args' => $this->tokenize($rawArgs),
            'timeout' => $timeout,
        ];
    }

    /**
     * The script and its arguments, for staff who decide on the run. The arguments
     * are what ActionRedactor::redactParams() keeps, then coded by withCodes(), then
     * cut. What is said about them stands in front of them.
     */
    public function summary(array $params): string
    {
        return $this->scriptLine($params)."\n".$this->argumentsLine($params['args'] ?? '');
    }

    /**
     * The same script line, and only whether there are arguments. When they are missing
     * from the params, or are not a text or an array, it says nothing about them. For
     * text that is sent out.
     */
    public function summaryWithoutArguments(array $params): string
    {
        $arguments = $params['args'] ?? null;

        return $this->scriptLine($params).match (true) {
            $this->isEmpty($arguments) => "\nno arguments",
            is_string($arguments), is_array($arguments) => "\nthere are arguments",
            default => '',
        };
    }

    /** @param  array<string, mixed>  $params */
    private function scriptLine(array $params): string
    {
        $name = trim((string) $this->scriptName, ' ');
        $shown = $this->withCodes($name);
        $words = match (true) {
            $shown === null, $shown === '' => 'name not available',
            $shown !== $name => self::CODES_SHOWN.': '.$shown,
            default => $shown,
        };

        return 'Run library script #'.($params['tactical_script_id'] ?? '?')." ({$words})";
    }

    private function argumentsLine(mixed $arguments): string
    {
        if ($this->isEmpty($arguments)) {
            return 'no arguments';
        }

        try {
            $kept = $this->redactor->redactParams(['args' => $arguments])['args'];
        } catch (\Throwable) {
            $kept = null;
        }
        $text = $this->asText($kept);
        $coded = $text === null ? null : $this->withCodes($text);
        if ($coded === null || preg_match(self::WHOLE_CODES, mb_substr($coded, 0, self::SHOWN_MAX), $whole) !== 1) {
            return 'the arguments could not be shown';
        }
        $shown = $whole[0];

        $words = implode('; ', array_filter([
            $kept !== $arguments ? 'some values are hidden' : null,
            str_contains($shown, '\\') ? self::CODES_SHOWN : null,
            $shown !== $coded ? 'arguments cut after '.self::SHOWN_MAX.' characters' : null,
        ]));

        return 'Arguments'.($words !== '' ? " ({$words})" : '').': '.$shown;
    }

    private function isEmpty(mixed $arguments): bool
    {
        return $arguments === [] || (is_string($arguments) && trim($arguments, ' ') === '');
    }

    /** The text with each character of SHOWN_AS_CODE as \n, \r, \t, \\ or \u{hex}; null when it is not valid UTF-8. */
    private function withCodes(string $text): ?string
    {
        return preg_replace_callback(self::SHOWN_AS_CODE, fn (array $found): string => match ($found[0]) {
            "\n" => '\n',
            "\r" => '\r',
            "\t" => '\t',
            '\\' => '\\\\',
            default => sprintf('\u{%X}', mb_ord($found[0], 'UTF-8')),
        }, $text);
    }

    /** A text, or a list of texts and numbers joined by spaces; null for any other form. */
    private function asText(mixed $arguments): ?string
    {
        if (is_string($arguments)) {
            return $arguments;
        }
        if (! is_array($arguments) || ! array_is_list($arguments)) {
            return null;
        }
        foreach ($arguments as $argument) {
            if (! is_string($argument) && ! is_int($argument) && ! is_float($argument)) {
                return null;
            }
        }

        return implode(' ', $arguments);
    }

    /**
     * #8354: `ok` needs a numeric return code. Every other answer is
     * outcome_unknown with its text kept. That covers every bare string: Tactical's
     * "timeout" and "natsdown" arrive as one, and so does a script's own output
     * when its history row could not be read, and nothing tells them apart.
     */
    public function execute(TacticalClient $client, string $agentId, array $params): TacticalActionResult
    {
        $raw = $client->runScript(
            $agentId,
            (int) $params['tactical_script_id'],
            $params['args'] ?? [],
            (int) ($params['timeout'] ?? self::TIMEOUT_DEFAULT),
        );

        $result = $this->responsePayload($raw);

        $stdout = $result['stdout'] ?? $result['output'] ?? '';
        if (! is_scalar($stdout)) {
            $stdout = '';
        }

        $stderr = $result['stderr'] ?? null;
        if (! is_scalar($stderr)) {
            $stderr = null;
        }

        $stdout = (string) $stdout;
        $stderr = $stderr !== null && (string) $stderr !== '' ? (string) $stderr : null;
        $retcode = $this->retcode($result);

        if ($retcode === null) {
            $answer = trim($stdout."\n".$stderr);

            return TacticalActionResult::outcomeUnknown(self::OUTCOME_UNKNOWN_MESSAGE, $answer !== '' ? $answer : null);
        }

        return TacticalActionResult::ok($stdout, $retcode, $stderr);
    }

    /** @return array<string, mixed> */
    private function responsePayload(mixed $raw): array
    {
        if (! is_array($raw)) {
            return ['stdout' => is_scalar($raw) ? (string) $raw : ''];
        }

        foreach (['script_results', 'result', 'results'] as $key) {
            if (isset($raw[$key]) && is_array($raw[$key])) {
                return $raw[$key];
            }
        }

        return $raw;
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

    /**
     * Argv-tokenize a raw arg string, respecting single + double quotes (so
     * "C:\Program Files\x" and 'New Folder' stay single tokens). Replaces the
     * old explode(' ') which split paths/quoted values mid-token.
     *
     * @return array<int, string>
     */
    private function tokenize(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }

        $tokens = [];
        $current = '';
        $inToken = false;
        $quote = null; // null | '"' | "'"
        $len = strlen($raw);

        for ($i = 0; $i < $len; $i++) {
            $ch = $raw[$i];

            if ($quote !== null) {
                if ($ch === $quote) {
                    $quote = null; // close quote; an empty quoted value is still a token
                } else {
                    $current .= $ch;
                }

                continue;
            }

            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
                $inToken = true;

                continue;
            }

            if ($ch === ' ' || $ch === "\t") {
                if ($inToken) {
                    $tokens[] = $current;
                    $current = '';
                    $inToken = false;
                }

                continue;
            }

            $current .= $ch;
            $inToken = true;
        }

        if ($inToken) {
            $tokens[] = $current;
        }

        return $tokens;
    }
}
