<?php

namespace Tests\Feature\Import;

use App\Models\Import\ImportBatch;
use App\Services\Import\ImportRunner;
use App\Services\Import\RunnerLock;
use App\Services\Import\StagingPipeline;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsImportFixtures;

/** T033: `import:run` and `import:status` (exit codes 0/1/2/3/4, resume from the stored cursor, night window). */
class ImportRunCommandTest extends AcademicTestCase
{
    use BuildsImportFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareImport();
        config(['import.direct_parse_rows' => 3]); // every upload below waits for the runner
    }

    protected function tearDown(): void
    {
        $this->cleanImport();
        parent::tearDown();
    }

    private function rows(int $n, int $badEvery = 0, int $offset = 0): array
    {
        $out = [];
        for ($i = 1 + $offset; $i <= $n + $offset; $i++) {
            $out[] = ['identity_national_id' => $badEvery && $i % $badEvery === 0 ? '12' . $i : '2198' . str_pad((string) (10000000 + $i), 8, '0', STR_PAD_LEFT), 'legacy_study_number' => '307' . str_pad((string) (100000 + $i), 6, '0', STR_PAD_LEFT),
                'first_name' => 'عمر', 'father_name' => 'علي', 'family_name' => 'التاجوري' . $i, 'gender_code' => '1', 'birth_date' => '2000-01-01'];
        }

        return $out;
    }

    private function waiting(int $n = 12, int $badEvery = 4, int $offset = 0): ImportBatch
    {
        $id = $this->uploadRows('students', $this->rows($n, $badEvery, $offset))->assertStatus(201)->json('data.id');

        return ImportBatch::findOrFail($id);
    }

    public function test_until_done_converts_parses_and_validates_a_waiting_batch(): void
    {
        $batch = $this->waiting();
        $this->assertSame('uploaded', $batch->status);

        $this->artisan('import:run', ['batch' => $batch->id, '--until-done' => true, '--force-hours' => true])->assertExitCode(0);

        $batch->refresh();
        $this->assertSame('validated', $batch->status);
        $this->assertSame(12, DB::table('import_rows')->where('import_batch_id', $batch->id)->count());
        $this->assertSame(3, $batch->error_count, 'rows 4, 8 and 12 carry a malformed national id');
        $this->assertNull($batch->phase);
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'IMPORT_VALIDATED')->count());
    }

    public function test_a_run_stopped_midway_resumes_from_its_cursor_and_ends_the_same_as_an_uninterrupted_run(): void
    {
        $clean = $this->waiting();
        $this->artisan('import:run', ['batch' => $clean->id, '--until-done' => true, '--force-hours' => true])->assertExitCode(0);

        $cut = $this->waiting(12, 4, 100);
        $pipeline = app(StagingPipeline::class);
        $pipeline->advance($cut, 15, ['parsed']);
        $this->assertSame('parsed', $cut->refresh()->status);

        // one chunk of 5 rows, then the budget (1 s) is gone during the pause: the run "dies" at the chunk boundary
        config(['import.chunk_default' => 5, 'import.sleep_ms_between_chunks' => 1500]);
        $slice = $pipeline->runner()->runSlice($cut->refresh(), 1);
        $this->assertSame('budget', $slice->reason);
        $cut->refresh();
        $this->assertSame('validating', $cut->status);
        $this->assertSame(5, DB::table('import_rows')->where('import_batch_id', $cut->id)->where('status', '!=', 'pending')->count());
        $this->assertGreaterThan(0, (int) $cut->cursor_row_id);

        config(['import.sleep_ms_between_chunks' => 0]);
        $this->artisan('import:run', ['batch' => $cut->id, '--until-done' => true, '--force-hours' => true])->assertExitCode(0);
        $cut->refresh();

        $this->assertSame('validated', $cut->status);
        $clean->refresh();
        $this->assertSame($clean->error_count, $cut->error_count);
        $this->assertSame($clean->warning_count, $cut->warning_count);
        $this->assertSame($this->issueCodes($clean->id), $this->issueCodes($cut->id));
        $this->assertSame(12, DB::table('import_rows')->where('import_batch_id', $cut->id)->count(), 'no row staged twice');
    }

    public function test_exit_codes_for_a_missing_batch_a_taken_lock_and_the_night_window(): void
    {
        $this->artisan('import:run', ['batch' => 999999, '--force-hours' => true])->assertExitCode(1);

        $batch = $this->waiting();
        // outside the allowed window -> 4, and nothing is touched
        $now = now('Africa/Tripoli');
        config(['import.allowed_hours' => ['from' => $now->copy()->addHours(2)->format('H:i'), 'to' => $now->copy()->addHours(3)->format('H:i'), 'timezone' => 'Africa/Tripoli']]);
        $this->artisan('import:run', ['batch' => $batch->id, '--until-done' => true])->assertExitCode(4);
        $this->assertSame('uploaded', $batch->refresh()->status);

        // inside the window it is allowed without the flag
        config(['import.allowed_hours' => ['from' => $now->copy()->subHour()->format('H:i'), 'to' => $now->copy()->addHour()->format('H:i'), 'timezone' => 'Africa/Tripoli']]);
        $lock = app(RunnerLock::class);
        $token = $lock->acquire(null, 'someone-else');
        $this->assertNotNull($token);
        $this->artisan('import:run', ['batch' => $batch->id, '--until-done' => true])->assertExitCode(3);
        $lock->release($token);

        $this->artisan('import:run', ['batch' => $batch->id, '--until-done' => true])->assertExitCode(0);
        $this->assertSame('validated', $batch->refresh()->status);
    }

    public function test_a_failing_slice_exits_2_stores_the_error_and_the_rerun_recovers(): void
    {
        $batch = $this->waiting();
        $bytes = Storage::disk('local')->get($batch->original_file_path);
        Storage::disk('local')->delete($batch->original_file_path);

        $this->artisan('import:run', ['batch' => $batch->id, '--until-done' => true, '--force-hours' => true])->assertExitCode(2);
        $this->assertNotEmpty($batch->refresh()->last_error);
        $this->assertContains($batch->status, StagingPipeline::ACTIVE);

        Storage::disk('local')->put($batch->original_file_path, $bytes);
        $this->artisan('import:run', ['batch' => $batch->id, '--until-done' => true, '--force-hours' => true])->assertExitCode(0);
        $this->assertSame('validated', $batch->refresh()->status);
        $this->assertSame(12, DB::table('import_rows')->where('import_batch_id', $batch->id)->count());
    }

    public function test_running_a_finished_batch_changes_nothing(): void
    {
        $batch = $this->waiting();
        $this->artisan('import:run', ['batch' => $batch->id, '--until-done' => true, '--force-hours' => true])->assertExitCode(0);
        $issues = DB::table('import_issues')->count();
        $this->artisan('import:run', ['batch' => $batch->id, '--until-done' => true, '--force-hours' => true])->assertExitCode(0);
        $this->assertSame($issues, DB::table('import_issues')->count());
        $this->assertSame(12, DB::table('import_rows')->where('import_batch_id', $batch->id)->count());
    }

    public function test_status_prints_the_batch_progress(): void
    {
        $batch = $this->waiting();
        $this->artisan('import:status', ['batch' => $batch->id])->expectsOutputToContain($batch->public_no)->expectsOutputToContain('WAL')->assertExitCode(0);
        $this->artisan('import:status', ['batch' => 999999])->assertExitCode(1);
    }
}
