<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;

/**
 * The only place that knows about WAL checkpoints: a no-op unless the connection is SQLite, and never inside a transaction.
 * PASSIVE never waits for readers or writers, so it cannot block the live site.
 */
final class WalCheckpoint
{
    public static function passive(): bool
    {
        if (DB::getDriverName() !== 'sqlite' || DB::transactionLevel() > 0) {
            return false;
        }
        DB::statement('PRAGMA wal_checkpoint(PASSIVE)');

        return true;
    }
}
