<?php

namespace App\Services\Mcp;

use App\Support\RequiredTicketStatus;

/**
 * list_ticket_statuses — READ-ONLY (card lA3Go3Sb). Every ticket status with its value,
 * label, definition and allowed next statuses. The text comes from the one definitions
 * source (TicketStatus::definition() through RequiredTicketStatus), the same text the
 * required `status` parameter on the staff write verbs carries.
 */
final class ListTicketStatusesTool
{
    public const NAME = 'list_ticket_statuses';

    /** @return array<string, mixed> */
    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'description' => 'READ-ONLY. Every ticket status with its value, label, definition and allowed_transitions (the statuses a ticket in that status may move to). resolved and closed carry set_only_by: close_ticket. The write verbs that require a status take '
                .implode(', ', RequiredTicketStatus::values())
                .'; '.RequiredTicketStatus::TERMINAL_SENTENCE
                .' Waiting on someone on our side, such as the owner, is in_progress plus assign_ticket to that person, never a status. Takes no arguments. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => (object) [],
                'required' => [],
            ],
        ];
    }

    /** @return array{statuses: list<array<string, mixed>>, choosable_on_write_verbs: list<string>, terminal_rule: string, write_verbs: list<string>} */
    public function execute(): array
    {
        return [
            'statuses' => RequiredTicketStatus::catalog(),
            'choosable_on_write_verbs' => RequiredTicketStatus::values(),
            'terminal_rule' => RequiredTicketStatus::TERMINAL_SENTENCE,
            'write_verbs' => RequiredTicketStatus::VERBS,
        ];
    }
}
