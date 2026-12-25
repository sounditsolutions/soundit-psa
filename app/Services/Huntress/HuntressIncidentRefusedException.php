<?php

namespace App\Services\Huntress;

/**
 * No ticket was made for a Huntress incident: the client found for it is removed,
 * or was found by an earlier run and is not found any more. Nothing was written.
 * The message holds no text from the incident.
 */
class HuntressIncidentRefusedException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The client found for this incident is not available any more.');
    }
}
