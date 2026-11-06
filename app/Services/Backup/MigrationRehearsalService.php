<?php

namespace App\Services\Backup;

use App\Models\BackupLedger;
use App\Services\Audit\AuditLedger;
use App\Services\EnterpriseBackupService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Migration rehearsal (feature 001 US8, research section 10).
 *
 * Runs the pending migrations (+ optionally the deploy seeders) against a COPY of a database and reports
 * whether anything was lost. The source (live or snapshot) is only ever READ: the live database is copied with
 * `VACUUM INTO` (a read on the source), snapshots with a plain file copy. All writes go to
 * `<rehearsal dir>/<timestamp>/rehearsal.sqlite` through a runtime connection named `rehearsal`.
 */
class MigrationRehearsalService
{
    public const CONNECTION = 'rehearsal';

    /** @var string[] */
    private array $seedersRun = [];

    /**
     * @param  array{from_file?:?string, from_ledger?:?string, latest_predeploy?:bool, live_copy?:bool, with_seeders?:bool, keep?:bool}  $opts
     * @return array<string,mixed> report (ok=false on any failed check; never throws for rehearsal failures)
     */
    public function run(array $opts): array
    {
        $started = now();
        $workDir = rtrim((string) config('backup.rehearsal.dir'), '/\\') . DIRECTORY_SEPARATOR . $started->format('Ymd_His') . '_' . substr(bin2hex(random_bytes(3)), 0, 6);
        File::ensureDirectoryExists($workDir, 0750);
        $target = $workDir . DIRECTORY_SEPARATOR . 'rehearsal.sqlite';

        $report = [
            'ok' => false,
            'source' => null,
            'work_dir' => $workDir,
            'started_at' => $started->toIso8601String(),
            'finished_at' => null,
            'pending_migrations' => [],
            'failed_migration' => null,
            'error' => null,
            'tables' => [],
            'integrity' => null,
            'foreign_key_violations' => null,
            'foreign_key_baseline' => null,
            'audit_chain' => ['intact' => null, 'count' => 0, 'broken_id' => null],
            'seeders_run' => [],
            'data_loss_migrations' => [],
            'kept' => (bool) ($opts['keep'] ?? false),
        ];

        $previousDefault = DB::getDefaultConnection();
        try {
            $report['source'] = $this->materialiseSource($opts, $target);
            $this->assertNotLive($target);
            $this->registerConnection($target);

            $report['foreign_key_baseline'] = count(DB::connection(self::CONNECTION)->select('PRAGMA foreign_key_check'));
            $before = $this->rowCounts();
            $report['pending_migrations'] = $this->pendingMigrations();

            if ($report['pending_migrations'] === []) {
                $report['ok'] = true;
                $report['message'] = 'NOTHING_TO_REHEARSE';
                $report['integrity'] = $this->integrity();
                $report['foreign_key_violations'] = $report['foreign_key_baseline'];

                return $this->finish($report, $opts, $target);
            }

            $this->migrate($report);
            if ($report['failed_migration'] !== null || $report['error'] !== null) {
                return $this->finish($report, $opts, $target);
            }

            if (! empty($opts['with_seeders'])) {
                $this->seed($report);
                if ($report['error'] !== null) {
                    return $this->finish($report, $opts, $target);
                }
            }

            $report['tables'] = $this->compare($before, $this->rowCounts());
            $report['integrity'] = $this->integrity();
            $report['foreign_key_violations'] = count(DB::connection(self::CONNECTION)->select('PRAGMA foreign_key_check'));
            $report['audit_chain'] = $this->auditChain();

            $lost = array_keys(array_filter($report['tables'], fn ($t) => $t['delta'] < 0));
            $problems = [];

            // A loss is exempt only when it was attributed to a migration explicitly reviewed for
            // exactly that table (config backup.rehearsal.reviewed_row_deletions). Anything else
            // - another migration, a seeder, an unattributed drop - still fails the rehearsal.
            $reviewed = (array) config('backup.rehearsal.reviewed_row_deletions', []);
            $report['reviewed_row_deletions'] = [];
            $unreviewedEntries = [];
            $coveredTables = [];
            $attributedTables = [];
            foreach ($report['data_loss_migrations'] ?? [] as $entry) {
                $allowed = (array) ($reviewed[$entry['migration'] ?? ''] ['tables'] ?? []);
                $attributedTables = array_merge($attributedTables, $entry['tables']);
                if ($entry['migration'] !== null && array_diff($entry['tables'], $allowed) === []) {
                    $report['reviewed_row_deletions'][] = $entry + ['reason' => $reviewed[$entry['migration']]['reason'] ?? ''];
                    $coveredTables = array_merge($coveredTables, $entry['tables']);
                } else {
                    $unreviewedEntries[] = $entry;
                }
            }
            $unreviewedTables = array_merge(...array_map(fn ($e) => $e['tables'], $unreviewedEntries ?: [['tables' => []]]));
            $unattributed = array_diff($lost, $attributedTables);
            $lost = array_values(array_unique(array_merge(
                array_intersect($lost, $unreviewedTables),
                $unattributed,
                array_diff(array_intersect($lost, $attributedTables), $coveredTables)
            )));

            if ($lost !== []) {
                $culprits = implode(', ', array_filter(array_column($unreviewedEntries, 'migration')));
                $problems[] = 'ROWS_LOST: ' . implode(', ', $lost) . ($culprits !== '' ? " (migration: {$culprits})" : '');
            }
            if ($report['integrity'] !== 'ok') {
                $problems[] = 'INTEGRITY_CHECK_FAILED';
            }
            if ($report['foreign_key_violations'] > $report['foreign_key_baseline']) {
                $problems[] = 'FOREIGN_KEY_VIOLATIONS_INCREASED';
            }
            if ($report['audit_chain']['intact'] === false) {
                $problems[] = 'AUDIT_CHAIN_BROKEN';
            }
            if ($problems !== []) {
                $report['error'] = implode('; ', $problems);
            }
            $report['ok'] = $problems === [];
        } catch (Throwable $e) {
            $report['error'] = $e->getMessage();
        } finally {
            DB::setDefaultConnection($previousDefault);
        }

        return $this->finish($report, $opts, $target);
    }

