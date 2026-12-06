<?php

namespace Tests\Feature\Signals;

use App\Services\Chet\OperatorBridgeToolExecutor;
use Tests\TestCase;

/**
 * Issue #8643: the sign-off removal's dash, terminator and name-offset rules,
 * pinned as classes. #8642's sample rows found one look-alike character per
 * round, so the dash and terminator sweeps here try every Unicode scalar value
 * (U+0000 to U+10FFFF, surrogates excluded) and compare the exact set that is
 * stripped against an expected list. A failure names the code point that moved.
 * Every expected value is what the function returns today; the function itself
 * is not changed here.
 */
class OperatorBridgeSignOffClassSweepTest extends TestCase
{
    /** Unicode scalar values from U+0000 to U+10FFFF, surrogates excluded. */
    private const SCALAR_COUNT = 0x110000 - 0x800;

    /** ASCII whitespace that \s matches: tab, line feed, vertical tab, form feed, carriage return, space. */
    private const ASCII_WHITESPACE = [0x09, 0x0A, 0x0B, 0x0C, 0x0D, 0x20];

    /** The 20 whitespace code points at or above U+0080 that \s matches under /u. */
    private const UNICODE_WHITESPACE = [
        0x0085, 0x00A0, 0x1680, 0x180E,
        0x2000, 0x2001, 0x2002, 0x2003, 0x2004, 0x2005, 0x2006, 0x2007, 0x2008, 0x2009, 0x200A,
        0x2028, 0x2029, 0x202F, 0x205F, 0x3000,
    ];

    private \ReflectionMethod $method;

    private OperatorBridgeToolExecutor $executor;

    private function stripSignOff(string $message, string $actorName = 'Chet'): string
    {
        $this->method ??= new \ReflectionMethod(OperatorBridgeToolExecutor::class, 'stripTrailingPersonaSignatures');
        $this->executor ??= app(OperatorBridgeToolExecutor::class);

        return $this->method->invoke($this->executor, $message, $actorName);
    }

    private static function label(int $code): string
    {
        return sprintf('U+%04X', $code);
    }

    /** @param list<int> $codes */
    private static function labels(array $codes): array
    {
        sort($codes);

        return array_map(self::label(...), $codes);
    }

    /**
     * Runs $shape over every scalar value. Each result must be either "Hi" (the
     * sign-off was removed) or the whole input right-trimmed (it was kept); any
     * other result is collected too. Returns the code points that were removed.
     *
     * @param  callable(string): string  $shape
     * @return list<string>
     */
    private function sweep(callable $shape, string $what): array
    {
        $stripped = [];
        $other = [];
        $visited = 0;
        for ($code = 0; $code <= 0x10FFFF; $code++) {
            if ($code === 0xD800) {
                $code = 0xDFFF;

                continue;
            }
            $visited++;
            $input = $shape(mb_chr($code, 'UTF-8'));
            $result = $this->stripSignOff($input);
            if ($result === 'Hi') {
                $stripped[] = self::label($code);
            } elseif ($result !== rtrim($input)) {
                $other[] = self::label($code).' => '.json_encode($result);
            }
        }
        $this->assertSame(self::SCALAR_COUNT, $visited, "{$what}: the sweep did not visit every scalar value");
        $this->assertSame([], $other, "{$what}: results that are neither removed nor kept whole");

        return $stripped;
    }

    /** @return list<int> */
    private static function whitespace(): array
    {
        return [...self::ASCII_WHITESPACE, ...self::UNICODE_WHITESPACE];
    }

    public function test_the_whitespace_class_is_exactly_what_backslash_s_matches(): void
    {
        // The terminator sweeps treat whitespace as its own class, so the class list must
        // be exactly the code points \s matches under /u, the class the function skips.
        $matched = [];
        for ($code = 0; $code <= 0x10FFFF; $code++) {
            if ($code === 0xD800) {
                $code = 0xDFFF;

                continue;
            }
            if (preg_match('/^\s$/u', mb_chr($code, 'UTF-8')) === 1) {
                $matched[] = $code;
            }
        }
        $this->assertSame(self::labels(self::whitespace()), self::labels($matched));
        $this->assertCount(20, self::UNICODE_WHITESPACE);
    }

    public function test_only_an_em_dash_starts_a_sign_off_as_a_single_character(): void
    {
        // "Hi\n" X " Chet" for every X: only the em dash (U+2014) is a one-character
        // sign-off dash. A single "-" is not.
        $stripped = $this->sweep(fn (string $x): string => "Hi\n{$x} Chet", 'single dash');
        $this->assertSame(['U+2014'], $stripped, 'single dash: the stripped set');
    }

    public function test_only_a_doubled_hyphen_minus_starts_a_sign_off_as_a_pair(): void
    {
        // "Hi\n" XX " Chet" for every X: only "--" strips. No doubled code point at or
        // above U+0080 does (a doubled em dash is an em dash followed by a non-name).
        $stripped = $this->sweep(fn (string $x): string => "Hi\n{$x}{$x} Chet", 'doubled dash');
        $this->assertSame(['U+002D'], $stripped, 'doubled dash: the stripped set');
    }

