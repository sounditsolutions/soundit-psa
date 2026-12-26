<?php

namespace Tests\Unit\Tactical\Actions;

use App\Services\Tactical\Actions\ActionRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/** ActionRedactor::redactArgumentList(), used for a script's argument list. All values are made up. */
class ScriptArgumentListRedactionTest extends TestCase
{
    private const MARK = '[REDACTED:credential]';

    /** @return array<string, array{array<int, mixed>, array<int, mixed>}> */
    public static function lists(): array
    {
        $m = self::MARK;

        return [
            'two arguments' => [['-Password', 'Synthetic1x', 'install'], ['-Password', $m, 'install']],
            'two arguments, dashes in the flag' => [['--api-key', 'Synthetic1x'], ['--api-key', $m]],
            'two arguments, slash' => [['/password', 'Synthetic1x'], ['/password', $m]],
            'two flags in a row' => [['-UserPrompt', '-Password', 'Synthetic1x', 'install'], ['-UserPrompt', $m, $m, 'install']],
            'a number' => [['-Password', 12345678, 5], ['-Password', $m, 5]],
            'a list inside the list' => [[['-UserPrompt', '-Password', 'Synthetic1x']], [['-UserPrompt', $m, $m]]],
            'an object inside the list' => [[['text' => 'password=Synthetic1x', 'n' => 5]], [['text' => $m, 'n' => 5]]],
            'one text, space' => [['--api-key Synthetic1x'], ["--api-key {$m}"]],
            'one text, slash' => [['/api-key Synthetic1x'], ["/api-key {$m}"]],
            'one text, two spaces' => [['-Cred  Synthetic1x'], ["-Cred  {$m}"]],
            'one text, equals further on' => [['-Mode=install -ServosityCredPass=Synthetic1x'], ["-Mode=install -ServosityCredPass={$m}"]],
            'one text, more than one word' => [['-Password Synthetic1x Synthetic2x'], ["-Password {$m}"]],
            'one text, flag further on' => [['-Mode install -Password Synthetic1x'], ["-Mode install -Password {$m}"]],
            'one text, flag in quotes' => [['-Mode "-Password" Synthetic1x'], ["-Mode \"-Password\" {$m}"]],
            'one text, quoted flag and value' => [['-ArgumentList "--api-key Synthetic1x"'], ["-ArgumentList \"--api-key {$m}"]],
            'one text, colon' => [['-Password:Synthetic1x'], ["-{$m}"]],
            'one text, colon and space' => [['-Password: Synthetic1x'], ["-{$m}"]],
            'one text, slash and colon' => [['/password:Synthetic1x'], ["/{$m}"]],
            'one text, colon, a flag only this rule knows' => [['-ServosityCred:Synthetic1x'], ["-ServosityCred:{$m}"]],
            'one text, equals' => [['-ServosityCredPass=Synthetic1x', 'install'], ["-ServosityCredPass={$m}", 'install']],
            'one text, sensitive word after a colon' => [['-x:key=Synthetic1x'], ["-x:key={$m}"]],
            'one text, slash, sensitive word after a colon' => [['/x:key=Synthetic1x'], ["/x:key={$m}"]],
            'one text, slash, sensitive word further on' => [['/i agent.msi ACCT_KEY=Synthetic1x'], ["/i agent.msi ACCT_KEY={$m}"]],
            'one text, secret in front of the flag' => [['password=Synthetic1x -Password Synthetic2x'], [$m]],
            'flag at the end of a text' => [['install -Password', 'Synthetic1x'], ['install -Password', $m]],
            'flag and a space at the end of a text' => [['-Password ', 'Synthetic1x'], ['-Password ', $m]],
            'flag and an equals sign at the end' => [['-Password=', 'Synthetic1x'], ['-Password=', $m]],
            'one text, flag and value joined by a comma' => [['install -Password,Synthetic1x', 'install'], ["install -Password,{$m}", 'install']],
            'one text, a PowerShell list' => [["install '-a','-Password','Synthetic1x'", 'install'], ["install '-a','-Password',{$m}", 'install']],
            'one text, a list in brackets' => [["@('-Password','Synthetic1x')", 'install'], ["@('-Password',{$m}", 'install']],
            'one text, value in quotes joined to the flag' => [['-Password"Synthetic1x"'], ["-Password\"{$m}"]],
            'one text, another mark behind the flag' => [['-Password|Synthetic1x'], ["-Password{$m}"]],
            'one text, no-break space' => [["-Password\u{A0}Synthetic1x"], ["-Password{$m}"]],
            'one text, tab' => [["-Password\tSynthetic1x"], ["-Password\t{$m}"]],
            'one text, line break in front of the flag' => [["install\n/password Synthetic1x"], ["install\n/password {$m}"]],
            'one text, tab in front of a slash flag' => [["install\t/password Synthetic1x"], ["install\t/password {$m}"]],
            'one text, no-break space in front of a dash flag' => [["install\u{A0}-Password Synthetic1x"], ["install\u{A0}-Password {$m}"]],
            'one text, flag in single quotes' => [["-Mode '-Password' Synthetic1x"], ["-Mode '-Password' {$m}"]],
            'one text, slash flag in single quotes' => [["-Mode '/password' Synthetic1x"], ["-Mode '/password' {$m}"]],
            'one text, flag behind an equals sign' => [['--extra-args=--password Synthetic1x'], ["--extra-args=--password {$m}"]],
            'one text, flag behind a bracket' => [['(-Password Synthetic1x)'], ["(-Password {$m}"]],
            'one text, value of marks only' => [['install -Password ;|', 'Synthetic1x'], ["install -Password {$m}", $m]],
            'one text, value starts with a letter outside ASCII' => [["-Password \u{E9}Synthetic1x"], ["-Password {$m}"]],
            'last flag at the end, an earlier one has a value' => [['install -User admin -Password', 'Synthetic1x', 'install'], ["install -User {$m}", $m, 'install']],
            'last flag at the end, an earlier one with equals' => [['-User=admin -Password', 'Synthetic1x'], ["-User={$m}", $m]],
            'last flag has a value, the next argument shows' => [['install -User admin -Password Synthetic1x', 'install'], ["install -User {$m}", 'install']],
            'flag in a closed list at the end' => [["install @('-Password')", 'Synthetic1x'], ["install @('-Password'{$m}", $m]],
            'flag, equals sign and a space at the end' => [['-Password= ', 'Synthetic1x'], ["-{$m}", $m]],
            'flag, equals sign and a tab' => [["-Password=\t", 'Synthetic1x'], ["-{$m}", $m]],
            'a template reference behind a flag' => [['-Password', '{{client.word}}', 'install'], ['-Password', $m, 'install']],
            'one text, a template reference behind a flag' => [['install -Password {{client.word}}', 'install'], ["install -Password {$m}", 'install']],
            'one text, a dot in the flag in front of the word' => [['-app.password Synthetic1x'], ["-app.password {$m}"]],
            'one text, a slash in the flag in front of the word' => [['-app/password Synthetic1x'], ["-app/password {$m}"]],
            'one text, a backslash in the flag in front of the word' => [['-app\\password Synthetic1x'], ["-app\\password {$m}"]],
            'one text, a value without an ASCII letter or digit' => [["-Password \u{E9}\u{E9}", 'install'], ["-Password {$m}", $m]],
            'a list behind a flag' => [['-Password', ['Synthetic1x'], 'install'], ['-Password', $m, 'install']],
            'an object behind a flag' => [['-Password', ['v' => 'Synthetic1x'], 'install'], ['-Password', $m, 'install']],
            'true, null and a fraction behind a flag' => [['-Password', true, '-Password', null, '-Password', 1.5], ['-Password', $m, '-Password', $m, '-Password', $m]],
            'one text, marks behind an equals sign in the value' => [['-Password ab=;', 'install'], ["-Password {$m}", $m]],
            'one text, slash flag in double quotes' => [['-Mode "/password" Synthetic1x'], ["-Mode \"/password\" {$m}"]],
            'one text, a dash behind the word in the flag' => [['-Password-Value Synthetic1x'], ["-Password-Value {$m}"]],
            'one text, a known word behind another flag and a mark is not a flag' => [['install -a,key Synthetic1x'], ['install -a,key Synthetic1x']],
            'value of digits, the next argument shows' => [['install -Password 12345', 'install'], ["install -Password {$m}", 'install']],
            'value of small letters, the next argument shows' => [['install -Password abc', 'install'], ["install -Password {$m}", 'install']],
            'value of capital letters, the next argument shows' => [['install -Password ABC', 'install'], ["install -Password {$m}", 'install']],
            'one text, tab in front of a dash flag' => [["install\t-Password Synthetic1x"], ["install\t-Password {$m}"]],
            'one text, line break in front of a dash flag' => [["install\n-Password Synthetic1x"], ["install\n-Password {$m}"]],
            'one text, carriage return in front of a dash flag' => [["install\r-Password Synthetic1x"], ["install\r-Password {$m}"]],
            'one text, pwd' => [['install -pwd Synthetic1x'], ["install -pwd {$m}"]],
            'one text, secret' => [['install -Secret Synthetic1x'], ["install -Secret {$m}"]],
            'one text, token and a space' => [['install --token Synthetic1x'], ["install --token {$m}"]],
            'one text, hidden whole by a second pass' => [['https://'.str_repeat('QUJDREVG', 6).'==@host.example/path'], [$m]],
            'one text, a flag behind what a second pass hides' => [['https://'.str_repeat('QUJDREVG', 6).'==@host.example/path -Password Synthetic1x'], [$m]],
            'one text, a long flag name in front of an equals sign' => [['-key'.str_repeat('QUJDREVG', 4).'=Synthetic1x'], ["-{$m}"]],
            'one text, an equals sign inside an address with a password' => [['-https://user:Synthetic1x=Synthetic2x@host.example/key'], ["-{$m}"]],
            'slash, sensitive word after a colon, only a mark behind the equals sign' => [['/x:key=;', 'Synthetic1x'], ["/x:key={$m}", $m]],
            'one text, flag further on, equals sign and a space at the end' => [['install -Cred= ', 'Synthetic1x'], ["install -Cred={$m}", $m]],
            'Control D code, two arguments' => [['-ControlDOrgCode', 'org-v1-Ab3dEf6hJk9mNp2q', 'install'], ['-ControlDOrgCode', $m, 'install']],
            'Control D code, one text' => [['install -ControlDOrgCode org-v1-Ab3dEf6hJk9mNp2q'], ["install -ControlDOrgCode {$m}"]],
            'org code with a dash or an underscore' => [['--org-code', 'Synthetic1x', '--org_code', 'Synthetic2x'], ['--org-code', $m, '--org_code', $m]],
            'short flags, two arguments' => [['-p', 'Synthetic1x', '/p', 'Synthetic2x', '-pw', 'Synthetic3x', '--p', 'Synthetic4x'], ['-p', $m, '/p', $m, '-pw', $m, '--p', $m]],
            'short flag, one text' => [['/p:Synthetic1x', 'install /pw Synthetic2x', '-P=Synthetic3x', '"-p" Synthetic4x'], ["/p:{$m}", "install /pw {$m}", "-P={$m}", "\"-p\" {$m}"]],
            'short flag, a slash behind a quote, one text' => [['install "/p" Synthetic1x', "@('/pw','Synthetic2x')"], ["install \"/p\" {$m}", "@('/pw',{$m}"]],
            'short flag and a comma, one text' => [['-p,Synthetic1x', 'install'], ["-p,{$m}", 'install']],
            'short dash flag behind a mark, one text' => [['(-p Synthetic1x)', 'x=-p Synthetic2x', 'a,--pw Synthetic3x', 'a|-P Synthetic4x'], ["(-p {$m}", "x=-p {$m}", "a,--pw {$m}", "a|-P {$m}"]],
            'short slash flag behind a tab or a line break, one text' => [["install\t/p Synthetic1x", "install\n/pw Synthetic2x"], ["install\t/p {$m}", "install\n/pw {$m}"]],
            'flag last' => [['-Mode', 'install', '-Password'], ['-Mode', 'install', '-Password']],
            'nothing' => [[], []],
        ];
    }

