<?php

namespace App\Services\Huntress;

/**
 * No ticket was made for a Huntress incident: the client found for it, by this run
 * or by an earlier one, is removed. Nothing was written.
 * It holds the number of that client and no text from the incident.
 */
class HuntressIncidentRefusedException extends \RuntimeException
{
    public function __construct(public readonly int $clientId)
    {
        parent::__construct('The client found for this incident is not available any more.');
    }
}
