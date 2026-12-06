<?php

namespace Tests\Feature\Signals;

use App\Services\Chet\OperatorBridgeToolExecutor;
use App\Services\Chet\OperatorBridgeTools;
use App\Services\Technician\Notify\TeamsText;
use Tests\TestCase;

/**
 * Card 2197PDm2 (F1 item 6): the whitespace and sign-off sentences in the
 * post_to_operator and teams_post_message descriptions, pinned to the code they
 * describe (TeamsText::escape and the executor's sign-off removal). F2 (Jeeves
 * r2 ruling): both sentences are pinned whole, with the CRLF, vertical-tab,
 * form-feed and sign-off inputs the ruling names. PR B (Jeeves's wording
 * ruling, measured first): the sign-off sentence names every line break \R
 * matches and the inputs the trim leaves in place, and the whitespace sentence
 * adds NUL at the ends.
 */
class OperatorBridgeDescriptionClaimsTest extends TestCase
{
    private const WHITESPACE = 'runs of two or more spaces, tabs, line feeds, carriage returns, vertical tabs or form feeds become one space (a CRLF line break is two characters, so even a single one becomes a space, while a single LF line break is kept), and spaces, tabs, line feeds, carriage returns, vertical tabs and NUL characters at the ends are removed.';

    private const SIGN_OFF_MESSAGE = 'Removal begins at a line break that is followed, after any further whitespace or blank lines, by a sign-off, and from there the trailing sign-offs are removed; then any spaces, tabs, line feeds, carriage returns, vertical tabs or NUL characters left at the end are removed too. Here a line break is a line feed, a carriage return, a CRLF pair, a vertical tab, a form feed, a next-line character (U+0085) or a Unicode line or paragraph separator. A sign-off with no line break before it, or on the same line as message text before it, is kept, so a message that is only one sign-off keeps it, as does one preceded only by characters the trim removes. The trim does not remove a form feed, a next-line character or a Unicode line or paragraph separator, so a message that begins with one of those and otherwise holds only whitespace and at least one sign-off is left empty.';

    private const SIGN_OFF_BODY = 'Removal begins at a line break that is followed, after any further whitespace or blank lines, by a sign-off, and from there the trailing sign-offs are removed; then any spaces, tabs, line feeds, carriage returns, vertical tabs or NUL characters left at the end are removed too. Here a line break is a line feed, a carriage return, a CRLF pair, a vertical tab, a form feed, a next-line character (U+0085) or a Unicode line or paragraph separator. A sign-off with no line break before it, or on the same line as body text before it, is kept, so a body that is only one sign-off keeps it, as does one preceded only by characters the trim removes. The trim does not remove a form feed, a next-line character or a Unicode line or paragraph separator, so a body that begins with one of those and otherwise holds only whitespace and at least one sign-off is left empty.';

    private function description(string $tool): string
    {
        return (string) collect(OperatorBridgeTools::definitions())->firstWhere('name', $tool)['description'];
    }

    private function stripSignOff(string $message, string $actorName): string
    {
        $method = new \ReflectionMethod(OperatorBridgeToolExecutor::class, 'stripTrailingPersonaSignatures');

        return $method->invoke(app(OperatorBridgeToolExecutor::class), $message, $actorName);
    }

    /** The send path: both tools trim the text first, then remove sign-offs. */
    private function trimThenStrip(string $message): string
    {
        return $this->stripSignOff(trim($message), 'Chet');
    }

    public function test_post_to_operator_states_the_whitespace_rule_and_teams_escape_follows_it(): void
    {
        $this->assertStringContainsString(self::WHITESPACE, $this->description('post_to_operator'));

        $this->assertSame('a b c d', TeamsText::escape("a  b\t\tc\n\nd"));
        $this->assertSame('a b', TeamsText::escape(" \t\na \t\n b\n\t "));
        $this->assertSame('a b', TeamsText::escape('a b'));

        // A single LF and a single tab are kept; a single CRLF is two characters and becomes one space.
        $this->assertSame("a\nb", TeamsText::escape("a\nb"));
        $this->assertSame("a\tb", TeamsText::escape("a\tb"));
        $this->assertSame('a b', TeamsText::escape("a\r\nb"));
        // Tabs, line feeds and carriage returns at the ends are removed.
        $this->assertSame('a b', TeamsText::escape("\ta b\n"));
        $this->assertSame('a b', TeamsText::escape("\ra b\r"));
        // Two vertical tabs or two form feeds in the middle become one space.
        $this->assertSame('a b', TeamsText::escape("a\v\vb"));
        $this->assertSame('a b', TeamsText::escape("a\f\fb"));
        // A single form feed at an end is kept (it is not in the removed-at-the-ends list).
        $this->assertSame("a b\f", TeamsText::escape("a b\f"));
        // NUL and vertical tab at the ends are removed.
        $this->assertSame('a b', TeamsText::escape("\0a b\0"));
        $this->assertSame('a b', TeamsText::escape("a b\v"));
        $this->assertSame('a b', TeamsText::escape("\va b\v"));
    }

