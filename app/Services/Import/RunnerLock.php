<?php

namespace App\Services\Import;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * One import runs at a time, whether started from the command line or from a web slice. The lock is a single row in
 * import_runtime_locks claimed by compare-and-set (insert, or update only while the row is free or its heartbeat is
 * dead) so it works on SQLite without row locks. A holder that stops heartbeating for heartbeat_dead_seconds loses it.
 */
class RunnerLock
{
    public const KEY = 'import';

    /** @return string|null the holder's token, or null when somebody else holds a live lock */
    public function acquire(?int $batchId, string $holder): ?string
    {
        $token = bin2hex(random_bytes(16));
        $now = now()->format('Y-m-d H:i:s');
        $row = ['token' => $token, 'batch_id' => $batchId, 'heartbeat_at' => $now, 'holder' => $holder];

        try {
            DB::table('import_runtime_locks')->insert(['key' => self::KEY] + $row);

            return $token;
        } catch (UniqueConstraintViolationException) {
            $dead = now()->subSeconds((int) config('import.heartbeat_dead_seconds', 120))->format('Y-m-d H:i:s');
            $claimed = DB::table('import_runtime_locks')->where('key', self::KEY)
                ->where(fn ($q) => $q->whereNull('token')->orWhereNull('heartbeat_at')->orWhere('heartbeat_at', '<', $dead))
                ->update($row);

            return $claimed === 1 ? $token : null;
        }
    }

    /** False when the token no longer owns the lock (it was reclaimed): the runner must stop. */
    public function heartbeat(string $token): bool
    {
        return DB::table('import_runtime_locks')->where('key', self::KEY)->where('token', $token)
            ->update(['heartbeat_at' => now()->format('Y-m-d H:i:s')]) === 1;
    }

    /** Frees the lock only if this token still owns it. */
    public function release(string $token): void
    {
        DB::table('import_runtime_locks')->where('key', self::KEY)->where('token', $token)->delete();
    }

    public function holder(): ?string
    {
        return DB::table('import_runtime_locks')->where('key', self::KEY)->value('holder');
    }
}
