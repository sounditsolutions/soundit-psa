<?php

namespace App\Services;

/**
 * An alert was not attached to a ticket, because the ticket is deleted. Thrown
 * before any write. The message holds numbers only.
 */
class AlertTicketDeletedException extends \RuntimeException
{
    public function __construct(int $alertId, int $ticketId)
    {
        parent::__construct("Alert {$alertId} was not attached: ticket {$ticketId} is deleted.");
    }
}