    // ---------------------------------------------------------------- source

    /** Puts a private copy of the chosen source at $target and returns a human-readable source label. */
    private function materialiseSource(array $opts, string $target): string
    {
        $chosen = array_filter([
            'from_file' => ! empty($opts['from_file']),
            'from_ledger' => ! empty($opts['from_ledger']),
            'latest_predeploy' => ! empty($opts['latest_predeploy']),
            'live_copy' => ! empty($opts['live_copy']),
        ]);
        if (count($chosen) !== 1) {
            throw new RuntimeException('يجب تحديد مصدر واحد فقط: --from-file أو --from-ledger أو --latest-predeploy أو --live-copy.');
        }

        if (! empty($opts['live_copy'])) {
            $this->vacuumLiveInto($target);

            return 'live-copy';
        }

        if (! empty($opts['latest_predeploy'])) {
            $dir = (string) config('backup.predeploy.dir');
            $all = array_filter(glob($dir . '/predeploy_*.sqlite') ?: [], fn ($f) => (bool) preg_match('/predeploy_\d{8}_\d{6}\.sqlite$/', $f));
            rsort($all);
            if ($all === []) {
                throw new RuntimeException("لا توجد نسخة قبل النشر في {$dir}.");
            }
            $file = $all[0];
        } elseif (! empty($opts['from_ledger'])) {
            $ledger = ctype_digit((string) $opts['from_ledger'])
                ? BackupLedger::find((int) $opts['from_ledger'])
                : BackupLedger::where('file_name', $opts['from_ledger'])->first();
            if (! $ledger) {
                throw new RuntimeException("لا يوجد سجل نسخة احتياطية: {$opts['from_ledger']}.");
            }
            $file = BackupLedger::resolvePath((string) $ledger->file_path);
        } else {
            $file = (string) $opts['from_file'];
        }

        if (! is_file($file)) {
            throw new RuntimeException("ملف المصدر غير موجود: {$file}");
        }

        if (str_ends_with(strtolower($file), '.enc')) {
            $this->extractEncrypted($file, $target);
        } elseif (! copy($file, $target)) {
            throw new RuntimeException("تعذر نسخ ملف المصدر إلى {$target}");
        }

        return $file;
    }

