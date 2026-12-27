<?php

namespace App\Http\Controllers\Concerns;

use Closure;
use Illuminate\Database\DeadlockException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use PDOException;
use RuntimeException;

/** Runs a vendor or vendor contact save for a web form or button, and answers when it does not go through. */
trait SendsVendorSavesBack
{
    /**
     * Send a refusal to the page the form or button is on, whatever the Referer says. With $bag, the
     * page shows it from that error bag.
     *
     * A lock wait timeout and a deadlock are answered on the same page. The save is one transaction, so
     * nothing of it is stored. Any other database error stays an error: it may have come from the commit,
     * and then nobody knows whether the save is stored.
     *
     * A database exception's message can hold the submitted address. So it is never logged, rethrown or kept
     * as a previous exception here.
     */
    private function orBackTo(string $url, Closure $save, ?string $bag = null): mixed
    {
        try {
            return $save();
        } catch (ValidationException $e) {
            throw $e->errorBag($bag ?? $e->errorBag)->redirectTo($url);
        } catch (PDOException $e) {
            // Each nested transaction wraps a concurrency error, such as a timeout or deadlock, in an exception that
            // has no codes of its own.
            for ($cause = $e; $cause instanceof DeadlockException; $cause = $cause->getPrevious());
            $code = $cause?->getCode();
            $driverCode = $cause->errorInfo[1] ?? null;
        }

        // MariaDB: 1205 is a lock wait timeout, 1213 a deadlock.
        if (! in_array($driverCode, [1205, 1213], true)) {
            throw new RuntimeException("A vendor save met a database error (code {$code}, driver code {$driverCode}).");
        }

        Log::warning('[Vendors] Vendor save stopped by a lock', ['sqlstate' => $code, 'driver_code' => $driverCode]);
        $message = 'Nothing was saved. Another change was in progress at the same time. Send it again.';

        throw new HttpResponseException($bag === null
            ? redirect($url)->withInput()->with('error', $message)
            : redirect($url)->withErrors(['save' => $message], $bag));
    }
}
