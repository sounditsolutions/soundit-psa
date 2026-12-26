<?php

namespace App\Services\Cipp;

/**
 * A failed CIPP call. Beside the message, it carries what may be told to an AI
 * (App\Support\ErrorSummary::forModel()).
 */
class CippClientException extends \RuntimeException
{
    /**
     * @param  ?int  $httpStatus  the failed HTTP status, from ExecMCP or a failed message trace; any other REST failure has it on its previous exception
     * @param  ?string  $signInCode  the bare AADSTS code in CIPP's answer (CippClient::signInErrorCode())
     * @param  bool  $ownSignInFailed  the PSA got no token for CIPP's REST API
     * @param  bool  $stillLoading  CIPP answered with a queue marker (CippQueueGuard)
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
        public readonly ?int $httpStatus = null,
        public readonly ?string $signInCode = null,
        public readonly bool $ownSignInFailed = false,
        public readonly bool $stillLoading = false,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