    /**
     * @param  array<int, mixed>  $arguments
     * @param  array<int, mixed>  $expected
     */
    #[DataProvider('lists')]
    public function test_a_list_is_redacted(array $arguments, array $expected): void
    {
        $this->assertSame($expected, (new ActionRedactor)->redactArgumentList($arguments));
    }

    public function test_any_ascii_mark_that_a_flag_name_cannot_have_ends_the_name_and_can_stand_in_front_of_a_dash(): void
    {
        $marks = array_filter(array_map(chr(...), range(33, 126)), fn (string $mark): bool => preg_match('~[\w./\\\\-]~', $mark) !== 1);
        $this->assertCount(27, $marks);

        foreach ($marks as $mark) {
            [$behind] = (new ActionRedactor)->redactArgumentList(["-Password{$mark}Synthetic1x"]);
            [$inFront] = (new ActionRedactor)->redactArgumentList(["install{$mark}-Password Synthetic1x"]);
            $this->assertStringNotContainsString('Synthetic1x', $behind, "{$mark} behind the flag");
            $this->assertSame("install{$mark}-Password ".self::MARK, $inFront, "{$mark} in front of the flag");
        }
    }

    public function test_the_next_argument_is_hidden_behind_a_value_that_is_any_single_ascii_mark(): void
    {
        $marks = array_filter(array_map(chr(...), range(33, 126)), fn (string $mark): bool => ! ctype_alnum($mark));
        $this->assertCount(32, $marks);

        foreach ($marks as $mark) {
            [, $next] = (new ActionRedactor)->redactArgumentList(["install -Password {$mark}", 'Synthetic1x']);
            $this->assertSame(self::MARK, $next, "behind {$mark}");
        }
    }

