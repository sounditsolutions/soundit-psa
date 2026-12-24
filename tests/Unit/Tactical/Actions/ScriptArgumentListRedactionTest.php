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
            'one text, secret in front of the flag' => [['password=Synthetic1x -Password Synthetic2x'], [$m]],
            'flag at the end of a text' => [['install -Password', 'Synthetic1x'], ['install -Password', $m]],
            'flag and a space at the end of a text' => [['-Password ', 'Synthetic1x'], ['-Password ', $m]],
            'flag and an equals sign at the end' => [['-Password=', 'Synthetic1x'], ['-Password=', $m]],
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

    public function test_ordinary_arguments_still_show(): void
    {
        $arguments = ['-Mode', 'install', '--path C:\Program Files', 'C:\keys\list.txt', 'monkey business', 'log-key file', 'log-file key name=5', '-Timeout=30', '/quiet', 5, true, null, ''];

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

    /**
     * Old against new over many made-up lists: a value that the earlier rule hid must
     * not show now. The control is a plain swap to redactArgv(), which must fail this.
     */
    public function test_nothing_the_earlier_rule_hid_shows_now(): void
    {
        $redactor = new ActionRedactor;
        $lists = $this->madeUpLists(40000);

        $read = fn (array $list): array => $redactor->redactParams($list);
        $auditLog = fn (array $list): array => $redactor->redactParams($redactor->redactParams(['args' => $list])['args']);
        $new = fn (array $list): array => $redactor->redactArgumentList($list);
        $plainSwap = fn (array $list): array => $redactor->redactArgv($list);

        foreach (['script reads' => $read, 'audit log' => $auditLog, 'redactArgv' => $plainSwap] as $name => $old) {
            [$hidden, $shown] = $this->compare($lists, $old, $new);
            $this->assertGreaterThan(5000, $hidden, "{$name}: too few hidden values to compare");
            $this->assertSame([], array_slice($shown, 0, 5), "{$name}: hidden before, shown now");
        }

        $this->assertGreaterThan(500, count($this->compare($lists, $read, $plainSwap)[1]), 'control: the plain swap must show values that are hidden today');
    }

    /**
     * @param  array<int, array{array<int, string>, array<int, string>}>  $lists
     * @return array{int, array<int, string>} how many values $old hides, and those of them that $new shows
     */
    private function compare(array $lists, callable $old, callable $new): array
    {
        $hidden = 0;
        $shown = [];
        foreach ($lists as [$list, $values]) {
            $before = implode("\n", $old($list));
            $after = implode("\n", $new($list));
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