    public function test_both_tools_state_the_sign_off_rule(): void
    {
        $this->assertStringContainsString(self::SIGN_OFF_MESSAGE, $this->description('post_to_operator'));
        $this->assertStringContainsString(self::SIGN_OFF_BODY, $this->description('teams_post_message'));
    }

    public function test_sign_off_lines_after_a_line_break_are_removed_and_a_lone_sign_off_is_kept(): void
    {
        $this->assertSame('Disk is full.', $this->stripSignOff("Disk is full.\n-- Chet", 'Chet'));
        $this->assertSame('Disk is full.', $this->stripSignOff("Disk is full.\n-- chet.\n— Chet!", 'Chet'));
        $this->assertSame('-- Chet', $this->stripSignOff('-- Chet', 'Chet'));
        $this->assertSame('Disk is full. -- Chet', $this->stripSignOff('Disk is full. -- Chet', 'Chet'));

        // From the first sign-off after a line break, every trailing sign-off goes, on the same line or split across lines.
        $this->assertSame('hello', $this->stripSignOff("hello\n-- Chet -- Chet", 'Chet'));
        $this->assertSame('hello', $this->stripSignOff("hello\n--\nChet", 'Chet'));
        // A sign-off with no line break before it is kept, even when a later one is removed.
        $this->assertSame('-- Chet', $this->stripSignOff("-- Chet\n-- Chet", 'Chet'));
        // A sign-off on the same line as message text before it is kept.
        $this->assertSame('hello -- Chet', $this->stripSignOff("hello -- Chet\n-- Chet", 'Chet'));
        $this->assertSame("a\nb -- Chet", $this->stripSignOff("a\nb -- Chet", 'Chet'));
    }

    public function test_every_listed_line_break_starts_removal_and_others_do_not(): void
    {
        foreach (["\n", "\r", "\r\n", "\v", "\f", "\u{0085}", "\u{2028}", "\u{2029}"] as $break) {
            $this->assertSame('hello', $this->trimThenStrip("hello{$break}-- Chet"), json_encode($break));
        }
        foreach (["\0", "\u{00a0}", "\u{200b}", "\t", ' '] as $notBreak) {
            $this->assertSame("hello{$notBreak}-- Chet", $this->trimThenStrip("hello{$notBreak}-- Chet"), json_encode($notBreak));
        }
        // After the break, further whitespace or blank lines are allowed.
        $this->assertSame('hello', $this->trimThenStrip("hello\n \n\t\n-- Chet"));
        $this->assertSame('hello', $this->trimThenStrip("hello\n\u{00a0}-- Chet"));
    }

    public function test_after_removal_spaces_tabs_breaks_and_nul_left_at_the_end_are_removed_too(): void
    {
        $this->assertSame('Disk is full.', $this->trimThenStrip("Disk is full. \n-- Chet"));
        $this->assertSame('Disk is full.', $this->trimThenStrip("Disk is full.\t\n-- Chet"));
        $this->assertSame('hello', $this->trimThenStrip("hello\n\0\n-- Chet"));
        $this->assertSame("hello\u{00a0}", $this->trimThenStrip("hello\u{00a0}\n-- Chet"));
        $this->assertSame("hello\f", $this->trimThenStrip("hello\f\0\n-- Chet"));
    }

    public function test_a_lone_sign_off_is_kept_even_after_characters_the_trim_removes(): void
    {
        foreach (["\n", "\r", "\r\n", "\v", "\0", " \t\n"] as $lead) {
            $this->assertSame('-- Chet', $this->trimThenStrip("{$lead}-- Chet"), json_encode($lead));
        }
        // NBSP is not trimmed and is not a line break, so the sign-off is kept with it.
        $this->assertSame("\u{00a0}-- Chet", $this->trimThenStrip("\u{00a0}-- Chet"));
    }

