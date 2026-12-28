<?php

namespace App\Http\Controllers\Portal\Concerns;

use App\Models\Person;
use App\Models\Ticket;

/** Who may see a ticket in the portal: one check for the ticket page and for the ticket's files. */
trait ChecksPortalTicketAccess
{
    /** The status a refusal answers on the ticket page, or null when the person may see the ticket. */
    private function portalTicketRefusal(Ticket $ticket, int $clientId, Person $person): ?int
    {
        if ($ticket->isUnverifiedContactIntake()) {
            return 404;
        }

        if ($ticket->client_id !== $clientId) {
            return 403;
        }

        if (! $person->company_wide_access && $ticket->contact_id !== $person->id) {
            return 403;
        }

        return null;
    }
}
