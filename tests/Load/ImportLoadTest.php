<?php

namespace Tests\Load;

use App\Services\Import\StagingPipeline;
use Database\Seeders\AcademicSystemSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\BuildsExecutionFixtures;
use Tests\Support\BuildsImportFixtures;
use Tests\TestCase;

/**
 * T060 (group load, SC-005/SC-006/FR-036): the import pipeline at scale on a REAL WAL SQLite FILE (never :memory:).
 * NOT part of the default suite (phpunit.xml scans tests/Unit and tests/Feature only). Run it explicitly:
 *
 *   LOAD_DB=/tmp/import-load.sqlite IMPORT_LOAD_STUDENTS=50000 IMPORT_LOAD_MARKS=500000 php artisan test tests/Load/ImportLoadTest.php
 *
 * The database file is guarded by LoadGuard (name must contain "load", never the app database, temp dir unless the copy flag
 * LOAD_COPY=1). Results are appended to docs/studies-exams/load-test-007.md with the machine they came from. Numbers measured on a laptop are
 * informational ONLY; the gate G7 run (T061) is the one made on the reference server and recorded by the owner.
 *
 * Not measured here: SC-006 (a concurrent "user" process inserting a mark and listing while the import runs, p95 <= 2x baseline) needs a second
 * OS process against the same file; the harness in this folder (marks_load.php) is the model and the run is part of T061.
 *
 * @group load
 */
class ImportLoadTest extends TestCase
{
    use BuildsEnrollmentFixtures;
    use BuildsExecutionFixtures;
    use BuildsImportFixtures;

    /** targets from tasks.md T060 (rows per second) */
    private const TARGETS = ['convert' => 3000, 'validate' => 1500, 'execute' => 300, 'rollback' => 600];

    private string $dbFile = '';

    protected \App\Models\Branch $branchA;

    protected \App\Models\Branch $branchB;