    public function test_a_leading_character_the_trim_keeps_empties_whitespace_plus_a_sign_off(): void
    {
        foreach (["\f", "\u{0085}", "\u{2028}", "\u{2029}"] as $lead) {
            // Not empty after the trim, so the tools' empty check passes it ...
            $this->assertNotSame('', trim("{$lead}-- Chet"), json_encode($lead));
            // ... and the sign-off removal then leaves it empty.
            $this->assertSame('', $this->trimThenStrip("{$lead}-- Chet"), json_encode($lead));
        }
        $this->assertSame('', $this->trimThenStrip("\f \n\t-- Chet\n"));
        $this->assertSame('', $this->trimThenStrip("\f-- Chet -- Chet"));
        // With no sign-off nothing is removed: a lone form feed stays a form feed.
        $this->assertSame("\f", $this->trimThenStrip("\f"));
        $this->assertSame("\f\f", $this->trimThenStrip("\f\f"));
        // Other text keeps the sign-off.
        $this->assertSame("\f-- Chet x", $this->trimThenStrip("\f-- Chet x"));
    }

    public function test_a_long_run_of_line_feeds_between_pieces_of_text_still_loses_the_sign_off(): void
    {
        // Issue #8625: the old regex gave up at 19 line feeds (13 CRLF) and the strip
        // step returned its input with the sign-off; for valid UTF-8 the removal now runs.
        foreach ([19, 200, 5000] as $n) {
            $text = 'a'.str_repeat("\n", $n).'text';
            $this->assertSame($text, $this->trimThenStrip("{$text}\n-- Chet"), "{$n} line feeds");
            $text = 'a'.str_repeat("\r\n", $n).'text';
            $this->assertSame($text, $this->trimThenStrip("{$text}\r\n-- Chet"), "{$n} CRLF");
        }
        // A run at the start is not between pieces of text: the trim takes it, and the sign-off is removed.
        $this->assertSame('text', $this->trimThenStrip(str_repeat("\n", 19)."text\n-- Chet"));
    }

    public function test_long_whitespace_runs_and_repeated_sign_offs_still_lose_the_trailing_sign_off(): void
    {
        // Issue #8625: the other two causes the old sentence named, long whitespace runs
        // and repeated sign-off lines. Not every case here made the old regex give up
        // (5000 spaces and tabs did not); they pin that the removal holds on all of them.
        $spaces = 'a'.str_repeat(" \t", 2500).'text';
        $this->assertSame($spaces, $this->trimThenStrip("{$spaces}\n-- Chet"), '5000 spaces and tabs');
        $mixed = 'a'.str_repeat(" \n", 50).'text';
        $this->assertSame($mixed, $this->trimThenStrip("{$mixed}\n-- Chet"), '50 space-newline pairs');
        $afterSignOff = 'x'.str_repeat("\n", 50).'text';
        $this->assertSame($afterSignOff, $this->trimThenStrip("{$afterSignOff}\n-- Chet"));
        $this->assertSame("x\n-- Chet".str_repeat("\n", 50).'text', $this->trimThenStrip("x\n-- Chet".str_repeat("\n", 50)."text\n-- Chet"), 'a sign-off, 50 line feeds, text, a sign-off');

        // 50 sign-off lines followed by text are not trailing: they stay, and only the last one goes.
        $middle = 'text'.str_repeat("\n-- Chet", 50)."\nmore";
        $this->assertSame($middle, $this->trimThenStrip("{$middle}\n-- Chet"), '50 sign-offs, text, a sign-off');
        // A long stack of trailing sign-offs is removed whole.
        foreach ([50, 5000] as $n) {
            $this->assertSame('text', $this->trimThenStrip('text'.str_repeat("\n-- Chet", $n)), "{$n} trailing sign-offs");
            $this->assertSame('text', $this->trimThenStrip('text'.str_repeat("\r\n— chet!", $n)), "{$n} trailing em-dash sign-offs");
        }
    }

