<?php

namespace App\Support;

/**
 * Thrown inside a write transaction when the required status (card lA3Go3Sb) is no
 * longer an allowed move from the ticket's current status, so the whole write rolls
 * back. The message is the plain-words refusal the caller returns.
 */
final class TicketStatusMoveRefused extends \RuntimeException {}