    public function test_ordinary_arguments_still_show(): void
    {
        $arguments = ['-Mode', 'install', '--path C:\Program Files', 'C:\keys\list.txt', 'monkey business', 'log-key file', 'log-file key name=5', 'open https://token.example.test/key install', 'log--key file', 'log.-key file', 'log/-key file', 'log\\-key file', '-ExitCode 5', '-ExitCode', '5', '-ProductCode=5', '-Port 8080', '/path 5', '/home/p file', 'log-p file', '-p.x file', '-Timeout=30', '/quiet', 5, true, null, ''];

        $this->assertSame($arguments, (new ActionRedactor)->redactArgumentList($arguments));
    }

    public function test_a_text_the_pattern_engine_gives_up_on_is_hidden(): void
    {
        $limit = ini_set('pcre.backtrack_limit', '1000');
        $jit = ini_set('pcre.jit', '0');
        try {
            // Short enough for redactString(), too long for the search for a flag.
            $this->assertSame(
                [self::MARK, self::MARK],
                (new ActionRedactor)->redactArgumentList(['-'.str_repeat('.', 5000).'key Synthetic1x', 'Synthetic2x']),
            );
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
            ini_set('pcre.jit', (string) $jit);
        }
    }

    public function test_the_argument_behind_a_text_the_pattern_engine_gives_up_on_is_hidden(): void
    {
        $limit = ini_set('pcre.backtrack_limit', '1000');
        $jit = ini_set('pcre.jit', '0');
        try {
            // This text does not start with a flag, so redactArgv() alone would show the next one.
            $this->assertSame(
                [self::MARK, self::MARK],
                (new ActionRedactor)->redactArgumentList(['install -'.str_repeat('.', 5000).'key', 'Synthetic2x']),
            );
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
            ini_set('pcre.jit', (string) $jit);
        }
    }

