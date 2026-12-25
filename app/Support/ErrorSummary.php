<?php

namespace App\Support;

use App\Services\Cipp\CippClient;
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
    /** For a log line: the class, a database error's codes, and the HTTP status of a vendor or AI call. */
    public static function of(\Throwable $e): string
    {
        $status = self::httpStatus($e);

        return TriagePipeline::describeError($e).($status ? " HTTP {$status}" : '');
    }

    /** For the AI in triage: what it is told when a tool failed. */
    public static function forModel(string $tool, \Throwable $e): string
    {
        $status = self::httpStatus($e);

        return "{$tool} failed. Kind: ".self::kind($e, $status).'.'.($status ? " HTTP status: {$status}." : '').' This is not an empty result.';
    }

    /** @return 'not found'|'timed out'|'refused'|'other' */
    private static function kind(\Throwable $e, ?int $status): string
    {
        return match (true) {
            self::timedOut($e), in_array($status, [408, 504], true) => 'timed out',
            in_array($status, [404, 410], true) => 'not found',
            in_array($status, [401, 403, 429], true) => 'refused',
            default => 'other',
        };
    }

    private static function httpStatus(\Throwable $e): ?int
    {
        for (; $e; $e = $e->getPrevious()) {
            $status = match (true) {
                $e instanceof NinjaClientException, $e instanceof LevelClientException => $e->getHttpStatus(),
                $e instanceof TacticalClientException => $e->statusCode(),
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
