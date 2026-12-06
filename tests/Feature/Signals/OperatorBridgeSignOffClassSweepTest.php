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

    /** At most this many code points are printed when a set assertion fails. */
    private const SHOWN = 20;

    /**
     * Runs $shape over every scalar value. Each result must be either the removed
     * value ($removed of X, "Hi" by default: the sign-off was removed) or the whole
     * input right-trimmed (it was kept); any other result fails the sweep. Returns
     * the code points that were removed and the code points that were kept.
     *
     * @param  callable(string): string  $shape
     * @param  (callable(string): string)|null  $removed
     * @return array{stripped: list<int>, kept: list<int>}
     */
    private function sweepBoth(callable $shape, string $what, ?callable $removed = null): array
    {
        $stripped = [];
        $kept = [];
        $other = [];
        $visited = 0;
        for ($code = 0; $code <= 0x10FFFF; $code++) {
            if ($code === 0xD800) {
                $code = 0xDFFF;

                continue;
            }
            $visited++;
            $x = mb_chr($code, 'UTF-8');
            $input = $shape($x);
            $result = $this->stripSignOff($input);
            if ($result === ($removed === null ? 'Hi' : $removed($x))) {
                $stripped[] = $code;
            } elseif ($result === rtrim($input)) {
                $kept[] = $code;
            } elseif (count($other) < self::SHOWN) {
                $other[] = self::label($code).' => '.json_encode($result);
            } else {
                $other[] = $code;
            }
        }
        $this->assertSame(self::SCALAR_COUNT, $visited, "{$what}: the sweep did not visit every scalar value");
        $this->assertSame(0, count($other), "{$what}: ".count($other).' results are neither removed nor kept whole; the first '.self::SHOWN.': '.implode(', ', array_slice($other, 0, self::SHOWN)));

        return ['stripped' => $stripped, 'kept' => $kept];
    }

    /**
     * The code points $shape removes, over every scalar value.
     *
     * @param  callable(string): string  $shape
     * @return list<int>
     */
    private function sweep(callable $shape, string $what): array
    {
        return $this->sweepBoth($shape, $what)['stripped'];
    }

    /**
     * Asserts that $actual is exactly the set $expected. On a failure it gives the
     * two counts and names at most the first SHOWN code points on each side, so a
     * broad regression does not print a million entries.
     *
     * @param  list<int>  $expected
     * @param  list<int>  $actual
     */
    private function assertCodeSet(array $expected, array $actual, string $what): void
    {
        $extra = array_values(array_diff($actual, $expected));
        $missing = array_values(array_diff($expected, $actual));
        $this->assertSame(
            [0, 0],
            [count($extra), count($missing)],
            "{$what}: ".count($extra).' code points in the set that should not be (first '.self::SHOWN.': '
            .implode(', ', self::labels(array_slice($extra, 0, self::SHOWN))).'), '
            .count($missing).' missing from it (first '.self::SHOWN.': '
            .implode(', ', self::labels(array_slice($missing, 0, self::SHOWN))).')'
        );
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
        $visited = 0;
        for ($code = 0; $code <= 0x10FFFF; $code++) {
            if ($code === 0xD800) {
                $code = 0xDFFF;

                continue;
            }
            $visited++;
            if (preg_match('/^\s$/u', mb_chr($code, 'UTF-8')) === 1) {
                $matched[] = $code;
            }
        }
        $this->assertSame(self::SCALAR_COUNT, $visited, 'the whitespace loop did not visit every scalar value');
        $this->assertSame(self::labels(self::whitespace()), self::labels($matched));
        $this->assertCount(20, self::UNICODE_WHITESPACE);
    }

    public function test_only_an_em_dash_starts_a_sign_off_as_a_single_character(): void
    {
        // "Hi\n" X " Chet" for every X: only the em dash (U+2014) is a one-character
        // sign-off dash. A single "-" is not.
        $stripped = $this->sweep(fn (string $x): string => "Hi\n{$x} Chet", 'single dash');
        $this->assertCodeSet([0x2014], $stripped, 'single dash: the stripped set');
    }

    public function test_only_a_doubled_hyphen_minus_starts_a_sign_off_as_a_pair(): void
    {
        // "Hi\n" XX " Chet" for every X: only "--" strips. No doubled code point at or
        // above U+0080 does (a doubled em dash is an em dash followed by a non-name).
        $stripped = $this->sweep(fn (string $x): string => "Hi\n{$x}{$x} Chet", 'doubled dash');
        $this->assertCodeSet([0x2D], $stripped, 'doubled dash: the stripped set');
    }

    public function test_a_hyphen_minus_paired_with_any_other_character_is_not_a_sign_off(): void
    {
        // "-" X and X "-" for every X: only X = "-" (that is, "--") strips.
        $stripped = $this->sweep(fn (string $x): string => "Hi\n-{$x} Chet", 'hyphen then X');
        $this->assertCodeSet([0x2D], $stripped, 'hyphen then X: the stripped set');
        $stripped = $this->sweep(fn (string $x): string => "Hi\n{$x}- Chet", 'X then hyphen');
        $this->assertCodeSet([0x2D], $stripped, 'X then hyphen: the stripped set');
    }

    public function test_an_em_dash_paired_with_any_non_whitespace_character_is_not_a_sign_off(): void
    {
        // The em-dash counterparts of the hyphen pairs, "—" X and X "—" for every X.
        // Only the whitespace class strips: after the em dash it is part of the run the
        // name may start in, and before it the line break's run still reaches the dash.
        // Nothing else is stepped over, on either side.
        $stripped = $this->sweep(fn (string $x): string => "Hi\n\u{2014}{$x} Chet", 'em dash then X');
        $this->assertCodeSet(self::whitespace(), $stripped, 'em dash then X: the stripped set');
        $stripped = $this->sweep(fn (string $x): string => "Hi\n{$x}\u{2014} Chet", 'X then em dash');
        $this->assertCodeSet(self::whitespace(), $stripped, 'X then em dash: the stripped set');
    }

    public function test_a_doubled_hyphen_minus_with_any_non_whitespace_character_beside_it_is_not_a_sign_off(): void
    {
        // "--" X and X "--" for every X, the doubled-hyphen counterparts of the pairs above.
        // Only the whitespace class strips: after "--" it is part of the run the name may
        // start in, and before it the line break's run still reaches the dash. Nothing else
        // is stepped over, on either side; U+2010 after or before "--" is kept.
        $stripped = $this->sweep(fn (string $x): string => "Hi\n--{$x} Chet", 'doubled hyphen then X');
        $this->assertCodeSet(self::whitespace(), $stripped, 'doubled hyphen then X: the stripped set');
        $stripped = $this->sweep(fn (string $x): string => "Hi\n{$x}-- Chet", 'X then doubled hyphen');
        $this->assertCodeSet(self::whitespace(), $stripped, 'X then doubled hyphen: the stripped set');
    }

    public function test_no_whitespace_character_is_a_sign_off_dash(): void
    {
        // The whitespace class in the dash shapes: every one is kept, alone, doubled or
        // beside a hyphen. The sweeps above cover the first two shapes, W " Chet" and
        // W W " Chet". They do not cover the last two, "-" W "Chet" and W "-" "Chet": the
        // hyphen sweeps put a space before the name, so in this class these two shapes are
        // pinned only by the rows here.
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
        $this->assertCodeSet([0x21, 0x2E], array_values(array_diff($stripped, self::whitespace())), 'terminator after the name: the stripped set outside whitespace');
        $this->assertCodeSet(self::whitespace(), array_values(array_intersect($stripped, self::whitespace())), 'terminator after the name: the whitespace class');
    }

    public function test_only_ascii_full_stop_and_exclamation_mark_end_a_sign_off_after_whitespace(): void
    {
        // "Hi\n-- Chet " X for every X: the same two marks, and the same whitespace class.
        $stripped = $this->sweep(fn (string $x): string => "Hi\n-- Chet {$x}", 'terminator after whitespace');
        $this->assertCodeSet([0x21, 0x2E], array_values(array_diff($stripped, self::whitespace())), 'terminator after whitespace: the stripped set outside whitespace');
        $this->assertCodeSet(self::whitespace(), array_values(array_intersect($stripped, self::whitespace())), 'terminator after whitespace: the whitespace class');
    }

    public function test_nothing_but_whitespace_may_follow_a_full_stop_or_exclamation_mark(): void
    {
        // "Hi\n-- Chet." X and "Hi\n-- Chet!" X for every X: the mark ends the sign-off, so
        // only the whitespace class may follow it. A second mark ("?", ".", "!") keeps
        // the line whole.
        foreach (['.', '!'] as $mark) {
            $stripped = $this->sweep(fn (string $x): string => "Hi\n-- Chet{$mark}{$x}", "after the mark {$mark}");
            $this->assertCodeSet(self::whitespace(), $stripped, "after the mark {$mark}: the stripped set");
        }
    }

    public function test_removal_starts_only_at_a_line_break(): void
    {
        // "hello" X "-- Chet" for every X: the sign-off is removed only when X is one of
        // the seven single code points \R matches (LF, VT, FF, CR, NEL, LS, PS). Other
        // whitespace, U+3000 among it, does not start a removal. (CRLF is pinned in
        // OperatorBridgeDescriptionClaimsTest.)
        $result = $this->sweepBoth(fn (string $x): string => "hello{$x}-- Chet", 'before the dash', fn (string $x): string => 'hello');
        $this->assertCodeSet([0x0A, 0x0B, 0x0C, 0x0D, 0x85, 0x2028, 0x2029], $result['stripped'], 'before the dash: the stripped set');
    }

    public function test_a_sign_off_is_removed_whatever_character_starts_the_message(): void
    {
        // X "\nHi\n-- Chet" for every X: the sign-off line is the same, so it is removed
        // for every X, and the message before it is kept as written. This pins one
        // character at the start of the message, not every position in it. A character that
        // made the function give up and keep the whole message would show here as kept.
        $result = $this->sweepBoth(fn (string $x): string => "{$x}\nHi\n-- Chet", 'any character before the sign-off', fn (string $x): string => "{$x}\nHi");
        $this->assertCodeSet([], $result['kept'], 'any character before the sign-off: the kept set');
        $this->assertSame(self::SCALAR_COUNT, count($result['stripped']), 'any character before the sign-off: the stripped count');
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

    public function test_the_name_may_start_at_any_offset_of_runs_of_up_to_8_and_no_further(): void
    {
        // A dash, a run of $run whitespace characters (0 to 8), then "Bot"; the name is
        // "Bot" with $lead (0 to 9) of the same whitespace in front. It strips exactly when
        // $lead <= $run: for runs of 0 to 8 the name may start at any offset of the run
        // (offset $run - $lead), including offset 3 and the end of runs of 4 to 8. With
        // $lead > $run the name has more whitespace in front than the run holds, so it
        // would have to start before the run, and it is kept.
        foreach (['--', "\u{2014}"] as $dash) {
            foreach ([' ', "\t", "\u{A0}", "\u{3000}"] as $w) {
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

    public function test_the_name_may_start_at_every_offset_of_a_run_of_40(): void
    {
        // A run of 40, with the name at each of its 41 offsets (0 to 40); with 41 of the
        // run's character in front, one more than the run holds, it would have to start
        // before the run, and it is kept. A scan
        // that tried only the first N and last N of these 41 offsets would miss offset 20
        // for any N up to 20 (first N: 0 to N-1; last N: 41-N to 40). The runs of 100 and
        // 1000 below raise that bound to 50 and 500.
        foreach (['--', "\u{2014}"] as $dash) {
            foreach ([' ', "\t", "\u{3000}"] as $w) {
                $input = "x\n".$dash.str_repeat($w, 40).'Bot';
                for ($lead = 0; $lead <= 41; $lead++) {
                    $expected = $lead <= 40 ? 'x' : $input;
                    $this->assertSame($expected, $this->stripSignOff($input, str_repeat($w, $lead).'Bot'), json_encode([$dash, $w, $lead]));
                }
            }
        }
    }

    public function test_the_name_may_start_at_every_offset_of_a_run_of_100(): void
    {
        // A run of 100, with the name at each of its 101 offsets (0 to 100), and kept with
        // 101 of the run's character in front. Offset 50 is the name with 50 in front; a
        // scan that tried only the first N and last N offsets misses it for any N up to 50
        // (first N: 0 to N-1; last N: 101-N to 100). Offset 100 is the 101st offset a scan
        // from offset 0 upward reaches, so such a scan capped at 100 tries or fewer misses it.
        foreach (['--', "\u{2014}"] as $dash) {
            foreach ([' ', "\t", "\u{3000}"] as $w) {
                $input = "x\n".$dash.str_repeat($w, 100).'Bot';
                for ($lead = 0; $lead <= 101; $lead++) {
                    $expected = $lead <= 100 ? 'x' : $input;
                    $this->assertSame($expected, $this->stripSignOff($input, str_repeat($w, $lead).'Bot'), json_encode([$dash, $w, 100, $lead]));
                }
            }
        }
        // The row the r2 panel gave: 50 spaces of a run of 100.
        $this->assertSame('x', $this->stripSignOff("x\n--".str_repeat(' ', 100).'Bot', str_repeat(' ', 50).'Bot'));
    }

    public function test_the_name_may_start_at_the_ends_and_middle_of_a_run_of_1000(): void
    {
        // A run of 1000, with the name at the offsets 1000, 999, 750, 501, 500, 499, 250,
        // 1 and 0 (0 to 1000 of the run's character in front), and kept with 1001 in
        // front. Only these nine of the 1001 offsets are tried. Offset 500 is missed by a
        // first-N/last-N window for any N up to 500, and offset 1000 by a scan from offset 0
        // upward capped at 1000 tries or fewer.
        foreach (['--', "\u{2014}"] as $dash) {
            foreach ([' ', "\t", "\u{3000}"] as $w) {
                $input = "x\n".$dash.str_repeat($w, 1000).'Bot';
                foreach ([0, 1, 250, 499, 500, 501, 750, 999, 1000, 1001] as $lead) {
                    $expected = $lead <= 1000 ? 'x' : $input;
                    $this->assertSame($expected, $this->stripSignOff($input, str_repeat($w, $lead).'Bot'), json_encode([$dash, $w, 1000, $lead]));
                }
            }
        }
    }

    public function test_inside_the_name_a_space_tab_u00a0_u3000_or_two_spaces_matches_only_itself(): void
    {
        // "Chet" W "Bot" as the name against "Chet" V "Bot" in the message, for W and V
        // each one of a space, a tab, U+00A0, U+3000 and two spaces: it strips exactly when
        // V is W. Among these five, whitespace inside the name is matched as written, not
        // as a class.
        $inner = [' ', "\t", "\u{A0}", "\u{3000}", '  '];
        foreach (['--', "\u{2014}"] as $dash) {
            foreach ($inner as $inName) {
                foreach ($inner as $inMessage) {
                    $input = "Hi\n{$dash} Chet{$inMessage}Bot";
                    $expected = $inName === $inMessage ? 'Hi' : $input;
                    $this->assertSame($expected, $this->stripSignOff($input, "Chet{$inName}Bot"), json_encode([$dash, $inName, $inMessage]));
                }
            }
        }
        // The row the r2 panel gave: a tab does not supply the name's space.
        $this->assertSame("Hi\n-- Chet\tBot", $this->stripSignOff("Hi\n-- Chet\tBot", 'Chet Bot'));
    }

    public function test_at_the_end_of_the_name_a_space_tab_u00a0_or_u3000_must_be_in_the_message(): void
    {
        // "Bot" W as the name, for W a space, a tab, U+00A0 or U+3000. A message ending in
        // "Bot" without W keeps the line; one ending in "Bot" W, or "Bot" W ".", strips;
        // one ending in "Bot" and another of the four keeps it. For these four, whitespace
        // at the end of the name is not trimmed. (Whitespace at the start of the name is
        // pinned by the run-0 rows of the next test: "x\n--Bot" against a name led by
        // 1 to 3 of any of the four is kept.)
        $kinds = [' ', "\t", "\u{A0}", "\u{3000}"];
        foreach (['--', "\u{2014}"] as $dash) {
            foreach ($kinds as $w) {
                $this->assertSame("x\n{$dash} Bot", $this->stripSignOff("x\n{$dash} Bot", "Bot{$w}"), json_encode([$dash, $w, 'absent']));
                $this->assertSame('x', $this->stripSignOff("x\n{$dash} Bot{$w}", "Bot{$w}"), json_encode([$dash, $w, 'present']));
                $this->assertSame('x', $this->stripSignOff("x\n{$dash} Bot{$w}.", "Bot{$w}"), json_encode([$dash, $w, 'present, then a full stop']));
                foreach ($kinds as $v) {
                    if ($v !== $w) {
                        $input = "x\n{$dash} Bot{$v}";
                        $this->assertSame(rtrim($input), $this->stripSignOff($input, "Bot{$w}"), json_encode([$dash, $w, $v]));
                    }
                }
            }
        }
        // The row the r2 panel gave.
        $this->assertSame("x\n-- Bot", $this->stripSignOff("x\n-- Bot", 'Bot '));
    }

    public function test_at_the_start_of_the_name_1_to_3_of_space_tab_u00a0_or_u3000_match_only_themselves_in_runs_of_up_to_4(): void
    {
        // For space, tab, U+3000 and U+00A0, whitespace at the start of the name is matched
        // as written, not as a class: a run of 0 to 4 of one of them never supplies a name
        // that leads with 1 to 3 of another; 3 of the other character followed by the
        // name's own (4 in all) supplies a name that leads with 1 of its own, the one strip
        // row here. (Each of the four as a lead of 1 to 9 against runs of 0 to 8 of itself
        // is pinned by the runs-of-8 test; whitespace inside and at the end of the name by
        // the two tests before this one.)
        $kinds = [' ', "\t", "\u{3000}", "\u{A0}"];
        foreach (['--', "\u{2014}"] as $dash) {
            foreach ($kinds as $w) {
                foreach ($kinds as $v) {
                    if ($v === $w) {
                        continue;
                    }
                    for ($run = 0; $run <= 4; $run++) {
                        for ($lead = 1; $lead <= 3; $lead++) {
                            $input = "x\n".$dash.str_repeat($w, $run).'Bot';
                            $this->assertSame($input, $this->stripSignOff($input, str_repeat($v, $lead).'Bot'), json_encode([$dash, $w, $v, $run, $lead]));
                        }
                    }
                    // The other character at the end of the run: the name starts there.
                    $input = "x\n".$dash.str_repeat($w, 3).$v.'Bot';
                    $this->assertSame('x', $this->stripSignOff($input, $v.'Bot'), json_encode([$dash, $w, $v, 'tail']));
                }
            }
        }
        // The row the r1 panel gave: two spaces do not supply two tabs.
        $this->assertSame("x\n--  Bot", $this->stripSignOff("x\n--  Bot", "\t\tBot"));
    }

    public function test_cr_lf_or_crlf_at_the_start_end_or_inside_of_the_name_must_be_in_the_message(): void
    {
        // A name carrying B, one of "\r", "\n" and "\r\n", at its start, at its end or
        // inside, against a message carrying V in the same place, V one of nothing, a
        // space, "\r", "\n", "\r\n", " \n" and "\n ". The line break in the name is
        // matched as written, never trimmed: at the start the run after the dash must end
        // in B, at the end the message must go on with B, and inside V must be B.
        $breaks = ["\r", "\n", "\r\n"];
        $gaps = ['', ' ', "\r", "\n", "\r\n", " \n", "\n "];
        $stripped = 0;
        $kept = 0;
        foreach (['--', "\u{2014}"] as $dash) {
            foreach ($breaks as $b) {
                foreach ($gaps as $v) {
                    $rows = [
                        ['start', "x\n{$dash}{$v}Bot", "{$b}Bot", str_ends_with($v, $b)],
                        ['end', "x\n{$dash} Bot{$v}", "Bot{$b}", str_starts_with($v, $b)],
                        ['inside', "x\n{$dash} Chet{$v}Bot", "Chet{$b}Bot", $v === $b],
                    ];
                    foreach ($rows as [$where, $input, $name, $strips]) {
                        $strips ? $stripped++ : $kept++;
                        $this->assertSame($strips ? 'x' : rtrim($input), $this->stripSignOff($input, $name), json_encode([$dash, $where, $b, $v]));
                    }
                }
            }
        }
        $this->assertSame([26, 100], [$stripped, $kept], 'rows that strip and rows that keep');
        // The rows the r3 panel gave.
        $this->assertSame("x\n-- Bot", $this->stripSignOff("x\n-- Bot", "Bot\n"));
        $this->assertSame("x\n--Bot", $this->stripSignOff("x\n--Bot", "\nBot"));
    }

    public function test_the_name_may_not_start_one_character_past_the_run(): void
    {
        // The letter x between the run and the name keeps the line whole, for runs of
        // 0 to 8.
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
