<?php

namespace App\Support;

/**
 * What TicketService::applyStatusWithinTransaction() did with a required status (card
 * lA3Go3Sb).
 *
 * - Moved: the status moved; one status_change row was written and the notice queued.
 * - Unchanged: the locked row already had the status passed; nothing was written.
 * - Yielded: the caller restated the status its ticket had when it read it, and someone
 *   else moved the ticket before the lock. A restatement chooses no change, so it yields
 *   to that move: nothing is written, no notice goes, and the ticket keeps the status it
 *   was moved to (ruled on the card, 02:46Z 12/12).
 */
enum StatusApplyOutcome
{
    case Moved;
    case Unchanged;
    case Yielded;

    public function moved(): bool
    {
        return $this === self::Moved;
    }
}
