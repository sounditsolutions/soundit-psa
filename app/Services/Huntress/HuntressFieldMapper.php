<?php

namespace App\Services\Huntress;

use App\Enums\TicketPriority;
use App\Models\Ticket;
use App\Services\T2T\T2TFieldMapper;
use App\Support\CheckOutput;

class HuntressFieldMapper
{
    /**
     * Map Huntress incident severity string to a TicketPriority.
     *
     * Huntress titles follow: "(CRITICAL|HIGH|LOW) - Incident on $agent ($org)"
     * CRITICAL → P1, HIGH → P2, LOW → P3 (not P4 — security findings need 24h SLA).
     */
    public static function severityToTicketPriority(string $severity): TicketPriority
    {
        return match (strtoupper(trim($severity))) {
            'CRITICAL' => TicketPriority::P1,
            'HIGH' => TicketPriority::P2,
            'LOW' => TicketPriority::P3,
            default => TicketPriority::P2, // Default to P2 for unknown severity
        };
    }

    /**
     * The CW-format ticket the Huntress caller gets, with any check output cut from the
     * description. The description is null when only the stored HTML has the label, because the
     * output cannot then be found in the plain text. The ticket itself is not changed.
     */
    public static function ticketToCwFormat(Ticket $ticket): array
    {
        $description = $ticket->description;

        if (CheckOutput::isIn($description)) {
            $description = CheckOutput::cut($description);
        } elseif (CheckOutput::isIn($ticket->description_html)) {
            $description = null;
        }

        return array_replace(T2TFieldMapper::ticketToCwFormat($ticket), ['initialDescription' => $description]);
    }
}
