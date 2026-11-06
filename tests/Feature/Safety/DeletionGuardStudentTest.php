<?php

namespace Tests\Feature\Safety;

use App\Models\Branch;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Safety\Concerns\BuildsDeletionFixtures;
use Tests\TestCase;

/** US2 / FR-005, FR-008, FR-009: a student with academic records can never be hard-deleted. */
class DeletionGuardStudentTest extends TestCase
{
    use RefreshDatabase, BuildsDeletionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDeletionFixtures();
    }

    private function del(Student $s)
    {
        return $this->actingAs($this->admin)->deleteJson("/api/v1/students/{$s->id}");
    }

    private function assertBlocked($response, Student $s, string $needle): void
    {
        $response->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('code', 'DELETION_BLOCKED')
            ->assertJsonPath('alternative.action', 'archive');
        $this->assertStringContainsString('لا يمكن حذف', $response->json('message'));
        $this->assertStringContainsString($needle, $response->json('message'));
        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
        $this->assertNotEmpty($response->json('blockers'));
        $this->assertArrayHasKey('count', $response->json('blockers.0'));
        $this->assertNotNull(DB::table('students')->where('id', $s->id)->first(), 'student row must be intact');
        $this->assertSame(1, $this->auditRowsFor('DELETION_BLOCKED'));
        $this->assertSame(0, $this->auditRowsFor('STUDENT_DELETED_PERMANENTLY'));
    }

    public function test_student_with_grades_and_grade_logs_is_blocked_with_arabic_409_and_rows_intact(): void
    {
        $s = $this->makeStudent();
        $c = $this->makeCourse();
        $gid = $this->makeGrade($s, $c);
        $this->makeGradeLog($gid, $s, $c);

        $this->assertBlocked($this->del($s), $s, 'درجات');
        $this->assertSame(1, DB::table('student_grades')->where('student_id', $s->id)->count());
        $this->assertSame(1, DB::table('grade_logs')->where('student_id', $s->id)->count());
    }

    public function test_student_with_an_official_academic_number_is_blocked(): void
    {
        $s = $this->makeStudent(['academic_number' => '2026101999']);
        $this->assertBlocked($this->del($s), $s, 'رقم قيد');
    }

    public function test_student_with_attendance_is_blocked(): void
    {
        $s = $this->makeStudent();
        DB::table('student_attendance')->insert(['student_id' => $s->id, 'record_date' => '2026-10-01', 'status' => 'PRESENT', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertBlocked($this->del($s), $s, 'حضور');
    }

    public function test_student_with_a_transfer_is_blocked(): void
    {
        $s = $this->makeStudent();
        DB::table('student_transfers')->insert([
            'student_id' => $s->id, 'from_branch_id' => $this->branch->id, 'to_branch_id' => $this->branch->id,
            'requested_by' => $this->admin->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertBlocked($this->del($s), $s, 'تحويلات');
    }

    public function test_student_with_a_study_type_request_is_blocked(): void
    {
        $s = $this->makeStudent();
        DB::table('study_type_change_requests')->insert([
            'student_id' => $s->id, 'old_type' => 'REGULAR', 'new_type' => 'INTISAB', 'reason' => 'سبب كاف',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertBlocked($this->del($s), $s, 'صفة القيد');
    }

    public function test_student_with_an_issued_document_is_blocked(): void
    {
        $s = $this->makeStudent();
        DB::table('document_verifications')->insert([
            'document_uuid' => 'uuid-dg-1', 'document_type' => 'TRANSCRIPT', 'student_id' => $s->id, 'branch_id' => $this->branch->id,
            'hash_signature' => str_repeat('a', 64), 'metadata_payload' => '{}', 'issue_date' => '2026-10-01', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertBlocked($this->del($s), $s, 'وثائق');
    }

    public function test_an_archived_student_with_records_is_blocked_too(): void
    {
        $s = $this->makeStudent(['academic_number' => '2026101998', 'is_archived' => true, 'archived_at' => now()]);
        $this->assertBlocked($this->del($s), $s, 'رقم قيد');
    }

    public function test_a_numberless_draft_is_still_deletable_and_the_deletion_is_ledgered(): void
    {
        $s = $this->makeStudent(['academic_status' => 'PENDING_HQ']);

        $this->del($s)->assertOk()->assertJsonPath('success', true);

        $this->assertNull(DB::table('students')->where('id', $s->id)->first());
        $this->assertSame(1, $this->auditRowsFor('STUDENT_DELETED_PERMANENTLY'));
        $row = DB::table('system_audit_trails')->where('event_type', 'STUDENT_DELETED_PERMANENTLY')->first();
        $this->assertSame('student', $row->entity_type);
        $this->assertSame((string) $s->id, $row->entity_id);
        $this->assertNotNull($row->old_values);
        $this->assertSame(0, $this->auditRowsFor('DELETION_BLOCKED'));
    }

    public function test_counts_are_not_hidden_by_branch_scope(): void
    {
        // The guard counts with unscoped queries: a student of another branch with grades is still blocked.
        $other = Branch::create(['name' => 'فرع آخر', 'code' => 'ZZ9', 'city' => 'سبها', 'is_active' => true]);
        $s = $this->makeStudent(['branch_id' => $other->id]);
        $c = $this->makeCourse();
        $this->makeGrade($s, $c);

        $this->del($s)->assertStatus(409);
        $this->assertNotNull(DB::table('students')->where('id', $s->id)->first());
    }
}
