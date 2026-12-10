<?php

namespace App\Services\Signing;

use RuntimeException;

/**
 * Thrown inside an apply or restore transaction so every write rolls back.
 * For an apply, BillingApplyOnSign::afterFinal() then records the reason in a
 * billing_apply_refused row. For a restore (the restore_* reasons), nothing is
 * recorded: restore() returns refused:<reason> to its caller.
 */
class BillingApplyRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
