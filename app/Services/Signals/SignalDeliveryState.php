<?php

namespace App\Services\Signals;

use App\Models\SignalDelivery;
use App\Models\SignalDestination;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class SignalDeliveryState
{
    public const TERMINAL_STATUSES = ['acked', 'suppressed', 'timed_out', 'failed'];

    /** The fixed text for a failed call: a status number, with its standard words if it has any, 'connect failed' or the fallback. */
    public static function safeFailureMessage(\Throwable|string $error, string $fallback): string
    {
        if ($error instanceof ConnectException) {
            return 'connect failed';
        }

        $message = trim($error instanceof \Throwable ? $error->getMessage() : $error);
        if ($message === 'connect failed') {
            return $message;
        }

        // The number is kept. The words beside it are the standard ones, if the number has any.
        if (preg_match('/^HTTP\s+(\d{3})(?:\s|$)/', $message, $match) === 1) {
            return trim("HTTP {$match[1]} ".(Response::$statusTexts[(int) $match[1]] ?? ''));
        }

        return $fallback;
    }

    public static function markDelivered(SignalDestination $destination, SignalDelivery $delivery): void
    {
        $now = now();

        $delivery->forceFill([
            'status' => 'delivered',
            'delivered_at' => $now,
            'error' => null,
        ])->save();

        $destination->forceFill([
            'last_delivery_at' => $now,
            'last_delivery_status' => 'delivered',
            'last_error' => null,
        ])->save();
    }

    public static function markFailed(SignalDestination $destination, SignalDelivery $delivery, string $error): void
    {
        $now = now();
        $error = Str::limit($error, 500, '');

        $delivery->forceFill([
            'status' => 'failed',
            'error' => $error,
        ])->save();

        $destination->forceFill([
            'last_delivery_at' => $now,
            'last_delivery_status' => 'failed',
            'last_error' => $error,
        ])->save();
    }

    public static function markSuppressed(SignalDelivery $delivery, string $reason): void
    {
        $delivery->forceFill([
            'status' => 'suppressed',
            'error' => $reason,
        ])->save();
    }
}
