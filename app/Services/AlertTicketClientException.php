<?php

namespace App\Services;

/**
 * An alert was not attached to a ticket, because the two belong to different
 * clients. Thrown before any write. The message holds numbers only.
 */
class AlertTicketClientException extends \RuntimeException
{
    public function __construct(int $alertId, int $ticketId)
    {
        parent::__construct("Alert {$alertId} and ticket {$ticketId} belong to different clients.");
    }
}
