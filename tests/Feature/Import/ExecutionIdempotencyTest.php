<?php

namespace Tests\Feature\Import;

use App\Events\HistoricalImportExecuted;
use App\Models\Import\ImportBatch;
use App\Services\Import\ImportExecutor;
use App\Services\Import\RunnerLock;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\BuildsExecutionFixtures;
use Tests\Support\BuildsImportFixtures;

/** T043: execution is idempotent, resumable after a kill, safe against failures and refuses to start without its preconditions. */
class ExecutionIdempotencyTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;
    use BuildsExecutionFixtures;
    use BuildsImportFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->execSetup();
    }

    protected function tearDown(): void
    {
        ImportExecutor::$afterRowHook = null;
        Carbon::setTestNow();
        $this->cleanImport();
        parent::tearDown();
    }

    private function people(int $n, int $from = 1): array
    {
        $rows = [];
        for ($i = $from; $i < $from + $n; $i++) {
            $rows[] = $this->studentRow($i);
        }

        return $rows;
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        return [
            'students' => DB::table('students')->count(),
            'legacy' => DB::table('legacy_study_numbers')->count(),
            'committed' => DB::table('import_rows')->where('status', 'committed')->count(),
        ];
    }

    public function test_running_twice_changes_nothing_the_second_time_and_dispatches_the_event_once(): void
    {
        Event::fake([HistoricalImportExecuted::class]);
        $id = $this->stageApproved('students', $this->people(12));
        $this->execute($id)->assertExitCode(0);
        $once = $this->counts();
        $this->assertSame(12, $once['students']);
        $this->assertSame('executed', DB::table('import_batches')->where('id', $id)->value('status'));
        $this->assertSame(12, (int) DB::table('import_batches')->where('id', $id)->value('committed_count'), 'the legacy number phase does not count the same rows again');
        $snapshot = $this->rowSnapshot('students');

        $this->execute($id)->expectsOutputToContain('نُفّذت هذه الدفعة سابقاً')->assertExitCode(0);
        $this->assertSame($once, $this->counts());
        $this->assertSame($snapshot, $this->rowSnapshot('students'));
        Event::assertDispatchedTimes(HistoricalImportExecuted::class, 1);
        Event::assertDispatched(HistoricalImportExecuted::class, fn ($e) => $e->batchId === $id && is_array($e->academicYearIds) && is_array($e->branchIds));
    }

    public function test_every_row_in_the_second_pass_of_a_chunk_is_skipped_by_its_import_row_id(): void
    {
        $id = $this->stageApproved('students', $this->people(6));
        $this->execute($id)->assertExitCode(0);
        // simulate "the cursor was lost": the batch is moved back to the start of the phase and run again
        DB::table('import_batches')->where('id', $id)->update(['status' => 'executing', 'phase' => 'students', 'cursor_row_id' => 0, 'finished_at' => null]);
        DB::table('import_rows')->where('import_batch_id', $id)->update(['status' => 'valid', 'live_table' => null, 'live_id' => null]);
        $this->execute($id)->assertExitCode(0);

        $this->assertSame(6, DB::table('students')->count(), 'import_row_id is unique: nothing is created twice');
        $this->assertSame(6, DB::table('students')->where('import_batch_id', $id)->distinct()->count('import_row_id'));
        $this->assertSame(6, DB::table('import_rows')->where('import_batch_id', $id)->where('status', 'committed')->whereNotNull('live_id')->count());
    }

    public function test_a_kill_in_the_middle_of_a_chunk_loses_at_most_that_chunk_and_resume_gives_the_clean_counts(): void
    {
        $reference = ['students' => 20, 'legacy' => 20, 'committed' => 20]; // what a clean run of this file produces
        $id = $this->stageApproved('students', $this->people(20));
        $seen = 0;
        ImportExecutor::$afterRowHook = function () use (&$seen) {
            if (++$seen === 8) {
                throw new RuntimeException('simulated kill');
            }
        };
        $this->execute($id)->assertExitCode(2);
        $b = DB::table('import_batches')->find($id);
        $this->assertSame('failed', $b->status);
        $this->assertSame('students', $b->failed_phase);
        $this->assertStringContainsString('simulated kill', (string) $b->last_error);
        $this->assertSame(5, DB::table('students')->count(), 'the first chunk is intact; the interrupted chunk rolled back completely');
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'IMPORT_CHUNK_FAILED')->count());

        ImportExecutor::$afterRowHook = null;
        $this->execute($id)->assertExitCode(0);
        $this->assertSame($reference, $this->counts(), 'resume reproduces the clean counts exactly');
        $this->assertSame(20, DB::table('students')->distinct()->count('import_row_id'));
        $this->assertSame('executed', DB::table('import_batches')->where('id', $id)->value('status'));
    }

    public function test_repeated_kills_at_every_position_always_converge_to_the_same_result(): void
    {
        $id = $this->stageApproved('students', $this->people(13));
        $kills = 0;
        for ($round = 1; $round <= 6; $round++) {
            $n = 0;
            ImportExecutor::$afterRowHook = function () use (&$n, $round) {
                if (++$n === $round + 1) {
                    throw new RuntimeException('kill ' . $round);
                }
            };
            $status = $this->execute($id)->run();
            $kills += $status === 2 ? 1 : 0;
        }
        $this->assertGreaterThan(0, $kills);
        ImportExecutor::$afterRowHook = null;
        $this->execute($id)->assertExitCode(0);
        $this->assertSame(13, DB::table('students')->count());
        $this->assertSame(13, DB::table('legacy_study_numbers')->count());
        $this->assertSame(13, DB::table('students')->distinct()->count('import_row_id'));
    }

    public function test_a_unique_violation_retries_row_by_row_and_marks_only_the_failing_row(): void
    {
        $id = $this->stageApproved('students', $this->people(7));
        // after approval somebody registers a student with the national id of row 4 (a race the validator could not see)
        $rows = DB::table('import_rows')->where('import_batch_id', $id)->orderBy('id')->get();
        $victim = $rows[3];
        $nid = json_decode($victim->raw_json, true)['identity_national_id'];
        $this->liveStudent(['national_id' => $nid]);
        $before = DB::table('students')->count();

        $this->execute($id)->assertExitCode(2);
        $this->assertSame($before + 6, DB::table('students')->count(), 'the other six rows were committed');
        $this->assertSame('failed', DB::table('import_rows')->find($victim->id)->status);
        $this->assertSame(6, DB::table('import_rows')->where('import_batch_id', $id)->where('status', 'committed')->count());
        $this->assertSame('failed', DB::table('import_batches')->where('id', $id)->value('status'));
        $this->assertNotNull(DB::table('import_issues')->where('import_row_id', $victim->id)->where('code', 'E_EXEC_CONFLICT')->first());
        $this->assertSame(1, DB::table('students')->where('national_id', $nid)->count(), 'the live student was not touched');
    }

    public function test_a_second_concurrent_run_gets_exit_code_3(): void
    {
        $id = $this->stageApproved('students', $this->people(6));
        $token = app(RunnerLock::class)->acquire($id, 'artisan:other');
        $this->assertNotNull($token);
        $this->execute($id)->assertExitCode(3);
        $this->assertSame(0, DB::table('students')->count());
        app(RunnerLock::class)->release($token);
    }

    public function test_execution_needs_the_explicit_flag_an_approved_batch_and_a_recent_verified_backup(): void
    {
        $id = $this->stage('students', $this->people(6));
        // not approved
        $this->execute($id)->assertExitCode(5);
        $this->approveBatch($id)->assertOk();
        // no explicit execute option: the command only describes what to do
        $this->artisan('import:run', ['batch' => $id, '--until-done' => true, '--force-hours' => true])->assertExitCode(5);
        $this->assertSame(0, DB::table('students')->count());
        $this->assertSame('approved', DB::table('import_batches')->where('id', $id)->value('status'));

        // the backup behind the approval is older than one hour by the time of the run
        Carbon::setTestNow(now()->addMinutes(90));
        $this->execute($id)->assertExitCode(5);
        $this->assertSame(0, DB::table('students')->count());
        Carbon::setTestNow();
        $this->makeBackup();
        $this->execute($id)->assertExitCode(0);
        $this->assertSame(6, DB::table('students')->count());
        $this->assertNotNull(DB::table('import_batches')->where('id', $id)->value('backup_ledger_id'));
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'IMPORT_STARTED')->where('entity_id', $id)->count());
    }

    public function test_the_http_execute_action_is_explicit_and_small_batches_only(): void
    {
        $id = $this->stageApproved('students', $this->people(6));
        $this->actingAs($this->itUser())->postJson("/api/v1/import/batches/{$id}/execute")->assertOk();
        for ($i = 0; $i < 10 && DB::table('import_batches')->where('id', $id)->value('status') !== 'executed'; $i++) {
            $this->actingAs($this->itUser())->postJson("/api/v1/import/batches/{$id}/run-slice")->assertOk();
        }
        $this->assertSame('executed', DB::table('import_batches')->where('id', $id)->value('status'));
        $this->assertSame(6, DB::table('students')->count());

        $big = $this->stageApproved('students', $this->people(6, 100));
        config(['import.http_max_rows' => 3]);
        $this->actingAs($this->itUser())->postJson("/api/v1/import/batches/{$big}/execute")->assertStatus(409)->assertJsonPath('code', 'TOO_LARGE_FOR_HTTP');
        $this->assertSame('approved', DB::table('import_batches')->where('id', $big)->value('status'));
    }

    public function test_the_command_line_refuses_to_execute_outside_the_night_window(): void
    {
        $id = $this->stageApproved('students', $this->people(6));
        Carbon::setTestNow(Carbon::parse('2026-11-09 12:00:00', 'Africa/Tripoli'));
        $this->artisan('import:run', ['batch' => $id, '--execute' => true, '--until-done' => true, '--sleep-ms' => 0])->assertExitCode(4);
        $this->assertSame(0, DB::table('students')->count());
    }

    public function test_every_chunk_writes_one_audit_entry_with_the_ids_hash(): void
    {
        $id = $this->stageApproved('students', $this->people(12));
        $this->execute($id)->assertExitCode(0);
        $entries = DB::table('system_audit_trails')->where('event_type', 'IMPORT_CHUNK_COMMITTED')->where('entity_id', $id)->get();
        $payloads = $entries->map(fn ($e) => json_decode((string) $e->payload, true));
        $this->assertSame(12, $payloads->where('phase', 'students')->sum('count'));
        $this->assertSame(12, $payloads->where('phase', 'legacy')->sum('count'));
        $this->assertNotEmpty($payloads->first()['ids_sha256']);
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'IMPORT_COMPLETED')->where('entity_id', $id)->count());
    }

    public function test_pre_existing_live_rows_are_byte_identical_after_the_execution(): void
    {
        $live = $this->liveStudent(['national_id' => '219800000001']);
        $liveIds = [$live->id];
        $before = $this->rowSnapshot('students', $liveIds);
        DB::table('student_enrollments')->insert(['student_id' => $live->id, 'academic_year_id' => $this->yearId('2026-2027'), 'study_year_id' => $this->level(1)->id, 'branch_id' => $this->branchA->id,
            'enrollment_type' => 'REGULAR', 'source' => 'MANUAL', 'annual_status' => 'ENROLLED', 'active_slot' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $enrollmentBefore = $this->rowSnapshot('student_enrollments');

        $rows = $this->people(9);
        $rows[] = $this->studentRow(50, ['identity_national_id' => '219800000001']); // a link: no overwrite decision
        $id = $this->stageApproved('students', $rows);
        $this->execute($id)->assertExitCode(0);

        $this->assertSame($before, $this->rowSnapshot('students', $liveIds));
        $this->assertSame($enrollmentBefore, $this->rowSnapshot('student_enrollments'));
        $this->assertSame(10, DB::table('students')->count());
        $this->assertSame(1, DB::table('legacy_study_numbers')->where('student_id', $live->id)->count(), 'the linked student gains his legacy number, nothing else');
    }

    public function test_a_batch_is_in_the_executing_state_while_chunks_remain_and_the_cursor_moves(): void
    {
        $id = $this->stageApproved('students', $this->people(12));
        $n = 0;
        ImportExecutor::$afterRowHook = function () use (&$n) {
            if (++$n === 6) {
                throw new RuntimeException('stop here');
            }
        };
        $this->execute($id)->assertExitCode(2);
        $b = ImportBatch::findOrFail($id);
        $this->assertSame('failed', $b->status);
        $this->assertGreaterThan(0, (int) $b->cursor_row_id);
        $this->assertSame(5, (int) $b->committed_count);
    }
}
