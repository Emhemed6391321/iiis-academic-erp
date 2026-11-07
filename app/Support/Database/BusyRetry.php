<?php

namespace App\Support\Database;

use Closure;
use Throwable;

/**
 * Replays a unit of work when the database reports "busy / locked" (SQLite single-writer). Up to three replays with
 * jittered delays of about 50, 150 and 400 ms, then RetryLaterException (503 retry_later). Shared with feature 005.
 * Unique-key collisions are NOT handled here: they go through SerialNumberAllocator::withRetry (feature 001).
 */
final class BusyRetry
{
    /** Base delays in milliseconds before replay 1, 2 and 3. */
    public const DELAYS_MS = [50, 150, 400];

    /** @var (Closure(int): void)|null test hook replacing the real sleep (receives microseconds) */
    public static ?Closure $sleeper = null;

    /**
     * @template T
     *
     * @param  Closure(): T  $work  must be safe to replay (own transaction inside)
     * @return T
     *
     * @throws RetryLaterException
     */
    public static function run(Closure $work): mixed
    {
        $last = null;
        for ($attempt = 0; $attempt <= count(self::DELAYS_MS); $attempt++) {
            try {
                return $work();
            } catch (Throwable $e) {
                if (! self::isBusy($e)) {
                    throw $e;
                }
                $last = $e;
                if ($attempt < count(self::DELAYS_MS)) {
                    self::pause(self::DELAYS_MS[$attempt]);
                }
            }
        }

        throw new RetryLaterException(previous: $last);
    }

    public static function isBusy(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            $message = strtolower($cause->getMessage());
            if (str_contains($message, 'database is locked') || str_contains($message, 'database table is locked')
                || str_contains($message, 'database schema is locked') || str_contains($message, 'sqlstate[hy000]: general error: 5 ')
                || str_contains($message, 'deadlock') || str_contains($message, 'lock wait timeout')) {
                return true;
            }
        }

        return false;
    }

    private static function pause(int $baseMs): void
    {
        $micro = (int) (($baseMs + random_int(0, (int) ($baseMs / 2))) * 1000);
        if (self::$sleeper !== null) {
            (self::$sleeper)($micro);

            return;
        }
        usleep($micro);
    }
}
