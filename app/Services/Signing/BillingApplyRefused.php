<?php

namespace App\Services\Signing;

use RuntimeException;

/**
 * Thrown inside the apply transaction so every write rolls back; the reason
 * code is then recorded in its own billing_apply_refused row.
 */
class BillingApplyRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