    protected function userWithRole(string $roleName, ?\App\Models\Branch $branch = null): \App\Models\User
    {
        return \App\Models\User::factory()->create(['role_id' => \App\Models\Role::where('name', $roleName)->firstOrFail()->id, 'branch_id' => $branch?->id, 'must_change_password' => false]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbFile = LoadGuard::check((string) (getenv('LOAD_DB') ?: sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'import-load-' . getmypid() . '.sqlite'), getenv('LOAD_COPY') === '1');
        @unlink($this->dbFile);
        touch($this->dbFile);
        config(['database.connections.sqlite.database' => $this->dbFile, 'database.default' => 'sqlite']);
        DB::purge('sqlite');
        DB::statement('PRAGMA journal_mode=WAL');
        $this->assertNotSame(':memory:', config('database.connections.sqlite.database'));
        Artisan::call('migrate', ['--force' => true]);
        $this->seed(AcademicSystemSeeder::class);
        $this->branchA = \App\Models\Branch::where('code', '01')->firstOrFail();
        $this->branchB = \App\Models\Branch::where('code', '02')->firstOrFail();
        $this->execSetup();
        config(['import.chunk_min' => 100, 'import.chunk_max' => 2000, 'import.chunk_default' => 500, 'import.chunk_marks' => 1000, 'import.sleep_ms_between_chunks' => 0]);
    }

    protected function tearDown(): void
    {
        $this->cleanImport();
        DB::disconnect('sqlite');
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->dbFile . $suffix);
        }
        parent::tearDown();
    }

    /** @return array{0: int, 1: float} rows, seconds */
    private function stagingRun(int $batchId, string $untilPhaseDone): array
    {
        $t = microtime(true);
        $batch = \App\Models\Import\ImportBatch::findOrFail($batchId);
        $pipeline = app(StagingPipeline::class);
        while (in_array($batch->status, StagingPipeline::ACTIVE, true)) {
            $batch = $pipeline->advance($batch, 30);
        }

        return [(int) $batch->rows_total, microtime(true) - $t];
    }

    public function test_the_pipeline_at_scale(): void
    {
        $students = (int) (getenv('IMPORT_LOAD_STUDENTS') ?: 50000);
        $marks = (int) (getenv('IMPORT_LOAD_MARKS') ?: 500000);
        $dir = $this->importTmp . DIRECTORY_SEPARATOR . 'perf';
        $report = ['students' => $students, 'marks' => $marks, 'php' => PHP_VERSION, 'os' => PHP_OS, 'date' => date('c')];

        $this->assertSame(0, Artisan::call('import:perf-seed', ['--students' => $students, '--marks' => $marks, '--seed' => 7, '--out' => $dir]));
        $user = $this->itUser();
        $this->actingAs($user);
        $upload = app(\App\Services\Import\ImportUploadService::class);

        $phases = [];
        foreach (array_merge(['students.csv', 'enrollments.csv'], array_map('basename', glob($dir . '/marks-*.csv') ?: [])) as $file) {
            $type = str_starts_with($file, 'students') ? 'students' : (str_starts_with($file, 'enrollments') ? 'enrollments' : 'marks');
            copy($dir . DIRECTORY_SEPARATOR . $file, config('import.inbox_path') . DIRECTORY_SEPARATOR . $file);
            $t = microtime(true);
            $batch = $upload->store($user, $type, null, $file);
            [$rows, $seconds] = $this->stagingRun($batch->id, 'validate');
            $seconds += microtime(true) - $t - $seconds; // upload + convert + validate together
            // the 1% look-alikes wait for a person: the harness decides "create" for all of them
            DB::table('import_rows')->where('import_batch_id', $batch->id)->where('match_status', 'needs_review')->update(['planned_action' => 'create', 'match_status' => 'resolved']);
            $phases[] = ['file' => $file, 'type' => $type, 'batch' => $batch->id, 'rows' => $rows, 'stage_seconds' => round($seconds, 2), 'rows_per_second' => $seconds > 0 ? round($rows / $seconds) : null];
            if ($type !== 'students') {
                // later files refer to the students/enrollments of earlier ones: execute in order as soon as a file is staged
            }
        }
        $report['staging'] = $phases;

        $execRows = 0;
        $execSeconds = 0.0;
        $batches = array_column($phases, 'batch');
        foreach ($batches as $id) {
            // the 2% scattered errors are what a reviewer would exclude: their rows are skipped, their findings stay on record as resolved
            DB::table('import_rows')->where('import_batch_id', $id)->where('status', 'invalid')->update(['status' => 'skipped']);
            DB::table('import_issues')->where('import_batch_id', $id)->where('severity', 'blocker')->update(['resolved_at' => now()]);
        }
        foreach ($batches as $id) {
            if (DB::table('import_batches')->where('id', $id)->whereIn('status', ['validated', 'needs_review'])->doesntExist()) {
                continue;
            }
            $this->makeBackup();
            $this->approveBatch($id, [], $this->approver())->assertOk();
            $t = microtime(true);
            Artisan::call('import:run', ['batch' => $id, '--execute' => true, '--until-done' => true, '--force-hours' => true, '--sleep-ms' => 0, '--chunk' => 500]);
            $secs = microtime(true) - $t;
            $rows = (int) DB::table('import_rows')->where('import_batch_id', $id)->where('status', 'committed')->count();
            $execRows += $rows;
            $execSeconds += $secs;
            $report['execute'][] = ['batch' => $id, 'committed_rows' => $rows, 'seconds' => round($secs, 2), 'rows_per_second' => $secs > 0 ? round($rows / $secs) : null,
                'status' => DB::table('import_batches')->where('id', $id)->value('status'), 'wal_bytes' => @filesize($this->dbFile . '-wal') ?: 0];
        }
        $report['execute_total_rows_per_second'] = $execSeconds > 0 ? round($execRows / $execSeconds) : null;

        $rbRows = 0;
        $rbSeconds = 0.0;
        foreach (array_reverse($batches) as $id) {
            if (DB::table('import_batches')->where('id', $id)->value('status') !== 'executed') {
                continue;
            }
            $n = (int) DB::table('import_rows')->where('import_batch_id', $id)->where('status', 'committed')->count();
            $t = microtime(true);
            Artisan::call('import:rollback', ['batch' => $id, '--reason' => 'قياس سرعة التراجع في اختبار الحمل', '--chunk' => 1000]);
            $rbSeconds += microtime(true) - $t;
            $rbRows += $n;
        }
        $report['rollback_rows_per_second'] = $rbSeconds > 0 ? round($rbRows / $rbSeconds) : null;
        $report['peak_memory_mb'] = round(memory_get_peak_usage(true) / 1048576, 1);
        $report['targets_rows_per_second'] = self::TARGETS;
        $report['gate'] = 'غير ملزمة: قياس محلي. بوابة G7 تُسجَّل على الخادم المرجعي (T061).';

        $this->writeReport($report);
        $this->assertGreaterThan(0, $execRows, 'something was executed');
        $this->assertLessThan(256, $report['peak_memory_mb'], 'peak memory of the CLI process stays under 256 MB');
    }

    /** @param  array<string, mixed>  $report */
    private function writeReport(array $report): void
    {
        $path = base_path('docs/studies-exams/load-test-007.md');
        $block = "\n## Run " . $report['date'] . "\n\n" . '```json' . "\n" . json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n```\n";
        $head = is_file($path) ? '' : "# Import load test 007 (T060)\n\nEvery run of `tests/Load/ImportLoadTest.php` appends a block. Laptop numbers are informational; the release gate G7 is the run on the reference server (T061).\n";
        file_put_contents($path, $head . $block, FILE_APPEND);
    }
}
