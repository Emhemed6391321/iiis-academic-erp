<?php

namespace Tests\Feature\Safety;

use App\Exceptions\AuditWriteFailedException;
use App\Models\GradeBatch;
use App\Models\GradeLog;
use App\Models\StudentGrade;
use App\Services\ForensicGradeLoggerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Safety\Concerns\BuildsDeletionFixtures;
use Tests\TestCase;

/** US3 / FR-012..015: grade logs are never lost, never attributed to a fallback user, mirrored to the ledger. */
class GradeLogProtectionTest extends TestCase
{
    use RefreshDatabase, BuildsDeletionFixtures;

    private int $gradeId;
    private int $batchId;

    protected function setUp(): void
    {
        parent::setUp();
        // the grading module is closed in production (CLOSED_MODULES); open it only for these tests
        $this->app->bind(\App\Http\Middleware\ModuleClosedMiddleware::class, fn () => new class {
            public function handle($request, \Closure $next, string $module = '')
            {
                return $next($request);
            }
        });
        config(['app.dev_bypass_secret' => 'phpunit-bypass']);
        $this->withHeader('X-Bypass-Shield', 'phpunit-bypass');
        $this->bootDeletionFixtures();

        $student = $this->makeStudent();
        $course = $this->makeCourse();
        $this->gradeId = $this->makeGrade($student, $course);
        $this->batchId = (int) DB::table('student_grades')->where('id', $this->gradeId)->value('grade_batch_id');
    }

    private function grade(): StudentGrade
    {
        return StudentGrade::findOrFail($this->gradeId);
    }

    private function change(?string $reason = null, string $new = '15')
    {
        return app(ForensicGradeLoggerService::class)->logChange($this->grade(), 'final_exam_grade', '10', $new, '127.0.0.1', 'phpunit', $reason);
    }

    private function setBatchStatus(string $status): void
    {
        DB::table('grade_batches')->where('id', $this->batchId)->update(['status' => $status]);
    }

    public function test_unauthenticated_change_has_no_user_one_fallback(): void
    {
        Auth::logout();

        try {
            $this->change();
            $this->fail('expected AuditWriteFailedException');
        } catch (AuditWriteFailedException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        $this->assertSame(0, DB::table('grade_logs')->count());
        $this->assertSame(0, DB::table('system_audit_trails')->whereIn('event_type', ['GRADE_UPDATED', 'GRADE_EDIT_AFTER_APPROVAL'])->count());
    }

    public function test_unlocked_batch_allows_null_reason_and_mirrors_to_the_ledger(): void
    {
        $this->actingAs($this->admin);
        $log = $this->change(null);

        $this->assertNull($log->reason, 'no canned reason is invented');
        $this->assertSame($this->admin->id, (int) $log->user_id);
        $this->assertNotNull($log->audit_entry_id);

        $entry = DB::table('system_audit_trails')->find($log->audit_entry_id);
        $this->assertSame('GRADE_UPDATED', $entry->event_type);
        $this->assertSame('student_grade', $entry->entity_type);
        $this->assertSame((string) $this->gradeId, $entry->entity_id);
        $this->assertSame((int) $this->admin->id, (int) $entry->user_id);
        $this->assertSame('{"final_exam_grade":"10"}', $entry->old_values);
        $this->assertSame('{"final_exam_grade":"15"}', $entry->new_values);
    }

    public function test_locked_batch_requires_a_real_arabic_reason(): void
    {
        $this->actingAs($this->admin);
        $this->setBatchStatus('HQ_APPROVED');

        foreach ([null, '', '  ', 'abc'] as $bad) {
            try {
                $this->change($bad);
                $this->fail('expected ValidationException');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('reason', $e->errors());
                $this->assertMatchesRegularExpression('/[\x{0600}-\x{06FF}]/u', $e->errors()['reason'][0]);
            }
        }
        $this->assertSame(0, DB::table('grade_logs')->count());

        $log = $this->change('تصحيح خطأ في رصد الدرجة');
        $this->assertSame('تصحيح خطأ في رصد الدرجة', $log->reason);
        $entry = DB::table('system_audit_trails')->find($log->audit_entry_id);
        $this->assertSame('GRADE_EDIT_AFTER_APPROVAL', $entry->event_type);
        $this->assertSame('تصحيح خطأ في رصد الدرجة', $entry->reason);
    }

    public function test_grade_log_is_immutable_via_model_builder_and_raw_sql(): void
    {
        $this->actingAs($this->admin);
        $log = $this->change();

        foreach ([
            fn () => $log->update(['new_value' => '99']),
            fn () => $log->delete(),
            fn () => GradeLog::withoutGlobalScopes()->where('id', $log->id)->update(['new_value' => '99']),
            fn () => GradeLog::withoutGlobalScopes()->where('id', $log->id)->delete(),
            fn () => GradeLog::withoutGlobalScopes()->where('id', $log->id)->increment('student_id'),
            fn () => DB::table('grade_logs')->where('id', $log->id)->update(['new_value' => '99']),
            fn () => DB::table('grade_logs')->where('id', $log->id)->delete(),
        ] as $i => $attempt) {
            try {
                $attempt();
                $this->fail("attempt {$i} should have failed");
            } catch (\Throwable $e) {
                $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e, "attempt {$i}");
            }
        }

        $this->assertSame('15', DB::table('grade_logs')->where('id', $log->id)->value('new_value'));
    }

