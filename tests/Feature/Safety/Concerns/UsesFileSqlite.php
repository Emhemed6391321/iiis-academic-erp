<?php

namespace Tests\Feature\Safety\Concerns;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * File-based SQLite for tests that need real concurrency / locking / trigger / rehearsal behaviour
 * (the default test database is :memory:, which cannot be shared between connections).
 *
 * Usage: call $this->bootFileSqlite() in setUp() (after parent::setUp()) and $this->tearDownFileSqlite() in tearDown().
 * The development database file is never touched: a throw-away file in the system temp dir is used.
 */
trait UsesFileSqlite
{
    protected ?string $sqliteFile = null;

    protected function bootFileSqlite(bool $migrate = true): string
    {
        $this->sqliteFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'iiis_test_' . uniqid('', true) . '.sqlite';
        touch($this->sqliteFile);

        config([
            'database.connections.sqlite.database' => $this->sqliteFile,
            'database.connections.sqlite.transaction_mode' => 'IMMEDIATE',
        ]);
        DB::purge('sqlite');

        if ($migrate) {
            Artisan::call('migrate', ['--force' => true]);
        }

        return $this->sqliteFile;
    }

    protected function tearDownFileSqlite(): void
    {
        DB::disconnect('sqlite');
        if ($this->sqliteFile) {
            foreach (['', '-wal', '-shm'] as $suffix) {
                @unlink($this->sqliteFile . $suffix);
            }
        }
        $this->sqliteFile = null;
    }

    /** Open an independent raw PDO connection to the same file (simulates a second writer). */
    protected function openSecondConnection(): \PDO
    {
        $pdo = new \PDO('sqlite:' . $this->sqliteFile);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('pragma busy_timeout=5000');

        return $pdo;
    }
}
