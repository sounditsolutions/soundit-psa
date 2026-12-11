<?php

namespace Tests\Support;

use App\Models\Ticket;
use App\Support\RequiredTicketStatus;

/**
 * Card lA3Go3Sb: the staff write verbs require a ticket `status`. Tests written before
 * that requirement, and not about status, call through this so their calls take the new
 * shape without changing what they assert: an existing ticket's CURRENT status is restated
 * ("no change"; on a resolved or closed ticket too, as ruled on the card), and a
 * ticket-creating verb passes `new` (born new, no move).
 * An explicit `status` in the arguments is never overridden. The required-status tests
 * themselves never use this.
 */
trait RestatesTicketStatus
{
    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function withCurrentTicketStatus(string $verb, array $arguments): array
    {
        if (! in_array($verb, RequiredTicketStatus::VERBS, true) || array_key_exists(RequiredTicketStatus::PARAMETER, $arguments)) {
            return $arguments;
        }

        if (in_array($verb, ['create_ticket', 'create_ticket_from_email', 'create_ticket_from_call'], true)) {
            return $arguments + [RequiredTicketStatus::PARAMETER => 'new'];
        }

        $ticketId = $arguments['ticket_id'] ?? null;
        $status = is_numeric($ticketId) ? Ticket::query()->whereKey((int) $ticketId)->value('status') : null;
        $value = $status instanceof \BackedEnum ? $status->value : $status;

        if (! is_string($value)) {
            return $arguments;
        }

        return $arguments + [RequiredTicketStatus::PARAMETER => $value];
    }
}
