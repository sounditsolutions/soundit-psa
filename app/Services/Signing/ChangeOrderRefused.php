<?php

namespace App\Services\Signing;

use RuntimeException;

/** A change order that cannot be made. The message is the code; $reason is the staff wording. */
class ChangeOrderRefused extends RuntimeException
{
    public readonly string $reason;

    public function __construct(string $code, string $reason, public readonly ?string $field = null)
    {
        parent::__construct($code);
        $this->reason = ucfirst($reason);
    }
}
