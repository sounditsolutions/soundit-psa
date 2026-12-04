<?php

namespace Tests\Feature\Signals;

use App\Services\Chet\OperatorBridgeToolExecutor;
use App\Services\Chet\OperatorBridgeTools;
use App\Services\Technician\Notify\TeamsText;
use Tests\TestCase;

/**
 * Card 2197PDm2 (F1 item 6): the whitespace and sign-off sentences in the
 * post_to_operator and teams_post_message descriptions, pinned to the code they
 * describe (TeamsText::escape and the executor's sign-off removal).
 */
class OperatorBridgeDescriptionClaimsTest extends TestCase
{
    private const WHITESPACE = 'runs of two or more spaces, tabs or line breaks become one space, and spaces, tabs and line breaks at the ends are removed.';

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
    }

    public function test_both_tools_state_the_sign_off_rule(): void
    {
        $this->assertStringContainsString(
            'Only sign-off lines that follow a line break are removed, so a message consisting only of one sign-off line keeps it.',
            $this->description('post_to_operator'),
        );
        $this->assertStringContainsString(
            'Only sign-off lines that follow a line break are removed, so a body consisting only of one sign-off line keeps it.',
            $this->description('teams_post_message'),
        );
    }

    public function test_sign_off_lines_after_a_line_break_are_removed_and_a_lone_sign_off_is_kept(): void
    {
        $this->assertSame('Disk is full.', $this->stripSignOff("Disk is full.\n-- Chet", 'Chet'));
        $this->assertSame('Disk is full.', $this->stripSignOff("Disk is full.\n-- chet.\n— Chet!", 'Chet'));
        $this->assertSame('-- Chet', $this->stripSignOff('-- Chet', 'Chet'));
        $this->assertSame('Disk is full. -- Chet', $this->stripSignOff('Disk is full. -- Chet', 'Chet'));
    }
}