    /** Consistent copy of the live database. The source connection is only read. */
    private function vacuumLiveInto(string $target): void
    {
        $live = $this->livePath();
        $sql = "VACUUM INTO '" . str_replace("'", "''", $target) . "'";
        $flag = class_exists(\Pdo\Sqlite::class) ? \Pdo\Sqlite::OPEN_READONLY : \PDO::SQLITE_OPEN_READONLY;
        $attr = class_exists(\Pdo\Sqlite::class) ? \Pdo\Sqlite::ATTR_OPEN_FLAGS : \PDO::SQLITE_ATTR_OPEN_FLAGS;
        try {
            $pdo = new \PDO('sqlite:' . $live, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, $attr => $flag]);
            $pdo->exec($sql);
            $pdo = null;
        } catch (Throwable) {
            // Read-only open can fail on a WAL database whose -shm cannot be mapped read-only; VACUUM INTO on the
            // application connection is equally a read of the source.
            @unlink($target);
            DB::connection(config('database.default'))->getPdo()->exec($sql);
        }
        if (! is_file($target)) {
            throw new RuntimeException('تعذر إنشاء نسخة من قاعدة البيانات الحية.');
        }
    }

    private function extractEncrypted(string $enc, string $target): void
    {
        $tmp = dirname($target) . DIRECTORY_SEPARATOR . 'extract';
        File::ensureDirectoryExists($tmp, 0750);
        try {
            $zipPath = $tmp . DIRECTORY_SEPARATOR . 'payload.zip';
            EnterpriseBackupService::decryptFile($enc, $zipPath);
            $zip = new ZipArchive();
            if ($zip->open($zipPath) !== true) {
                throw new RuntimeException('تعذر فتح الأرشيف بعد فك التشفير.');
            }
            $zip->extractTo($tmp);
            $zip->close();
            $manifest = json_decode((string) @file_get_contents($tmp . '/manifest.json'), true) ?: [];
            $name = $manifest['database']['file_name'] ?? null;
            $db = $name ? $tmp . '/database/' . $name : null;
            if (! $db || ! is_file($db) || ! str_ends_with(strtolower($db), '.sqlite')) {
                throw new RuntimeException('النسخة المشفرة لا تحتوي ملف SQLite.');
            }
            copy($db, $target);
        } finally {
            File::deleteDirectory($tmp);
        }
    }

    private function livePath(): string
    {
        $default = (string) config('database.default');
        $path = (string) config("database.connections.{$default}.database");
        if ($path === '' || $path === ':memory:') {
            throw new RuntimeException('قاعدة البيانات الحالية في الذاكرة ولا يمكن أخذ نسخة منها.');
        }

        return $path;
    }

    /** Hard stop: the rehearsal target must never be the live (or dev) database file. */
    private function assertNotLive(string $target): void
    {
        $default = (string) config('database.default');
        $live = (string) config("database.connections.{$default}.database");
        foreach ([$live, database_path('database.sqlite')] as $protected) {
            if ($protected !== '' && $protected !== ':memory:' && is_file($protected) && realpath($protected) === realpath($target)) {
                throw new RuntimeException('رفض: مسار التمرين يطابق قاعدة البيانات الحية.');
            }
        }
    }

    // ---------------------------------------------------------------- run

    private function registerConnection(string $target): void
    {
        $base = (array) config('database.connections.sqlite');
        config(['database.connections.' . self::CONNECTION => array_merge($base, [
            'database' => $target,
            'url' => null,
            'foreign_key_constraints' => true,
            'journal_mode' => 'DELETE',
        ])]);
        DB::purge(self::CONNECTION);
    }

    /** @return string[] */
    private function pendingMigrations(): array
    {
        $migrator = app('migrator');

        return $migrator->usingConnection(self::CONNECTION, function () use ($migrator) {
            $repo = $migrator->getRepository();
            $ran = $repo->repositoryExists() ? $repo->getRan() : [];
            $files = $migrator->getMigrationFiles(array_merge($migrator->paths(), [database_path('migrations')]));
            $pending = array_values(array_diff(array_keys($files), $ran));
            sort($pending);

            return $pending;
        });
    }

    private function migrate(array &$report): void
    {
        // Migrations run in file-name order, so the n-th MigrationEnded belongs to the n-th pending name.
        // Row counts are compared after each one to attribute a loss to the migration that caused it.
        $index = 0;
        $last = $this->rowCounts();
        $report['data_loss_migrations'] = [];
        Event::listen(MigrationEnded::class, function () use (&$index, &$last, &$report) {
            $now = $this->rowCounts();
            $lost = array_keys(array_filter($last, fn ($c, $t) => ($now[$t] ?? 0) < $c, ARRAY_FILTER_USE_BOTH));
            if ($lost !== []) {
                $report['data_loss_migrations'][] = ['migration' => $report['pending_migrations'][$index] ?? null, 'tables' => $lost];
            }
            $last = $now;
            $index++;
        });

        try {
            $code = Artisan::call('migrate', ['--database' => self::CONNECTION, '--force' => true]);
            if ($code !== 0) {
                $report['error'] = 'migrate exited with ' . $code . ': ' . trim(Artisan::output());
            }
        } catch (Throwable $e) {
            $report['error'] = $e->getMessage();
            $report['failed_migration'] = $this->guessFailedMigration($report['pending_migrations'], $e);
        } finally {
            Event::forget(MigrationEnded::class);
        }
    }

    /** The failed migration is the first pending one that is not recorded in the copy's migrations table. */
    private function guessFailedMigration(array $pending, Throwable $e): ?string
    {
        try {
            $ran = DB::connection(self::CONNECTION)->table('migrations')->pluck('migration')->all();
        } catch (Throwable) {
            $ran = [];
        }
        foreach ($pending as $name) {
            if (! in_array($name, $ran, true)) {
                return $name;
            }
        }

        return null;
    }

    private function seed(array &$report): void
    {
        foreach (['SystemChangelogSeeder', 'OfficialSignatoriesSeeder'] as $seeder) {
            try {
                $code = Artisan::call('db:seed', ['--class' => $seeder, '--database' => self::CONNECTION, '--force' => true]);
                if ($code !== 0) {
                    $report['error'] = "seeder {$seeder} exited with {$code}";

                    return;
                }
                $report['seeders_run'][] = $seeder;
            } catch (Throwable $e) {
                $report['error'] = "seeder {$seeder} failed: " . $e->getMessage();

                return;
            }
        }
    }

    // ---------------------------------------------------------------- checks

    /** @return array<string,int> */
    private function rowCounts(): array
    {
        $db = DB::connection(self::CONNECTION);
        $counts = [];
        foreach ($db->select("select name from sqlite_master where type='table' and name not like 'sqlite_%' order by name") as $row) {
            $counts[$row->name] = (int) $db->selectOne('select count(*) as c from "' . str_replace('"', '""', $row->name) . '"')->c;
        }

        return $counts;
    }

    /**
     * @param  array<string,int>  $before
     * @param  array<string,int>  $after
     * @return array<string,array{before:int,after:int,delta:int,expected_growth:bool}>
     */
    private function compare(array $before, array $after): array
    {
        $expected = (array) config('backup.rehearsal.expected_data_migrations', []);
        $tables = [];
        foreach ($before as $name => $count) {
            $now = $after[$name] ?? 0; // a dropped table counts as losing all its rows
            $tables[$name] = [
                'before' => $count,
                'after' => $now,
                'delta' => $now - $count,
                'expected_growth' => in_array($name, $expected, true),
            ];
        }
        foreach ($after as $name => $count) {
            if (! isset($before[$name])) {
                $tables[$name] = ['before' => 0, 'after' => $count, 'delta' => $count, 'expected_growth' => in_array($name, $expected, true)];
            }
        }
        ksort($tables);

        return $tables;
    }

    private function integrity(): string
    {
        return (string) (DB::connection(self::CONNECTION)->selectOne('PRAGMA integrity_check')->integrity_check ?? 'unknown');
    }

    /** @return array{intact:bool,count:int,broken_id:?int,legacy_breaks:int} */
    private function auditChain(): array
    {
        if (! Schema::connection(self::CONNECTION)->hasTable('system_audit_trails')) {
            return ['intact' => true, 'count' => 0, 'broken_id' => null, 'legacy_breaks' => 0];
        }
        $r = app(AuditLedger::class)->verify(self::CONNECTION);

        return [
            'intact' => $r->intact,
            'count' => $r->total(),
            'broken_id' => $r->intact ? null : $r->brokenId,
            'legacy_breaks' => count($r->legacyBreaks),
        ];
    }

    // ---------------------------------------------------------------- wrap-up

    private function finish(array $report, array $opts, string $target): array
    {
        $report['finished_at'] = now()->toIso8601String();
        DB::disconnect(self::CONNECTION);
        DB::purge(self::CONNECTION);

        if (empty($opts['keep'])) {
            foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
                @unlink($target . $suffix);
            }
        }
        @file_put_contents(
            $report['work_dir'] . DIRECTORY_SEPARATOR . 'report.json',
            json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        return $report;
    }
}
