<?php

namespace App\Services\Cipp;

/**
 * A failed CIPP call. Beside the message, it carries what
 * App\Support\ErrorSummary::forModel() and CippToolContract::failureForModel()
 * need for the answer to an AI.
 */
class CippClientException extends \RuntimeException
{
    /**
     * @param  ?int  $httpStatus  the failed HTTP status of an ExecMCP tools/call or of a failed message trace; any other REST failure has it on its previous exception
     * @param  ?string  $signInCode  the bare AADSTS code in CIPP's answer (CippClient::signInErrorCode())
     * @param  bool  $ownSignInFailed  the PSA's token request for CIPP's REST API failed or brought no token; not set when the read deadline ended it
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
