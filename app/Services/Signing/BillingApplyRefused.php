<?php

namespace App\Services\Signing;

use RuntimeException;

/**
 * Thrown inside an apply or restore transaction so every write rolls back.
 * For an apply, BillingApplyOnSign::afterFinal() then records the reason in a
 * billing_apply_refused row, with $detail beside it. For a restore or an admin
 * re-run nothing is recorded: the caller gets refused:<reason>.
 */
class BillingApplyRefused extends RuntimeException
{
    /** @param  array<string, string>  $detail  recorded with the reason, for the signing card */
    public function __construct(public readonly string $reason, public readonly array $detail = [])
    {
        parent::__construct($reason);
    }
}
