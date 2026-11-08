<?php

namespace Tests\Feature\Import;

use App\Services\Audit\AuditLedger;
use App\Exceptions\AuditWriteFailedException;
use App\Services\Import\BatchRollbackService;
use App\Services\Import\ImportExecutor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\BuildsExecutionFixtures;
use Tests\Support\BuildsImportFixtures;

/** T057 (SC-010, FR-035, FR-038): every batch event has a protected seven-field entry, an audit failure fails the action, the chain verifies, nothing is ever deleted. */
class AuditCoverageTest extends AcademicTestCase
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
        BatchRollbackService::$afterChunkHook = null;
        $this->cleanImport();
        parent::tearDown();
    }

    private function enrollRow(int $i, string $year = '2018-2019'): array
    {
        return ['student_key' => $this->studentRow($i)['identity_national_id'], 'academic_year' => $year, 'study_level' => '1', 'branch_code' => '201', 'enrollment_type_code' => '1', 'official_result' => 'ناجح', 'official_percentage' => '70'];
    }

    private function markRow(int $i): array
    {
        return ['student_key' => $this->studentRow($i)['identity_national_id'], 'academic_year' => '2018-2019', 'study_level' => '1', 'subject_code' => '1101', 'term' => 'S1', 'round' => '1', 'coursework_mark' => '12.5', 'exam_mark' => '30', 'absence_flag' => '0'];
    }

    /** @return object[] the protected entries of a batch for the events given */
    private function entries(int $batch, array $events): array
    {
        return DB::table('system_audit_trails')->where('entity_type', 'import_batch')->where('entity_id', $batch)->whereIn('event_type', $events)->orderBy('id')->get()->all();
    }

    private function assertSevenFields(object $e, bool $actorRequired): void
    {
        $this->assertNotNull($e->created_at, "{$e->event_type}: time");
        $this->assertSame('import_batch', $e->entity_type, "{$e->event_type}: entity");
        $this->assertNotNull($e->entity_id);
        $this->assertNotNull($e->new_values, "{$e->event_type}: new value");
        $this->assertNotEmpty($e->record_hash, "{$e->event_type}: protected (hash-chained)");
        $this->assertNotNull($e->chain_seq);
        if ($actorRequired) {
            $this->assertNotNull($e->user_id, "{$e->event_type}: actor");
        }
        $payload = is_array($e->payload) ? $e->payload : json_decode((string) $e->payload, true);
        $this->assertNotEmpty($payload['public_no'] ?? null, "{$e->event_type}: carries the batch number as the request number");
    }

    public function test_every_lifecycle_event_has_a_protected_entry_and_the_chain_still_verifies(): void
    {
        // upload + validate (HTTP), code change (HTTP), match resolution, approve (HTTP), execute (CLI), rollback (HTTP)
        $students = $this->stage('students', [$this->studentRow(1), $this->studentRow(2)]);
        $this->actingAs($this->itUser())->postJson('/api/v1/import/code-maps', ['map_type' => 'gender', 'external_code' => '9', 'internal_code' => 'FEMALE', 'reason' => 'إضافة رمز لاختبار التدقيق'])->assertCreated();
        $live = $this->liveStudent(['first_name' => 'أحمد', 'father_name' => 'عبد الله', 'grandfather_name' => 'سالم', 'family_name' => 'الفيتوري', 'birth_date' => '2001-05-05']);
        $near = $this->stage('students', [$this->studentRow(7, ['identity_national_id' => '219800000777', 'first_name' => 'احمد', 'father_name' => 'عبدالله', 'grandfather_name' => 'سالم', 'family_name' => 'الفيتورى', 'birth_date' => '2001-05-05'])]);
        $row = (int) DB::table('import_rows')->where('import_batch_id', $near)->value('id');
        $this->actingAs($this->itUser())->postJson("/api/v1/import/batches/{$near}/matches/{$row}/resolve", ['decision' => 'create'])->assertOk();
        $this->actingAs($this->approver())->postJson("/api/v1/import/batches/{$near}/reject", ['reason' => 'مرفوضة لأغراض الاختبار'])->assertOk();

        $this->approveBatch($students)->assertOk();
        $this->execute($students)->assertExitCode(0);
        $this->artisan('import:rollback', ['batch' => $students, '--reason' => 'تراجع لاختبار التدقيق', '--chunk' => 1])->assertExitCode(0);

        $http = ['IMPORT_UPLOADED', 'IMPORT_VALIDATED', 'IMPORT_APPROVED'];
        foreach ($http as $event) {
            $found = $this->entries($students, [$event]);
            $this->assertNotEmpty($found, $event);
            $this->assertSevenFields($found[0], true);
        }
        $this->assertNotEmpty($this->entries($near, ['IMPORT_REJECTED']), 'rejection');
        $this->assertSame('مرفوضة لأغراض الاختبار', $this->entries($near, ['IMPORT_REJECTED'])[0]->reason);
        $this->assertSame('مراجعة فنية للدفعة واعتمادها للتنفيذ', $this->entries($students, ['IMPORT_APPROVED'])[0]->reason, 'approval carries the note as reason');

        foreach (['IMPORT_STARTED', 'IMPORT_CHUNK_COMMITTED', 'IMPORT_COMPLETED', 'IMPORT_ROLLBACK_STARTED', 'IMPORT_ROLLBACK_CHUNK', 'IMPORT_ROLLED_BACK'] as $event) {
            $found = $this->entries($students, [$event]);
            $this->assertNotEmpty($found, $event);
            $this->assertSevenFields($found[0], false);
        }
        $this->assertSame('تراجع لاختبار التدقيق', $this->entries($students, ['IMPORT_ROLLED_BACK'])[0]->reason);
        $this->assertSame('تراجع لاختبار التدقيق', $this->entries($students, ['IMPORT_ROLLBACK_STARTED'])[0]->reason);
        $this->assertNotEmpty(DB::table('system_audit_trails')->where('event_type', 'IMPORT_CODE_CHANGED')->get()->all(), 'code change');
        $this->assertNotEmpty(DB::table('system_audit_trails')->where('event_type', 'IMPORT_MATCH_RESOLVED')->get()->all(), 'match resolution');

        $this->artisan('audit:verify-chain')->assertExitCode(0);
        $this->assertNotNull($live);
    }

    public function test_a_failed_chunk_is_audited_and_the_chain_verifies_after_the_failure_and_the_resume(): void
    {
        $id = $this->stageApproved('students', array_map(fn ($i) => $this->studentRow($i), range(1, 12)));
        $n = 0;
        ImportExecutor::$afterRowHook = function () use (&$n) {
            if (++$n === 7) {
                throw new RuntimeException('simulated kill');
            }
        };
        $this->execute($id)->assertExitCode(2);
        $failed = $this->entries($id, ['IMPORT_CHUNK_FAILED']);
        $this->assertCount(1, $failed);
        $this->assertSevenFields($failed[0], false);
        ImportExecutor::$afterRowHook = null;
        $this->execute($id)->assertExitCode(0);
        $this->artisan('audit:verify-chain')->assertExitCode(0);
    }

    public function test_an_audit_failure_fails_the_action_and_the_chunk(): void
    {
        $id = $this->stage('students', [$this->studentRow(1)]);
        $this->partialMock(AuditLedger::class, fn ($m) => $m->shouldReceive('record')->andThrow(new AuditWriteFailedException('audit down')));
        $this->approveBatch($id)->assertStatus(500);
        $this->assertSame('validated', DB::table('import_batches')->where('id', $id)->value('status'), 'no approval without its audit entry');
        $this->assertNull(DB::table('import_batches')->where('id', $id)->value('approved_by'));
    }

    public function test_an_audit_failure_in_a_chunk_rolls_the_whole_chunk_back(): void
    {
        $id = $this->stageApproved('students', array_map(fn ($i) => $this->studentRow($i), range(1, 4)));
        $calls = 0;
        $this->partialMock(AuditLedger::class, function ($m) use (&$calls) {
            $m->shouldReceive('record')->andReturnUsing(function ($record) use (&$calls) {
                if ($record->eventType === 'IMPORT_CHUNK_COMMITTED') {
                    throw new AuditWriteFailedException('audit down');
                }
                $calls++;

                return 1;
            });
        });
        $this->execute($id)->assertExitCode(2);
        $this->assertSame(0, DB::table('students')->count(), 'the chunk wrote nothing without its audit entry');
        $this->assertSame('failed', DB::table('import_batches')->where('id', $id)->value('status'));
    }

    public function test_batches_rows_reports_and_original_files_are_never_deleted_and_stay_downloadable(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/v1/import')) {
                $this->assertNotContains('DELETE', $route->methods(), $route->uri() . ' must not delete');
            }
        }
        $id = $this->stage('students', [$this->studentRow(1), $this->studentRow(2, ['gender_code' => 'zz'])]);
        $batch = DB::table('import_batches')->find($id);
        Storage::disk('local')->assertExists($batch->original_file_path);
        $counts = [DB::table('import_batches')->count(), DB::table('import_rows')->count(), DB::table('import_issues')->count()];

        $this->actingAs($this->approver())->postJson("/api/v1/import/batches/{$id}/reject", ['reason' => 'مرفوضة لإبقاء السجل'])->assertOk();
        $this->assertSame($counts, [DB::table('import_batches')->count(), DB::table('import_rows')->count(), DB::table('import_issues')->count()]);
        Storage::disk('local')->assertExists($batch->original_file_path);
        $this->actingAs($this->itUser())->get("/api/v1/import/batches/{$id}/issues/report")->assertOk();
        $this->actingAs($this->itUser())->getJson("/api/v1/import/batches/{$id}/rows")->assertOk()->assertJsonPath('data.total', 2);
        $this->assertThrows(fn () => \App\Models\Import\ImportBatch::query()->findOrFail($id)->delete(), \LogicException::class);
    }

    public function test_import_verify_agrees_with_the_chain_and_notices_tampering(): void
    {
        $s = $this->stageApproved('students', array_map(fn ($i) => $this->studentRow($i), range(1, 7)));
        $this->execute($s)->assertExitCode(0);
        $e = $this->stageApproved('enrollments', array_map(fn ($i) => $this->enrollRow($i), range(1, 7)));
        $this->execute($e)->assertExitCode(0);
        $m = $this->stageApproved('marks', array_map(fn ($i) => $this->markRow($i), range(1, 7)));
        $this->execute($m)->assertExitCode(0);

        foreach ([$s, $e, $m] as $batch) {
            $this->artisan('import:verify', ['batch' => $batch])->assertExitCode(0);
        }
        $this->artisan('import:verify', ['batch' => 99999])->assertExitCode(1);

        // a live row that changed hands behind the batch's back is noticed (the counters and the chunk hashes no longer agree)
        DB::table('student_enrollments')->where('import_batch_id', $e)->orderBy('id')->limit(1)->update(['import_batch_id' => null, 'import_row_id' => null]);
        $this->artisan('import:verify', ['batch' => $e])->expectsOutputToContain('خلل')->assertExitCode(7);
        $this->artisan('import:verify', ['batch' => $s])->assertExitCode(0);
    }

    public function test_import_verify_after_a_rollback_and_a_resumed_run(): void
    {
        $id = $this->stageApproved('students', array_map(fn ($i) => $this->studentRow($i), range(1, 11)));
        $n = 0;
        ImportExecutor::$afterRowHook = function () use (&$n) {
            if (++$n === 8) {
                throw new RuntimeException('simulated kill');
            }
        };
        $this->execute($id)->assertExitCode(2);
        ImportExecutor::$afterRowHook = null;
        $this->execute($id)->assertExitCode(0);
        $this->artisan('import:verify', ['batch' => $id])->assertExitCode(0);
        $this->artisan('import:rollback', ['batch' => $id, '--reason' => 'تراجع بعد استئناف'])->assertExitCode(0);
        $this->artisan('import:verify', ['batch' => $id])->assertExitCode(0);
    }

    public function test_snapshot_and_compare_prove_a_full_rollback_restores_the_live_tables(): void
    {
        $this->liveStudent(['national_id' => '219800000999']);
        $dir = storage_path('app/private/imports/snapshots');
        $before = glob($dir . '/*.json') ?: [];
        $this->artisan('import:verify', ['--snapshot' => true])->assertExitCode(0);
        $new = array_values(array_diff(glob($dir . '/*.json') ?: [], $before));
        $this->assertCount(1, $new);
        $file = $new[0];

        try {
            $this->execute($this->stageApproved('students', array_map(fn ($i) => $this->studentRow($i), range(1, 4))))->assertExitCode(0);
            $this->artisan('import:verify', ['--compare' => $file])->assertExitCode(7);
            $this->artisan('import:rollback', ['batch' => 1, '--reason' => 'العودة إلى لقطة البروفة'])->assertExitCode(0);
            $this->artisan('import:verify', ['--compare' => $file])->assertExitCode(0);
        } finally {
            @unlink($file);
        }
    }
}