    /**
     * Old against new over many made-up lists: a value that the earlier rule hid must
     * not show now, and a text that it changed must not be left as it was. Two controls
     * must fail this: a plain swap to redactArgv() against the script reads, and the
     * script reads against the audit log.
     */
    public function test_nothing_the_earlier_rule_hid_shows_now(): void
    {
        $redactor = new ActionRedactor;
        $lists = $this->madeUpLists(40000);

        $read = fn (array $list): array => $redactor->redactParams($list);
        $auditLog = fn (array $list): array => $redactor->redactParams($redactor->redactArgv($list));
        $new = fn (array $list): array => $redactor->redactArgumentList($list);
        $plainSwap = fn (array $list): array => $redactor->redactArgv($list);

        foreach (['script reads' => $read, 'audit log' => $auditLog, 'redactArgv' => $plainSwap] as $name => $old) {
            [$hidden, $shown] = $this->compare($lists, $old, $new);
            $this->assertGreaterThan(5000, $hidden, "{$name}: too few hidden values to compare");
            $this->assertSame([], array_slice($shown, 0, 5), "{$name}: hidden before, shown now");
        }

        $this->assertGreaterThan(500, count($this->compare($lists, $read, $plainSwap)[1]), 'control: the plain swap must show values that are hidden today');
        $this->assertGreaterThan(500, count($this->compare($lists, $auditLog, $read)[1]), 'control: the script reads show values that the earlier audit log rule hid');
    }

    /** The same for the arguments sent as one text, and for a list in `script_args`, as redactParams() logs them. */
    public function test_nothing_the_earlier_log_rule_hid_shows_now(): void
    {
        $redactor = new ActionRedactor;
        $lists = $this->madeUpLists(40000);
        $texts = array_map(fn (array $made): array => [[implode(' ', $made[0])], $made[1]], $lists);

        $oldText = fn (array $list): array => [$redactor->redactString($list[0])];
        $newText = fn (array $list): array => [$redactor->redactParams(['args' => $list[0]])['args']];
        [$hidden, $shown] = $this->compare($texts, $oldText, $newText);
        $this->assertGreaterThan(5000, $hidden);
        $this->assertSame([], array_slice($shown, 0, 5));
        $this->assertGreaterThan(500, count($this->compare($texts, $newText, $oldText)[1]), 'control: the earlier rule must show values that are hidden now');

        $newList = fn (array $list): array => $redactor->redactParams(['script_args' => $list])['script_args'];
        [$hidden, $shown] = $this->compare($lists, fn (array $list): array => $redactor->redactArgv($list), $newList);
        $this->assertGreaterThan(5000, $hidden);
        $this->assertSame([], array_slice($shown, 0, 5));
    }

