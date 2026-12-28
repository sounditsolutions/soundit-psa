<?php

namespace App\Support;

use App\Services\Cipp\CippClient;
use App\Services\Cipp\CippClientException;
use App\Services\Level\LevelClientException;
use App\Services\Ninja\NinjaClientException;
use App\Services\Tactical\TacticalClientException;
use App\Services\Triage\TriagePipeline;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;

/**
 * What may be said about an error without its text, which can hold names,
 * addresses, or part of a vendor's answer.
 */
final class ErrorSummary
{
    /** CIPP's answer holds a Microsoft sign-in code. Whose sign-in it is about is not known here. */
    private const CIPP_REPORTED = 'sign-in error reported by CIPP';

    /** The PSA's token request for CIPP's REST API failed, or its answer held no token. One that the read deadline ended is not this kind. */
    private const CIPP_SIGN_IN = "the PSA's own sign-in to CIPP failed";

    /** For a log line: the class, a database error's codes, and the HTTP status of a vendor or AI call. */
    public static function of(\Throwable $e): string
    {
        $status = self::httpStatus($e);

        return TriagePipeline::describeError($e).($status ? " HTTP {$status}" : '');
    }

    /** For an AI: what it is told when a tool failed. Only a sign-in error that CIPP reported adds its bare code. */
    public static function forModel(string $tool, \Throwable $e): string
    {
        $status = self::httpStatus($e);
        $kind = self::kind($e, $status);
        $code = $kind === self::CIPP_REPORTED ? self::cippFailure($e)->signInCode : null;

        return "{$tool} failed. Kind: {$kind}.".($status ? " HTTP status: {$status}." : '').($code ? " Code: {$code}." : '').' This is not an empty result.';
    }

    /** One of a closed list: the two CIPP kinds above, not found, timed out, refused, other. */
    private static function kind(\Throwable $e, ?int $status): string
    {
        $cipp = self::cippFailure($e);

        return match (true) {
            $cipp?->ownSignInFailed === true => self::CIPP_SIGN_IN,
            $cipp?->signInCode !== null => self::CIPP_REPORTED,
            self::timedOut($e), in_array($status, [408, 504], true) => 'timed out',
            in_array($status, [404, 410], true) => 'not found',
            in_array($status, [401, 403, 429], true) => 'refused',
            default => 'other',
        };
    }

    private static function cippFailure(\Throwable $e): ?CippClientException
    {
        for (; $e; $e = $e->getPrevious()) {
            if ($e instanceof CippClientException) {
                return $e;
            }
        }

        return null;
    }

    private static function httpStatus(\Throwable $e): ?int
    {
        for (; $e; $e = $e->getPrevious()) {
            $status = match (true) {
                $e instanceof NinjaClientException, $e instanceof LevelClientException => $e->getHttpStatus(),
                $e instanceof TacticalClientException => $e->statusCode(),
                $e instanceof CippClientException => $e->httpStatus,
                $e instanceof RequestException => $e->getResponse()?->getStatusCode(),
                default => null,
            };
            if ($status) {
                return $status;
            }
        }

        return null;
    }

    private static function timedOut(\Throwable $e): bool
    {
        for (; $e; $e = $e->getPrevious()) {
            if (CippClient::isDeadlineFailure($e)
                || (($e instanceof ConnectException || $e instanceof RequestException)
                    && ($e->getHandlerContext()['errno'] ?? null) === CURLE_OPERATION_TIMEDOUT)) {
                return true;
            }
        }

        return false;
    }
}
