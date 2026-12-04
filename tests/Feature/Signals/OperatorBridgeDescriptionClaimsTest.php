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
 * form-feed and sign-off inputs the ruling names.
 */
class OperatorBridgeDescriptionClaimsTest extends TestCase
{
    private const WHITESPACE = 'runs of two or more spaces, tabs, line feeds, carriage returns, vertical tabs or form feeds become one space (a CRLF line break is two characters, so even a single one becomes a space, while a single LF line break is kept), and spaces, tabs, line feeds, carriage returns and vertical tabs at the ends are removed.';

    private const SIGN_OFF_MESSAGE = 'Removal begins at a line break that is followed directly by a sign-off, and from there the trailing sign-offs are removed. A sign-off with no line break before it, or on the same line as message text before it, is kept, so a message consisting only of one sign-off keeps it.';

    private const SIGN_OFF_BODY = 'Removal begins at a line break that is followed directly by a sign-off, and from there the trailing sign-offs are removed. A sign-off with no line break before it, or on the same line as body text before it, is kept, so a body consisting only of one sign-off keeps it.';

    private function description(string $tool): string
    {
        return (string) collect(OperatorBridgeTools::definitions())->firstWhere('name', $tool)['description'];
    }

    private function stripSignOff(string $message, string $actorName): string
    {
        $method = new \ReflectionMethod(OperatorBridgeToolExecutor::class, 'stripTrailingPersonaSignatures');

        return $method->invoke(app(OperatorBridgeToolExecutor::class), $message, $actorName);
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
}