    public function test_a_hyphen_minus_paired_with_any_other_character_is_not_a_sign_off(): void
    {
        // "-" X and X "-" for every X: only X = "-" (that is, "--") strips.
        $stripped = $this->sweep(fn (string $x): string => "Hi\n-{$x} Chet", 'hyphen then X');
        $this->assertSame(['U+002D'], $stripped, 'hyphen then X: the stripped set');
        $stripped = $this->sweep(fn (string $x): string => "Hi\n{$x}- Chet", 'X then hyphen');
        $this->assertSame(['U+002D'], $stripped, 'X then hyphen: the stripped set');
    }

    public function test_no_whitespace_character_is_a_sign_off_dash(): void
    {
        // The whitespace class in the dash shapes: every one is kept, alone, doubled or
        // beside a hyphen. (The sweeps above already cover these; this names the class.)
        foreach (self::whitespace() as $code) {
            $w = mb_chr($code, 'UTF-8');
            foreach (["Hi\n{$w} Chet", "Hi\n{$w}{$w} Chet", "Hi\n-{$w}Chet", "Hi\n{$w}-Chet"] as $input) {
                $this->assertSame(rtrim($input), $this->stripSignOff($input), self::label($code).' '.json_encode($input));
            }
        }
    }

    public function test_only_ascii_full_stop_and_exclamation_mark_end_a_sign_off_right_after_the_name(): void
    {
        // "Hi\n-- Chet" X for every X. Outside the whitespace class only "." and "!" strip.
        // The whitespace class strips too, because whitespace after the name is skipped
        // before the end check; it is asserted as its own class.
        $stripped = $this->sweep(fn (string $x): string => "Hi\n-- Chet{$x}", 'terminator after the name');
        $this->assertSame(['U+0021', 'U+002E'], array_values(array_diff($stripped, self::labels(self::whitespace()))), 'terminator after the name: the stripped set outside whitespace');
        $this->assertSame(self::labels(self::whitespace()), array_values(array_intersect($stripped, self::labels(self::whitespace()))), 'terminator after the name: the whitespace class');
    }

    public function test_only_ascii_full_stop_and_exclamation_mark_end_a_sign_off_after_whitespace(): void
    {
        // "Hi\n-- Chet " X for every X: the same two marks, and the same whitespace class.
        $stripped = $this->sweep(fn (string $x): string => "Hi\n-- Chet {$x}", 'terminator after whitespace');
        $this->assertSame(['U+0021', 'U+002E'], array_values(array_diff($stripped, self::labels(self::whitespace()))), 'terminator after whitespace: the stripped set outside whitespace');
        $this->assertSame(self::labels(self::whitespace()), array_values(array_intersect($stripped, self::labels(self::whitespace()))), 'terminator after whitespace: the whitespace class');
    }

    public function test_ascii_punctuation_ends_a_sign_off_only_as_full_stop_or_exclamation_mark(): void
    {
        // Every ASCII punctuation mark, right after the name and after each whitespace
        // character: only "." and "!" strip.
        $gaps = ['', ...array_map(fn (int $code): string => mb_chr($code, 'UTF-8'), self::whitespace())];
        for ($code = 0x21; $code <= 0x7E; $code++) {
            $mark = chr($code);
            if (! ctype_punct($mark)) {
                continue;
            }
            foreach ($gaps as $gap) {
                $input = "Hi\n-- Chet{$gap}{$mark}";
                $expected = $mark === '.' || $mark === '!' ? 'Hi' : $input;
                $this->assertSame($expected, $this->stripSignOff($input), 'mark '.$mark.' after '.json_encode($gap));
            }
        }
    }

    public function test_the_name_may_start_at_any_offset_of_the_whitespace_run_and_no_further(): void
    {
        // A dash, a run of $run whitespace characters, then "Bot"; the name is "Bot" with
        // $lead of the same whitespace in front. It strips exactly when $lead <= $run: the
        // name may start at any offset of the run (offset $run - $lead), including offset
        // 3 and the end of a run of 4 or more, and never past the run.
        foreach (['--', "\u{2014}"] as $dash) {
            foreach ([' ', "\t", "\u{3000}"] as $w) {
                for ($run = 0; $run <= 8; $run++) {
                    for ($lead = 0; $lead <= 9; $lead++) {
                        $input = "x\n".$dash.str_repeat($w, $run).'Bot';
                        $expected = $lead <= $run ? 'x' : $input;
                        $this->assertSame($expected, $this->stripSignOff($input, str_repeat($w, $lead).'Bot'), json_encode([$dash, $w, $run, $lead]));
                    }
                }
            }
        }
        // The rows #8643 names: the end of a run of 4, and offset 3 of the same run.
        $this->assertSame('x', $this->stripSignOff("x\n--    Bot", 'Bot'));
        $this->assertSame('x', $this->stripSignOff("x\n--    Bot", ' Bot'));
    }

    public function test_the_name_may_not_start_one_character_past_the_run(): void
    {
        // A non-whitespace character between the run and the name keeps the line whole,
        // whatever the length of the run.
        $this->assertSame("x\n-- xChet", $this->stripSignOff("x\n-- xChet", 'Chet'));
        foreach (['--', "\u{2014}"] as $dash) {
            foreach ([' ', "\t", "\u{3000}"] as $w) {
                for ($run = 0; $run <= 8; $run++) {
                    $input = "x\n".$dash.str_repeat($w, $run).'xChet';
                    $this->assertSame($input, $this->stripSignOff($input, 'Chet'), json_encode([$dash, $w, $run]));
                }
            }
        }
    }
}
