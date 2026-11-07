<?php

/**
 * Router script for `php -S ... tests/Load/server_router.php`, used ONLY by the 004 load harness (marks_load.php starts it).
 * It serves the application exactly like public/index.php, with three harness-only additions that live outside app/:
 *   - refuses to start unless LOAD_DB passes LoadGuard and the framework is really bound to that file;
 *   - counts every SQLite busy back-off of BusyRetry (one line per replay) in <LOAD_STATE_DIR>/busy.log;
 *   - scenario S5: when <LOAD_STATE_DIR>/control.json holds {"audit_fail_pct": N}, MarksAuditor::recordMany throws for N% of calls.
 * Production code is not modified.
 */

require_once __DIR__ . '/LoadGuard.php';

use Tests\Load\LoadGuard;

$root = dirname(__DIR__, 2);
$uri = urldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
$static = $root . '/public' . $uri;
if ($uri !== '/' && is_file($static) && ! str_ends_with($static, '.php')) {
    return false; // let the built-in server send assets
}

try {
    $db = LoadGuard::check((string) getenv('LOAD_DB'), getenv('LOAD_COPY_FLAG') === '1');
} catch (RuntimeException $e) {
    http_response_code(500);
    exit($e->getMessage());
}

define('LARAVEL_START', microtime(true));
require $root . '/vendor/autoload.php';
/** @var Illuminate\Foundation\Application $app */
$app = require_once $root . '/bootstrap/app.php';

// config/database.php asks for BEGIN IMMEDIATE ('transaction_mode'), but Laravel only honours that on PHP >= 8.4 (production runs 8.5).
// On an older local PHP every transaction would be DEFERRED and read->write upgrades fail instantly with "database is locked",
// a result production would never show. Emulate the IMMEDIATE behaviour: take the write lock with the first statement of
// each outermost transaction (a no-op DELETE acquires the RESERVED lock and honours busy_timeout).
if (PHP_VERSION_ID < 80400) {
    class HarnessSQLiteConnection extends Illuminate\Database\SQLiteConnection
    {
        protected function executeBeginTransactionStatement()
        {
            $this->getPdo()->beginTransaction();
            $this->getPdo()->exec('delete from "migrations" where 0');
        }
    }
    Illuminate\Database\Connection::resolverFor('sqlite', fn ($pdo, $database, $prefix, $config) => new HarnessSQLiteConnection($pdo, $database, $prefix, $config));
}

$stateDir = (string) getenv('LOAD_STATE_DIR');
$app->booted(function () use ($app, $db, $stateDir): void {
    $bound = str_replace('\\', '/', (string) Illuminate\Support\Facades\DB::connection()->getDatabaseName());
    if (strtolower($bound) !== strtolower($db)) {
        http_response_code(500);
        exit('Load harness: framework bound to a different database than LOAD_DB.');
    }
});

App\Support\Database\BusyRetry::$sleeper = static function (int $micro) use ($stateDir): void {
    if ($stateDir !== '') {
        @file_put_contents($stateDir . '/busy.log', "1\n", FILE_APPEND | LOCK_EX);
    }
    usleep($micro);
};

$app->extend(App\Contracts\Marks\MarksAuditor::class, function (App\Contracts\Marks\MarksAuditor $real) use ($stateDir) {
    $pct = 0;
    if ($stateDir !== '' && is_file($stateDir . '/control.json')) {
        $pct = (int) (json_decode((string) @file_get_contents($stateDir . '/control.json'), true)['audit_fail_pct'] ?? 0);
    }
    if ($pct <= 0) {
        return $real;
    }

    return new class($real, $pct, $stateDir) implements App\Contracts\Marks\MarksAuditor
    {
        public function __construct(private App\Contracts\Marks\MarksAuditor $real, private int $pct, private string $dir) {}

        public function record(App\Services\Audit\AuditRecord $record): int
        {
            return $this->real->record($record);
        }

        public function recordMany(array $records): array
        {
            if (random_int(1, 100) <= $this->pct) {
                @file_put_contents($this->dir . '/injected.log', "1\n", FILE_APPEND | LOCK_EX);
                throw new RuntimeException('load-harness injected audit failure');
            }

            return $this->real->recordMany($records);
        }
    };
});

$app->handleRequest(Illuminate\Http\Request::capture());
