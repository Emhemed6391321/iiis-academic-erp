<?php

/*
 | Multi-process serial-number proof (feature 006 T047 / SC-002): 8 processes x 25 documents against ONE SQLite file in WAL mode.
 | Expect: 200 rows, zero duplicate serial labels, zero "database is locked".
 |
 | NEVER point it at a real database. Prepare a throw-away copy first:
 |   DB_DATABASE=<scratch>/concurrent.sqlite php artisan migrate --force
 |   php tests/scripts/concurrent_issue.php --db=<scratch>/concurrent.sqlite [--procs=8] [--each=25]
 | The script refuses a file that already holds issued_documents rows unless --allow-existing is given, and sets
 | DB_FOREIGN_KEYS=false for the workers because it inserts placeholder branch/student/user ids (it only measures the serial counter).
 */

use App\Models\DocumentType;
use App\Services\Documents\DocumentSerialAssigner;

$root = dirname(__DIR__, 2);
$opts = getopt('', ['db:', 'procs::', 'each::', 'worker', 'allow-existing']);
$db = $opts['db'] ?? null;
if ($db === null || ! is_file($db)) {
    fwrite(STDERR, "usage: php tests/scripts/concurrent_issue.php --db=<migrated sqlite file>\n");
    exit(2);
}

putenv('DB_CONNECTION=sqlite');
putenv('DB_DATABASE=' . $db);
putenv('DB_FOREIGN_KEYS=false');
$_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = $db;
$_ENV['DB_FOREIGN_KEYS'] = $_SERVER['DB_FOREIGN_KEYS'] = 'false';

require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';

/*
 | config/database.php asks for BEGIN IMMEDIATE, but Laravel only honours `transaction_mode` on PHP >= 8.4 (production runs 8.5).
 | On an older local PHP the same behaviour is emulated here so the rehearsal measures what production does.
 */
if (version_compare(PHP_VERSION, '8.4.0', '<')) {
    Illuminate\Database\Connection::resolverFor('sqlite', function ($connection, $database, $prefix, $config) {
        return new class($connection, $database, $prefix, $config) extends Illuminate\Database\SQLiteConnection {
            protected function executeBeginTransactionStatement()
            {
                // PDO (< 8.4) must own the BEGIN; a header write right after it takes the write lock exactly as BEGIN IMMEDIATE would
                $this->getPdo()->beginTransaction();
                $this->getPdo()->exec('PRAGMA user_version = 0');
            }
        };
    });
}
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$pdo = Illuminate\Support\Facades\DB::connection()->getPdo();

if (isset($opts['worker'])) {
    $each = (int) ($opts['each'] ?? 25);
    $pdo->exec('PRAGMA busy_timeout=10000');
    $type = DocumentType::query()->where('code', 'TRANSFER_PASS_FORM')->firstOrFail();
    $assigner = app(DocumentSerialAssigner::class);
    $errors = 0;
    for ($i = 0; $i < $each; $i++) {
        try {
            $assigner->allocate($type, 2026, ['branch_id' => 1, 'student_id' => 1, 'academic_year_id' => 1, 'issued_by' => 1]);
        } catch (Throwable $e) {
            $errors++;
            fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
        }
    }
    exit($errors === 0 ? 0 : 1);
}

if (! isset($opts['allow-existing']) && Illuminate\Support\Facades\DB::table('issued_documents')->count() > 0) {
    fwrite(STDERR, "refusing: the file already has issued_documents rows (use a fresh migrated copy)\n");
    exit(2);
}
$pdo->exec('PRAGMA journal_mode=WAL');

$procs = (int) ($opts['procs'] ?? 8);
$each = (int) ($opts['each'] ?? 25);
$handles = [];
for ($p = 0; $p < $procs; $p++) {
    $cmd = [PHP_BINARY, __FILE__, '--worker', '--db=' . $db, '--each=' . $each];
    $handles[] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $handles[$p] = [$handles[$p], $pipes];
}
$failed = 0;
$locked = 0;
foreach ($handles as [$h, $pipes]) {
    $err = stream_get_contents($pipes[2]);
    stream_get_contents($pipes[1]);
    if (proc_close($h) !== 0) {
        $failed++;
    }
    $locked += substr_count(strtolower($err), 'database is locked');
    if (trim($err) !== '') {
        fwrite(STDERR, mb_substr(trim($err), 0, 400) . "\n");
    }
}

$total = Illuminate\Support\Facades\DB::table('issued_documents')->count();
$distinct = Illuminate\Support\Facades\DB::table('issued_documents')->distinct()->count('serial_label');
printf("processes=%d each=%d rows=%d distinct=%d failed_workers=%d locked=%d\n", $procs, $each, $total, $distinct, $failed, $locked);

$ok = $total === $procs * $each && $distinct === $total && $failed === 0 && $locked === 0;
echo $ok ? "OK\n" : "FAIL\n";
exit($ok ? 0 : 1);