    public function test_near_miss_sign_offs_are_kept_and_edge_forms_are_removed(): void
    {
        // Issue #8625 review: each input below gives the same result as the old regex.
        // A single hyphen is not a sign-off dash.
        $this->assertSame("Hello there\n- Chet", $this->trimThenStrip("Hello there\n- Chet"));
        $this->assertSame("Hello there\n-xChet", $this->trimThenStrip("Hello there\n-xChet"));
        // "--" with no space before the name is a sign-off.
        $this->assertSame('Hello there', $this->trimThenStrip("Hello there\n--Chet"));
        // Whitespace after the dash may be a multi-byte character (NBSP, line separator).
        $this->assertSame('Hello there', $this->trimThenStrip("Hello there\n--\u{00A0}Chet"));
        $this->assertSame('Hello there', $this->trimThenStrip("Hello there\n—\u{2028}Chet"));
        // The name matches in any case even when the case-folded form has another byte
        // length: the Kelvin sign (3 bytes) matches "k" (1 byte).
        $this->assertSame('x', $this->stripSignOff("x\n-- k", "\u{212A}"));
        $this->assertSame("x\n-- k!!", $this->stripSignOff("x\n-- k!!", "\u{212A}"));
        // A "." or "!" after the name must end the message (or be followed only by sign-offs).
        $this->assertSame("Status\n-- Chet. Please call back today.", $this->trimThenStrip("Status\n-- Chet. Please call back today."));
        $this->assertSame("Status\n-- Chet! more", $this->trimThenStrip("Status\n-- Chet! more"));
        // A dash at the very end with no name is kept.
        $this->assertSame("Rebooting now\n--", $this->trimThenStrip("Rebooting now\n--"));
        $this->assertSame("ok\n—", $this->trimThenStrip("ok\n—"));
        // The name must start in the whitespace right after its dash: a dash followed by
        // other text is not a sign-off, even when the name comes later in the message.
        $this->assertSame("Thanks\n-- Team", $this->trimThenStrip("Thanks\n-- Team\n-- Chet"));
        $this->assertSame("Thanks\n--note -- Chet", $this->trimThenStrip("Thanks\n--note -- Chet"));
        $this->assertSame("Plan\n--done", $this->trimThenStrip("Plan\n--done\n-- Chet"));
        // An en dash (U+2013) is not a sign-off dash.
        $this->assertSame("Hi\n\u{2013} Chet", $this->trimThenStrip("Hi\n\u{2013} Chet"));
        // A regex character in the name matches only itself.
        $this->assertSame("x\n-- AxB", $this->stripSignOff("x\n-- AxB", 'A.B'));
        $this->assertSame('x', $this->stripSignOff("x\n-- A.B", 'A.B'));
    }

