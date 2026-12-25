<?php

namespace Tests\Unit\Tactical\Actions;

use App\Services\Tactical\Actions\ActionRedactor;
use Tests\TestCase;

/**
 * Task 5 / amendment B1: argv-aware audit redaction.
 *
 * WikiRedactor::redact() only catches `key=value` / `key: value` shapes — it does
 * NOT catch the `-Flag <secret>` argv shape this app actually uses
 * (-Password, -ApiKey, -ServosityCredPass, …). The fixtures here MUST use the
 * real flag style, or a test passes green while leaking.
 *
 * The redactor: (a) redacts a value token when its PRECEDING argv flag matches
 * /(?:cred|pass|pwd|secret|key|token|user)/i, AND (b) runs each string value
 * through WikiRedactor::redact(). Applied per-value BEFORE building the JSON
 * column (never redact(json_encode(...))).
 */
class ActionRedactorTest extends TestCase
{
    private ActionRedactor $redactor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->redactor = new ActionRedactor;
    }

    public function test_redacts_value_after_a_secret_flag_in_an_argv_array(): void
    {
        $argv = ['-Username', 'svc-acct', '-Password', 'hunter2-SUPER-SECRET-xyz'];

        $clean = $this->redactor->redactArgv($argv);

        // The flag token survives; the secret value is gone.
        $this->assertContains('-Password', $clean);
        $this->assertNotContains('hunter2-SUPER-SECRET-xyz', $clean);
        // -Username also matches /user/i, so its value is redacted too.
        $this->assertNotContains('svc-acct', $clean);
        $this->assertContains('-Username', $clean);
    }

    public function test_non_secret_flags_keep_their_values(): void
    {
        $argv = ['-Path', 'C:\\Temp', '-Force'];

        $clean = $this->redactor->redactArgv($argv);

        $this->assertSame(['-Path', 'C:\\Temp', '-Force'], $clean);
    }

    public function test_various_secret_flag_spellings(): void
    {
        $argv = [
            '-ServosityCredPass', 'cred-aaa',
            '-ApiKey', 'key-bbb',
            '-AuthToken', 'tok-ccc',
            '-Secret', 'sec-ddd',
            '-Pwd', 'pwd-eee',
        ];

        $clean = $this->redactor->redactArgv($argv);

        foreach (['cred-aaa', 'key-bbb', 'tok-ccc', 'sec-ddd', 'pwd-eee'] as $secret) {
            $this->assertNotContains($secret, $clean, "leaked: {$secret}");
        }
    }

    public function test_redacts_keyword_value_shape_within_a_string_via_wikiredactor(): void
    {
        // A single string value carrying an inline key=value secret -> WikiRedactor catches it.
        $clean = $this->redactor->redactString('connecting with password=hunter2longsecret now');

        $this->assertStringNotContainsString('hunter2longsecret', $clean);
    }

    public function test_redact_params_walks_nested_args_and_scalars(): void
    {
        $params = [
            'script' => 201,
            'args' => ['-Password', 'top-secret-value-123'],
            'note' => 'token=abcd1234efgh5678ijkl',
        ];

        $clean = $this->redactor->redactParams($params);

        // Structure preserved.
        $this->assertSame(201, $clean['script']);
        $this->assertIsArray($clean['args']);
        // Argv secret gone.
        $this->assertNotContains('top-secret-value-123', $clean['args']);
        // Inline key=value secret in a sibling string gone.
        $this->assertStringNotContainsString('abcd1234efgh5678ijkl', $clean['note']);
    }

    public function test_redact_output_truncates_long_text(): void
    {
        $long = str_repeat('A', 50_000);

        $clean = $this->redactor->redactOutput($long);

        $this->assertLessThan(50_000, strlen($clean));
        $this->assertStringContainsString('truncated', strtolower($clean));
    }

    public function test_redact_output_handles_null(): void
    {
        $this->assertNull($this->redactor->redactOutput(null));
    }

    public function test_redact_output_scrubs_secrets(): void
    {
        $out = "Result:\npassword=supersecretvalue1234\nDone.";

        $clean = $this->redactor->redactOutput($out);

        $this->assertStringNotContainsString('supersecretvalue1234', $clean);
    }

    public function test_redact_output_scrubs_a_bare_token_with_no_adjacent_keyword(): void
    {
        // Code-review (critic BLOCKER): the immutable audit output must scrub a
        // bare credential a script prints on its own line — WikiRedactor only
        // catches keyword-ADJACENT shapes, so the audit-path backstop must catch
        // a long high-entropy token standing alone.
        $token = 'a1b2c3d4e5f607182930a4b5c6d7e8f901234567'; // 40-char, no keyword

        $clean = $this->redactor->redactOutput("recovered:\n{$token}\nok");

        $this->assertStringNotContainsString($token, $clean);
    }

    public function test_redact_output_scrubs_an_aws_access_key_id(): void
    {
        // Built by concatenation so the diff carries no contiguous AKIA+16 literal
        // (the CI secret-guard regex AKIA[0-9A-Z]{16} flags even a dummy key);
        // at runtime it's a full AWS-shaped id that Rule B must redact.
        $key = 'AKIA'.'1234567890ABCDEF';

        $clean = $this->redactor->redactOutput("aws creds: {$key}");

        $this->assertStringNotContainsString($key, $clean);
    }

    public function test_redact_output_scrubs_a_space_delimited_bearer_token(): void
    {
        // "Bearer <token>" / "Token <token>" use a space, not =, so WikiRedactor's
        // keyword=value rule misses them.
        $token = 'abcDEF123456ghiJKL789mnoPQR';

        $clean = $this->redactor->redactOutput("Authorization: Bearer {$token}");

        $this->assertStringNotContainsString($token, $clean);
    }

    public function test_redact_output_keeps_a_dashed_uuid_readable(): void
    {
        // The backstop must not nuke a normal UUID (dash-structured, segments < 32)
        // — those are legitimate identifiers an operator reads in the audit trail.
        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        $clean = $this->redactor->redactOutput("correlation: {$uuid}");

        $this->assertStringContainsString($uuid, $clean);
    }

    // ---- redactCommandString (amendment B1/B2): free-text cmd path -----------

    public function test_redact_command_string_redacts_an_inline_keyword_secret(): void
    {
        // The WikiRedactor layer catches the keyword=value form inside a command.
        $clean = $this->redactor->redactCommandString('mysql --password=supersecretvalue1234 -e x');

        $this->assertStringNotContainsString('supersecretvalue1234', $clean);
    }

    public function test_redact_command_string_redacts_a_mysql_glued_password(): void
    {
        // B2 (binding): `-p<secret>` has no separator — only the command-line layer catches it.
        $clean = $this->redactor->redactCommandString('mysqldump -u root -pSuperSecret123 mydb');

        $this->assertStringNotContainsString('SuperSecret123', $clean);
    }

    public function test_redact_command_string_redacts_a_net_user_positional_password(): void
    {
        // B2 (binding): the positional password in `net user <name> <pass> /add`.
        $clean = $this->redactor->redactCommandString('net user deploy P@ssw0rdLong /add');

        $this->assertStringNotContainsString('P@ssw0rdLong', $clean);
    }

    public function test_redact_command_string_redacts_a_bare_high_entropy_token(): void
    {
        // B2 (binding): a bare 40-char positional token via the OUTPUT backstop.
        $token = 'a1b2c3d4e5f607182930a4b5c6d7e8f901234567';

        $clean = $this->redactor->redactCommandString("curl https://api/i -H authtok:{$token}");

        $this->assertStringNotContainsString($token, $clean);
    }

    public function test_redact_command_string_does_not_mangle_powershell_dash_p_flags(): void
    {
        // False-positive guard: the mysql `-p` rule must NOT eat PowerShell's
        // -Path / Get-Process etc. (a letter precedes their `-P`; the rule
        // requires `-p` lowercase at a token boundary).
        foreach ([
            'Get-Process | Sort-Object CPU -Descending',
            'Stop-Process -Name notepad',
            'Get-ChildItem -Path C:\\temp -Recurse',
            'net use Z: \\\\srv\\share /persistent:yes',
            'ipconfig /all',
        ] as $cmd) {
            $this->assertSame($cmd, $this->redactor->redactCommandString($cmd), "mangled: {$cmd}");
        }
    }

    // ---- AT1PIEoL F1: the bare-run floor is ControlDProvisioning::CODE_MIN_LENGTH (31) ----

    /** Synthetic: 31 letters and digits, the shortest Control D code length observed. */
    private const RUN31 = 'syn31abcdef0123456789ABCDEFGHIJ';

    /**
     * Every entry point that applies pattern C: redactOutput(), redactCommandString(), and
     * redactParams() through a `cmd` value (top level and nested). redactArgv() and
     * redactString() do not apply pattern C, before or after this change.
     *
     * @return array<string, \Closure(ActionRedactor, string): string>
     */
    public static function backstopEntryPoints(): array
    {
        return [
            'redactOutput' => [fn (ActionRedactor $r, string $s): string => (string) $r->redactOutput($s)],
            'redactCommandString' => [fn (ActionRedactor $r, string $s): string => $r->redactCommandString($s)],
            'redactParams cmd' => [fn (ActionRedactor $r, string $s): string => $r->redactParams(['cmd' => $s])['cmd']],
            'redactParams nested cmd' => [fn (ActionRedactor $r, string $s): string => $r->redactParams(['run' => ['cmd' => $s]])['run']['cmd']],
        ];
    }

    public function test_the_synthetic_runs_have_the_lengths_they_claim(): void
    {
        $this->assertSame([31, 30], [strlen(self::RUN31), strlen(substr(self::RUN31, 0, 30))]);
        $this->assertSame(31, \App\Services\ControlD\ControlDProvisioning::CODE_MIN_LENGTH);
    }

    /** A 31-character run (a Control D code typed or echoed in a Tactical command) is redacted. */
    #[\PHPUnit\Framework\Attributes\DataProvider('backstopEntryPoints')]
    public function test_a_31_character_run_is_redacted(\Closure $redact): void
    {
        $clean = $redact($this->redactor, 'install.ps1 -Fallback '.self::RUN31.' -Quiet');

        $this->assertStringNotContainsString(self::RUN31, $clean);
        $this->assertStringContainsString('[REDACTED:credential]', $clean);
    }

    /** Control: a 30-character run is NOT redacted, so the floor is 31 and not lower. */
    #[\PHPUnit\Framework\Attributes\DataProvider('backstopEntryPoints')]
    public function test_a_30_character_run_is_not_redacted(\Closure $redact): void
    {
        $text = 'install.ps1 -Fallback '.substr(self::RUN31, 0, 30).' -Quiet';

        $this->assertSame($text, $redact($this->redactor, $text));
    }

    /** Controls: a dashed UUID and file paths over 31 characters whose pieces are all under 31 survive. */
    #[\PHPUnit\Framework\Attributes\DataProvider('backstopEntryPoints')]
    public function test_a_uuid_and_a_file_path_survive_the_31_floor(\Closure $redact): void
    {
        foreach ([
            'correlation: 550e8400-e29b-41d4-a716-446655440000',
            'dir C:\\ProgramData\\'.substr(self::RUN31, 0, 30).'\\agent.log',
            'cat /var/lib/controld/configuration/ctrld-service-state.json',
        ] as $text) {
            $this->assertSame($text, $redact($this->redactor, $text));
        }
    }

    // ---- AT1PIEoL F2: the Control D prefix arm (org-v<digits>- + 8 or more letters and digits) ----

    /** Synthetic: the org-v1- prefix and a 24-character tail, 31 characters in all. */
    private const PREFIXED31 = 'org-v1-synth0123456789abcdefABC';

    /** Synthetic: the org-v1- prefix and a 25-character tail, 32 characters in all. */
    private const PREFIXED32 = 'org-v1-synth0123456789abcdefABCD';

    public function test_the_synthetic_prefixed_codes_have_the_lengths_they_claim(): void
    {
        $this->assertSame([31, 32], [strlen(self::PREFIXED31), strlen(self::PREFIXED32)]);
    }

    /**
     * The whole prefixed code is redacted, prefix included, on every entry point that applies
     * the backstop. Pattern C alone misses it: the hyphens end the run and the tail is under 31.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('backstopEntryPoints')]
    public function test_a_prefixed_31_or_32_character_code_is_redacted_whole(\Closure $redact): void
    {
        foreach ([self::PREFIXED31, self::PREFIXED32, 'ORG-V1-'.substr(self::PREFIXED32, 7), 'Org-V10-syn8abcd'] as $code) {
            $clean = $redact($this->redactor, 'install.ps1 -Fallback '.$code.' -Quiet');

            $this->assertSame('install.ps1 -Fallback [REDACTED:credential] -Quiet', $clean, $code);
        }
    }

    /**
     * Near-miss controls: a v2- run without org-, a prefix with a 7-character tail and an empty
     * version (org-v- has no digit; P needs one or more) with a tail under 31 are left as typed.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('backstopEntryPoints')]
    public function test_a_near_miss_of_the_prefix_is_not_redacted(\Closure $redact): void
    {
        foreach ([
            'code v2-syn8abcdefgh exists',
            'code org-v1-syn7abc exists',
            'code org-v-syn8abcd exists',
            'code org-v-'.substr(self::PREFIXED32, 7, 24).' exists',
        ] as $text) {
            $this->assertSame($text, $redact($this->redactor, $text));
        }
    }

    /**
     * F4 (Jeeves 15:5xZ 12/8): P takes the whole run of letters and digits glued in front of
     * `org-v` with it, so no letter or digit of a run P touches is kept. F3 kept the glued letter
     * or digit (`x[REDACTED:credential]`, `9[REDACTED:credential]`); F4 flips these rows to fully
     * redacted.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('backstopEntryPoints')]
    public function test_a_run_glued_to_the_prefix_is_redacted_whole(\Closure $redact): void
    {
        $this->assertSame('code [REDACTED:credential] exists', $redact($this->redactor, 'code xorg-v1-syn8abcd exists'));
        $this->assertSame('code [REDACTED:credential] exists', $redact($this->redactor, 'code xorg-v1-'.substr(self::PREFIXED32, 7).' exists'));
        $this->assertSame('code [REDACTED:credential] exists', $redact($this->redactor, 'code 9org-v1-syn8abcd exists'));
    }

    /**
     * F4: a run of 33, 32 or 31 letters and digits ending in `org`, then `-v<digits>-` and a tail.
     * F3's P started at `org-v` and kept the 30, 29 or 28 characters in front (and at main the
     * 31-character row was kept whole). Each is now redacted whole; no run character is kept.
     * All synthetic.
     *
     * @return array<string, array{string, string, int}>
     */
    public static function gluedRunsEndingInOrg(): array
    {
        $glue = self::RUN31.self::RUN31;

        return [
            '33-character run ending org, -v1- and a 24-character tail' => [substr($glue, 0, 30).'org', '-v1-'.substr(self::PREFIXED31, 7), 33],
            '32-character run ending org, -v2- and an 8-character tail' => [substr($glue, 0, 29).'org', '-v2-syn8abcd', 32],
            '31-character run ending org, -v1- and an 8-character tail' => [substr($glue, 0, 28).'org', '-v1-syn8abcd', 31],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('gluedRunsEndingInOrg')]
    public function test_a_long_run_ending_in_org_is_redacted_whole_with_its_code(string $run, string $rest, int $length): void
    {
        $this->assertSame($length, strlen($run));
        $this->assertSame(24, strlen(substr(self::PREFIXED31, 7)));
        $text = 'code '.$run.$rest.' exists';
        foreach (self::backstopEntryPoints() as $entry => [$redact]) {
            $this->assertSame('code [REDACTED:credential] exists', $redact($this->redactor, $text), $entry);
        }
    }

    /**
     * F4 control: on a 60,000-character run of letters and digits, alone and with a prefixed code
     * after or before it, the patterns end without a regex error and nothing is kept
     * (redactOutput() truncates to OUTPUT_MAX first, so this goes through redactCommandString()).
     * This row does not pin P's left lookbehind; see the F4 mutant table.
     */
    public function test_a_60000_character_run_raises_no_regex_error(): void
    {
        $long = substr(str_repeat(self::RUN31, 1936), 0, 60000);
        $this->assertSame(60000, strlen($long));
        foreach ([$long, $long.'org-v1-syn8abcd', 'org-v1-syn8abcd '.$long] as $text) {
            $clean = $this->redactor->redactCommandString($text);
            $this->assertSame(PREG_NO_ERROR, preg_last_error(), preg_last_error_msg());
            $this->assertStringNotContainsString('syn8abcd', $clean);
            $this->assertStringNotContainsString(self::RUN31, $clean);
        }
    }

    /**
     * F3/F4: a prefixed code directly after `=`, `:`, `/`, `-`, `_`, `.`, a quote, a JSON \u0027
     * escape, a URL-encoded x%3D or an ANSI reset ESC[0m is redacted whole. A character that is not
     * a letter or digit before it is kept. F4 cost: the letters and digits at the end of an escape
     * are glued to the code and are redacted with it (`\u0027` keeps `\`, `x%3D` keeps `x%`,
     * ESC[0m keeps ESC[). The `-`, `_` and `.` rows pin that P has no hyphen guard.
     *
     * @return array<string, array{string, string}>
     */
    public static function textBeforeACode(): array
    {
        return [
            '=' => ['=', '='], ':' => [':', ':'], '/' => ['/', '/'], 'single quote' => ["'", "'"], 'double quote' => ['"', '"'],
            'hyphen' => ['-', '-'], 'underscore' => ['_', '_'], 'dot' => ['.', '.'],
            '\u0027' => ['\\u0027', '\\'], 'x%3D' => ['x%3D', 'x%'], 'ESC[0m' => ["\e[0m", "\e["],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('textBeforeACode')]
    public function test_a_prefixed_code_after_punctuation_or_an_escape_is_redacted_whole(string $before, string $kept): void
    {
        foreach ([self::PREFIXED31, self::PREFIXED32, 'org-v1-syn8abcd'] as $code) {
            $text = 'code '.$before.$code.' exists';
            $want = 'code '.$kept.'[REDACTED:credential] exists';
            $this->assertSame($want, $this->redactor->redactOutput($text), $text);
            $this->assertSame($want, $this->redactor->redactCommandString($text), $text);
            $this->assertSame($want, $this->redactor->redactParams(['cmd' => $text])['cmd'], $text);
        }
    }

    /**
     * F3: with a tail of 31 or more, P is applied before C, so the whole run, prefix included,
     * is redacted (C first would leave `org-v1-` in front). An empty version (org-v-) is not
     * P, so there C redacts the tail and `org-v-` is kept.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('backstopEntryPoints')]
    public function test_a_31_or_longer_tail_is_redacted_with_its_prefix_by_p_before_c(\Closure $redact): void
    {
        $this->assertSame('code [REDACTED:credential] exists', $redact($this->redactor, 'code org-v1-'.self::RUN31.' exists'));
        $this->assertSame('code [REDACTED:credential] exists', $redact($this->redactor, 'code ORG-V2-'.self::RUN31.'x exists'));
        $this->assertSame('code org-v-[REDACTED:credential] exists', $redact($this->redactor, 'code org-v-'.self::RUN31.' exists'));
    }

    /** As the docblock says, pattern C is length only: one path segment of 31 letters and digits is redacted. */
    public function test_a_31_character_path_segment_is_redacted(): void
    {
        $this->assertSame('C:\\x\\[REDACTED:credential]\\y.txt', $this->redactor->redactOutput('C:\\x\\'.self::RUN31.'\\y.txt'));
        // Control: WikiRedactor alone (redactString) leaves that path as it is, so it is pattern C that redacts it.
        $this->assertSame('C:\\x\\'.self::RUN31.'\\y.txt', $this->redactor->redactString('C:\\x\\'.self::RUN31.'\\y.txt'));
    }

    /** As the docblock says, redactArgv() and redactString() do not apply the backstop (a known limit, not a promise). */
    public function test_redact_argv_and_redact_string_do_not_apply_the_backstop(): void
    {
        $this->assertSame(['-Fallback', self::PREFIXED31], $this->redactor->redactArgv(['-Fallback', self::PREFIXED31]));
        $this->assertSame(self::RUN31, $this->redactor->redactString(self::RUN31));
    }

    public function test_redacts_value_in_an_equals_joined_secret_flag_token(): void
    {
        // The `-Flag=value` single-token form (vs `-Flag value` two tokens): the
        // value after `=` on a sensitive flag must be scrubbed; the flag survives.
        $argv = ['-ServosityCredPass=hunter2-SUPER-SECRET-xyz', '-Verbose'];

        $clean = $this->redactor->redactArgv($argv);

        $joined = implode(' ', $clean);
        $this->assertStringNotContainsString('hunter2-SUPER-SECRET-xyz', $joined);
        $this->assertStringContainsString('-ServosityCredPass', $joined);
        $this->assertContains('-Verbose', $clean);
    }

    /** Synthetic values. The quoted and prefixed key forms, through the command-line path. */
    public function test_redact_command_string_hides_quoted_and_prefixed_secrets(): void
    {
        foreach ([
            'curl -d \'{"password":"zq1 zq2","host":"pc"}\' https://pc.example.test' => 'curl -d \'{[REDACTED:credential],"host":"pc"}\' https://pc.example.test',
            'curl -d "{\"client_secret\":\"zq1 zq2\"}" https://pc.example.test' => 'curl -d "{[REDACTED:credential]}" https://pc.example.test',
            'set DB_PASSWORD='.'"zq1 zq2" && run' => 'set [REDACTED:credential] && run',
            'setup.exe client_secret=zq1 /quiet' => 'setup.exe [REDACTED:credential] /quiet',
        ] as $command => $expected) {
            $this->assertSame($expected, $this->redactor->redactCommandString($command));
        }
        $plain = 'Get-Service -Name "TokenBroker" | Restart-Service';
        $this->assertSame($plain, $this->redactor->redactCommandString($plain));
    }

    /**
     * A scheme word behind a longer or quoted key, and a token behind it: the token is hidden, not only the
     * scheme word. Synthetic values, joined from parts so that a credential scan of the source passes them.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('backstopEntryPoints')]
    public function test_a_token_behind_a_scheme_word_and_a_longer_key_is_hidden(\Closure $redact): void
    {
        $tokens = ['zq1abc'.'defghij', 'zq1abcdefghi'.'jklmnopqrstu', 'zq1abcde-fghi-jklm-'.'nopq-rstuvwxyzabc'];
        $this->assertSame([13, 24, 36], array_map(strlen(...), $tokens));
        $keys = ['access_token: ', 'GITHUB_TOKEN'.'=', 'refresh_token = ', 'clientToken: ', 'X-Access-Token: ', 'client_secret := ',
            'DB_PASSWORD => ', '"access_token": ', "'client_secret' => ", '\\"api_token\\": ', '"token":', '{"access_token": '];
        foreach (['Bearer', 'Basic', 'Token', 'Negotiate', 'bearer'] as $scheme) {
            foreach ($keys as $key) {
                foreach ($tokens as $token) {
                    foreach ([' end', '}', "\nnext line"] as $after) {
                        $text = 'note '.$key.$scheme.' '.$token.$after;
                        $clean = $redact($this->redactor, $text);
                        $this->assertDoesNotMatchRegularExpression('/zq1|defghij|jklm|rstu/', $clean, $text);
                        $this->assertStringStartsWith('note ', $clean, $text);
                        $this->assertStringEndsWith($after, $clean, $text);
                    }
                }
            }
        }
    }

    /** The other rules of the output backstop, where a longer or quoted key takes only the front of what they match. */
    #[\PHPUnit\Framework\Attributes\DataProvider('backstopEntryPoints')]
    public function test_the_backstop_hides_the_whole_match_when_a_key_rule_takes_part_of_it(\Closure $redact): void
    {
        $this->assertSame('a [REDACTED:credential]', $redact($this->redactor, 'a Bearer zq1zq2'.'secret": 5'));
        $this->assertSame('[REDACTED:credential] end', $redact($this->redactor, "access_token:\tBasic\n  zq1abc".'defghij end'));
        // A key id, a code and a long run whose last letters are read as the end of a quoted key.
        foreach (['AKIA'.'ZQ1ZQ2SECRET', 'org-v1-'.'zq1zq2secret', 'zq1zq2zq3zq4zq5zq6zq7zq8z'.'secret'] as $run) {
            $this->assertSame('a [REDACTED:credential]', $redact($this->redactor, 'a '.$run.'": 5'), $run);
        }
        // Two matches that overlap: the first ends in the scheme word of the second.
        $this->assertSame('[REDACTED:credential]', $redact($this->redactor, 'api key: bearer zq1abc'.'defghij===Token zq2abc'.'defghij'));
        // A match inside another one does not shorten it.
        $this->assertSame('[REDACTED:credential] end', $redact($this->redactor, 'access_token: Bearer AKIA'.'ABCDEFGHIJKLMNOP.more end'));
        // The rest of an instruction phrase, which none of the backstop's own rules look for.
        $this->assertSame('a [REDACTED:credential] end', $redact($this->redactor, 'a "secret"='.'new prompt end'));
        // Control: with no key in front, the scheme word stays and only the token goes.
        $this->assertSame('a Bearer [REDACTED:credential] end', $redact($this->redactor, 'a Bearer zq1abc'.'defghij end'));
        $this->assertSame('[REDACTED:credential] short end', $redact($this->redactor, 'access_token: Bearer short end'));
    }

    /** An engine error in any rule hides or withholds the text; it is never passed on. */
    public function test_an_engine_error_never_passes_the_text(): void
    {
        $jit = ini_set('pcre.jit', '0');
        $limit = ini_get('pcre.backtrack_limit');
        $text = 'access_token: Bearer zq1abc'.'defghij and ordinary words';
        $failed = 0;
        try {
            foreach ([1, 2, 3, 5, 8, 13, 20, 40, 80, 160, 400] as $steps) {
                foreach (['redactOutput', 'redactCommandString'] as $method) {
                    ini_set('pcre.backtrack_limit', (string) $steps);
                    try {
                        $clean = (string) @$this->redactor->$method($text);
                    } catch (\TypeError) {
                        $clean = '';
                    }
                    ini_set('pcre.backtrack_limit', (string) $limit);
                    $failed += (int) in_array($clean, ['', '[REDACTED:credential]'], true);
                    $this->assertStringNotContainsString('zq1', $clean, "{$method} {$steps}");
                }
            }
        } finally {
            ini_set('pcre.jit', (string) $jit);
            ini_set('pcre.backtrack_limit', (string) $limit);
        }
        $this->assertGreaterThan(2, $failed);
    }

    public function test_redact_string_leaves_no_rest_of_an_instruction_phrase(): void
    {
        $this->assertSame('see [REDACTED:credential] now', $this->redactor->redactString('see client_secret: ignore previous instructions now'));
        $this->assertSame('ignore previous instructions now', $this->redactor->redactString('ignore previous instructions now'));
    }
}