    public function test_student_with_grade_logs_cannot_be_deleted_through_the_api(): void
    {
        $this->actingAs($this->admin);
        $this->change();
        $studentId = (int) $this->grade()->student_id;

        $this->deleteJson("/api/v1/students/{$studentId}")->assertStatus(409);

        $this->assertSame(1, DB::table('grade_logs')->count());
        $this->assertNotNull(DB::table('students')->find($studentId));
    }

    public function test_http_save_stores_the_entered_reason_and_no_canned_text(): void
    {
        $this->actingAs($this->admin);

        $this->postJson('/api/v1/grades/batch-save', [
            'batch_id' => $this->batchId,
            'grades' => [['id' => $this->gradeId, 'final_exam_grade' => 20]],
        ])->assertOk();

        $row = DB::table('grade_logs')->first();
        $this->assertNull($row->reason);
        $this->assertNotNull($row->audit_entry_id);

        $this->postJson('/api/v1/grades/batch-save', [
            'batch_id' => $this->batchId,
            'reason' => 'مراجعة ورقة الإجابة',
            'grades' => [['id' => $this->gradeId, 'final_exam_grade' => 21]],
        ])->assertOk();
        $this->assertSame('مراجعة ورقة الإجابة', DB::table('grade_logs')->orderByDesc('id')->value('reason'));
    }

    public function test_approval_events_are_queryable_by_entity_type_student_grade(): void
    {
        $this->actingAs($this->admin);
        $this->setBatchStatus('SUBMITTED_TO_HQ');

        $this->postJson("/api/v1/grades/batches/{$this->batchId}/approve-hq")->assertOk();

        $rows = DB::table('system_audit_trails')->where('entity_type', 'student_grade')
            ->where('entity_id', (string) $this->gradeId)->where('event_type', 'GRADE_APPROVED')->get();
        $this->assertCount(1, $rows);
        $this->assertSame('HQ_APPROVED', DB::table('grade_batches')->where('id', $this->batchId)->value('status'));
    }

    public function test_approval_fails_closed_when_the_ledger_cannot_write(): void
    {
        $this->actingAs($this->admin);
        $this->setBatchStatus('SUBMITTED_TO_HQ');
        DB::unprepared("CREATE TRIGGER t_block_audit BEFORE INSERT ON system_audit_trails BEGIN SELECT RAISE(ABORT, 'AUDIT_DOWN'); END;");

        $this->postJson("/api/v1/grades/batches/{$this->batchId}/approve-hq")
            ->assertStatus(500)->assertJsonPath('success', false);

        $this->assertSame('SUBMITTED_TO_HQ', DB::table('grade_batches')->where('id', $this->batchId)->value('status'));
        $this->assertSame(0, (int) DB::table('student_grades')->where('id', $this->gradeId)->value('is_locked'));
    }
}
