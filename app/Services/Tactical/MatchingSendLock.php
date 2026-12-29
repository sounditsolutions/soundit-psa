<?php

namespace App\Services\Tactical;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * One matching run_command or run_script at a time, for sends through the action bus
 * (TacticalActionService). The bus builds the key. A script started with
 * TacticalClient::runScriptAsync() does not go through the bus and takes no lock.
 *
 *   held        this request has the lock and may go on to its checks and its send
 *   busy        another request has it
 *   unavailable the cache threw, so nobody knows whether another request has it
 */
final class MatchingSendLock
{
    public const HELD = 'held';

    public const BUSY = 'busy';

    public const UNAVAILABLE = 'unavailable';

    /**
     * The lock ends by itself after this many seconds, which is what frees it when a request
     * dies. It must be longer than one send can wait: a command waits at most 45 seconds
     * (TacticalClient::CMD_TIMEOUT_CAP_S), a script run has 55 in all (SCRIPT_BUDGET_S), and a
     * scheduled command waits its own timeout plus 10, so at most 40. The time to look up the
     * host name can come on top of these. The refusal texts name this number.
     */
    public const SECONDS = 90;

    private bool $finished = false;

    private function __construct(
        private readonly string $key,
        public readonly string $state,
        private readonly ?Lock $lock,
    ) {}

    /** Never throws. Only the class of a cache error is logged. */
    public static function take(string $key): self
    {
        $lock = null;
        try {
            $lock = Cache::lock($key, self::SECONDS);

            return new self($key, $lock->get() ? self::HELD : self::BUSY, $lock);
        } catch (\Throwable $e) {
            self::logClass('[Tactical] matching-send lock could not be taken', $e);
            // The store may have written the lock before it threw. Nothing is sent under it.
            try {
                $lock?->release();
            } catch (\Throwable) {
            }

            return new self($key, self::UNAVAILABLE, null);
        }
    }

    public function isHeld(): bool
    {
        return $this->state === self::HELD && ! $this->finished;
    }

    /** Whether this lock, not yet given back, is the one for $key. */
    public function isFor(string $key): bool
    {
        return $this->key === $key && ! $this->finished;
    }

    /** After this, release() does nothing and the lock ends by itself. */
    public function keepUntilItEnds(): void
    {
        $this->finished = true;
    }

    /**
     * Give the lock back. Laravel compares the owner first, so a lock that had ended and was
     * taken by another request before that stays with that request. The file store compares
     * and deletes in two steps. Never throws.
     */
    public function release(): void
    {
        if (! $this->isHeld()) {
            return;
        }
        $this->finished = true;
        try {
            $this->lock?->release();
        } catch (\Throwable $e) {
            self::logClass('[Tactical] matching-send lock could not be given back', $e);
        }
    }

    private static function logClass(string $message, \Throwable $e): void
    {
        try {
            Log::warning($message, ['exception' => $e::class]);
        } catch (\Throwable) {
            // A log that cannot be written must not change the result of a send.
        }
    }
}