    public function test_the_name_of_logged_arguments_is_read_in_any_case(): void
    {
        foreach (['args', 'ARGS', 'Args', 'script_args', 'SCRIPT_ARGS', 'Script_Args'] as $name) {
            $logged = fn (mixed $arguments): array => (new ActionRedactor)->redactParams([$name => $arguments]);

            $this->assertSame([$name => ['-UserPrompt', self::MARK, self::MARK]], $logged(['-UserPrompt', '-Password', 'Synthetic1x']));
            $this->assertSame([$name => '/p:'.self::MARK], $logged('/p:Synthetic1x'));
            $this->assertSame([$name => ['count' => 1, 'note' => '[only the number of entries is kept]']], $logged(['a' => 'Synthetic1x']));
        }
    }

    public function test_objects_in_logged_arguments_are_kept_as_a_count_only(): void
    {
        $logged = fn (mixed $arguments): mixed => (new ActionRedactor)->redactParams(['args' => $arguments])['args'];
        $object = fn (int $count): array => ['count' => $count, 'note' => '[only the number of entries is kept]'];

        $this->assertSame($object(1), $logged(['a' => ['b' => 'Synthetic1x', 'c' => 'Synthetic2x']]));
        $this->assertSame([[$object(2), 'install'], $object(1)], $logged([[['a' => 1, 'b' => 2], 'install'], ['a' => 'Synthetic1x']]));
        $this->assertSame(['-Password', self::MARK, 'install'], $logged(['-Password', ['a' => 'Synthetic1x'], 'install']));
        $this->assertSame(['-Password', self::MARK, 'install'], $logged(['-Password', ['Synthetic1x'], 'install']));
        // A list inside the list is read as received: read again after redaction, the mark would hide "install" too.
        $this->assertSame([['-'.self::MARK, 'install']], $logged([['-Password=Synthetic1x', 'install']]));
        $this->assertSame([], $logged([]));
        $this->assertSame([null, 5, true], [$logged(null), $logged(5), $logged(true)]);
        $this->assertSame(['x' => ['args' => $object(1)]], (new ActionRedactor)->redactParams(['x' => ['args' => ['a' => 'Synthetic1x']]]));
    }

    /**
     * @param  array<int, array{array<int, string>, array<int, string>}>  $lists
     * @return array{int, array<int, string>} how many values $old hides, and what $new shows of what $old hid
     */
    private function compare(array $lists, callable $old, callable $new): array
    {
        $hidden = 0;
        $shown = [];
        foreach ($lists as [$list, $values]) {
            [$oldList, $newList] = [$old($list), $new($list)];
            foreach ($list as $i => $text) {
                if ($oldList[$i] !== $text && $newList[$i] === $text) {
                    $shown[] = 'text '.$i.' of '.json_encode($list);
                }
            }
            $before = implode("\n", $oldList);
            $after = implode("\n", $newList);
            foreach ($values as $value) {
                if (! str_contains($before, $value)) {
                    $hidden++;
                    if (str_contains($after, $value)) {
                        $shown[] = $value.' in '.json_encode($list);
                    }
                }
            }
        }

        return [$hidden, $shown];
    }

    /** @return array<int, array{array<int, string>, array<int, string>}> each list with the values in it */
    private function madeUpLists(int $count): array
    {
        $words = ['-Password', '--api-key', '/password', '-UserPrompt', '--token', '-pw', '-k', '-Mode', '--path', '/home/user/x', 'password', 'token', 'pin', 'credentials', 'secret', 'DB_PASSWORD', 'https', 'install'];
        $joins = [' ', '  ', ':', ': ', '=', '= ', ' is ', ' was ', ' to ', '://', '/', '@', "\n", '"', "'", ';', '&'];
        $random = new Randomizer(new Mt19937(563));
        $pick = fn (array $from): string => $from[$random->getInt(0, count($from) - 1)];

        $lists = [];
        for ($i = 0; $i < $count; $i++) {
            $list = $values = [];
            for ($a = $random->getInt(1, 4); $a > 0; $a--) {
                $text = '';
                for ($p = $random->getInt(1, 4); $p > 0; $p--) {
                    if ($random->getInt(0, 1) === 1) {
                        $text .= $pick($words);
                    } else {
                        $text .= $values[] = 'Synthetic'.count($values).'x';
                    }
                    if ($p > 1 || $random->getInt(0, 3) === 0) {
                        $text .= $pick($joins);
                    }
                }
                $list[] = $text;
            }
            $lists[] = [$list, $values];
        }

        return $lists;
    }
}