    public function test_the_name_start_terminator_and_dash_set_are_exact(): void
    {
        // Issue #8625 follow-up (#8637-#8640): each input below gives the same result as
        // the old regex. Inputs kept whole fail if the matching rule is widened; inputs
        // that are stripped fail if it is narrowed.
        // The name must start inside the whitespace right after the dash, not one
        // character past it.
        $this->assertSame("Hello\n--x Chet", $this->trimThenStrip("Hello\n--x Chet"));
        $this->assertSame("x\n--xChet", $this->trimThenStrip("x\n--xChet"));
        $this->assertSame("x\n---Chet", $this->trimThenStrip("x\n---Chet"));
        // Only "." or "!" may follow the name.
        $this->assertSame("Hi\n-- Chet?", $this->trimThenStrip("Hi\n-- Chet?"));
        $this->assertSame("Hi\n-- Chet,", $this->trimThenStrip("Hi\n-- Chet,"));
        // Only "--" and an em dash are sign-off dashes; other dash-like characters are not.
        $this->assertSame("Hi\n\u{2015} Chet", $this->trimThenStrip("Hi\n\u{2015} Chet"));
        $this->assertSame("Hi\n\u{2012} Chet", $this->trimThenStrip("Hi\n\u{2012} Chet"));
        $this->assertSame("Hi\n\u{2212} Chet", $this->trimThenStrip("Hi\n\u{2212} Chet"));
        // A name that itself starts with whitespace may begin anywhere in the run after
        // the dash, not only where the run ends.
        $this->assertSame('x', $this->stripSignOff("x\n-- Bot", ' Bot'));
        $this->assertSame('x', $this->stripSignOff("x\n--  Bot", ' Bot'));
        // The name must match where the scan stands: a later copy of the name does not
        // make an earlier dash a sign-off. In the first two rows each decoy is as long as
        // its name.
        $this->assertSame("Thanks\n-- Ops", $this->stripSignOff("Thanks\n-- Ops\n-- Bot", 'Bot'));
        $this->assertSame("Thanks\n-- Review", $this->stripSignOff("Thanks\n-- Review\n-- Helper", 'Helper'));
        // A longer decoy before the name is kept too. This row only pins that the decoy is
        // kept; it does not catch a scan that ignores where it stands.
        $this->assertSame("Thanks\n-- Reviewer", $this->stripSignOff("Thanks\n-- Reviewer\n-- Helper", 'Helper'));
        // Whitespace may sit between the name and its "." or "!".
        $this->assertSame('Hi', $this->trimThenStrip("Hi\n-- Chet .\n"));
        $this->assertSame('Hi', $this->trimThenStrip("Hi\n-- Chet\t!"));
        // r2 adjudication: each row below kills one measured survivor at e6c740de.
        // A rejected mark after whitespace is kept, like one right after the name.
        $this->assertSame("Hi\n-- Chet ;", $this->trimThenStrip("Hi\n-- Chet ;"));
        // A non-sign-off dash right before the name, or doubled, is kept.
        $this->assertSame("Hi\n\u{2013}Chet", $this->trimThenStrip("Hi\n\u{2013}Chet"));
        $this->assertSame("Hi\n\u{2013}\u{2013} Chet", $this->trimThenStrip("Hi\n\u{2013}\u{2013} Chet"));
        // A dash-like character outside Pd is kept.
        $this->assertSame("Hi\n\u{2796} Chet", $this->trimThenStrip("Hi\n\u{2796} Chet"));
        // Only the ASCII "." and "!" end a sign-off; a full-width "!" does not.
        $this->assertSame("Hi\n-- Chet\u{FF01}", $this->trimThenStrip("Hi\n-- Chet\u{FF01}"));
        // In a run of three spaces after the dash, a name that itself starts with
        // whitespace may begin at the run's third character (' Bot') or its second ('  Bot').
        $this->assertSame('x', $this->stripSignOff("x\n--   Bot", ' Bot'));
        $this->assertSame('x', $this->stripSignOff("x\n--   Bot", '  Bot'));
        // A line break may sit between the name and its ".".
        $this->assertSame('Hi', $this->stripSignOff("Hi\n-- Chet\n.", 'Chet'));
        // No other ASCII punctuation may follow the name.
        foreach (str_split('"#$%&\'()*+,-/:;<=>?@[\\]^_`{|}~') as $mark) {
            $this->assertSame("Hi\n-- Chet".$mark, $this->trimThenStrip("Hi\n-- Chet".$mark), 'terminator '.$mark);
        }
        // A single dash-punctuation character (Unicode Pd) at U+0080 or above, other than the
        // em dash, does not start a sign-off. The sweep starts at U+0080, so it does not cover
        // the ASCII hyphen-minus (U+002D, also Pd); "--" is a sign-off.
        $swept = [];
        for ($code = 0x80; $code <= 0x10FFFF; $code++) {
            $dash = mb_chr($code, 'UTF-8');
            if ($dash === false || $dash === "\u{2014}" || preg_match('/^\p{Pd}$/u', $dash) !== 1) {
                continue;
            }
            $this->assertSame("Hi\n".$dash.' Chet', $this->trimThenStrip("Hi\n".$dash.' Chet'), sprintf('dash U+%04X', $code));
            $swept[] = $code;
        }
        // The sweep must have visited at least 20 dashes, U+2013 and U+2015 among them.
        $this->assertGreaterThanOrEqual(20, count($swept), 'Pd sweep visited too few dashes');
        $this->assertContains(0x2013, $swept, 'Pd sweep did not visit U+2013');
        $this->assertContains(0x2015, $swept, 'Pd sweep did not visit U+2015');
    }

    public function test_a_failed_match_keeps_the_whole_message(): void
    {
        // Invalid UTF-8 makes every /u match fail. The strip step then returns the
        // message as it came (right-trimmed), never an empty or a cut-down one.
        $this->assertSame("\xff\n-- Chet", $this->stripSignOff("\xff\n-- Chet", 'Chet'));
        $this->assertSame("text\n-- Chet\xff", $this->stripSignOff("text\n-- Chet\xff \n", 'Chet'));
    }
}
