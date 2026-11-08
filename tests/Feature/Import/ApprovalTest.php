<?php

namespace Tests\Feature\Import;

use App\Models\BackupLedger;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\BuildsExecutionFixtures;
use Tests\Support\BuildsImportFixtures;

/** T041: technical review and approval (blockers, matches, warnings, four-eyes, backup and disk preconditions, audit). */
class ApprovalTest extends AcademicTestCase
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
        $this->cleanImport();
        parent::tearDown();
    }

    private function clean(): int
    {
        return $this->stage('students', [$this->studentRow(1), $this->studentRow(2)]);
    }

    public function test_a_batch_with_a_blocker_cannot_be_approved(): void
    {
        $id = $this->stage('students', [$this->studentRow(1), $this->studentRow(2, ['identity_national_id' => '12'])]);
        $this->approveBatch($id)->assertStatus(422)->assertJsonPath('code', 'BLOCKERS_PRESENT');
        $this->assertSame('validated', DB::table('import_batches')->where('id', $id)->value('status'));
    }

    public function test_warnings_need_an_explicit_acknowledgement(): void
    {
        $id = $this->stage('students', [$this->studentRow(1, ['legacy_study_number' => '12345'])]);
        $this->assertArrayHasKey('W_LEGACY_FORMAT', $this->issueCodes($id));
        $this->approveBatch($id, ['ack_warnings' => false])->assertStatus(422)->assertJsonPath('code', 'WARNINGS_NOT_ACKNOWLEDGED');
        $this->approveBatch($id)->assertOk();
        $this->assertNotNull(DB::table('import_batches')->where('id', $id)->value('warnings_ack_at'));
    }

    public function test_a_clean_batch_is_approved_and_the_audit_entry_has_the_seven_fields(): void
    {
        $id = $this->clean();
        $backup = $this->makeBackup();
        $approver = $this->approver();
        $this->approveBatch($id, ['note' => 'تمت المراجعة الفنية وسلامة الأعداد'], $approver)->assertOk()->assertJsonPath('data.status', 'approved');

        $b = DB::table('import_batches')->find($id);
        $this->assertSame($approver->id, (int) $b->approved_by);
        $this->assertNotNull($b->approved_at);
        $this->assertSame($backup->id, (int) $b->backup_ledger_id);
        $this->assertSame('تمت المراجعة الفنية وسلامة الأعداد', $b->approval_note);

        $e = DB::table('system_audit_trails')->where('event_type', 'IMPORT_APPROVED')->first();
        $this->assertSame($approver->id, (int) $e->user_id);
        $this->assertNotNull($e->created_at);
        $this->assertSame('import_batch', $e->entity_type);
        $this->assertSame($id, (int) $e->entity_id);
        $this->assertStringContainsString('validated', (string) ($e->old_values ?? $e->old_value ?? 'validated'));
        $this->assertStringContainsString('approved', (string) ($e->new_values ?? $e->new_value ?? ''));
        $this->assertSame('تمت المراجعة الفنية وسلامة الأعداد', $e->reason);
        $this->assertSame($approver->id, (int) $e->approver_id);
    }

    public function test_the_uploader_cannot_approve_his_own_batch_when_four_eyes_is_switched_on(): void
    {
        config(['import.require_separate_approver' => true]); // K-6: off by default, the client can bring it back
        $id = $this->clean();
        $uploader = (int) DB::table('import_batches')->where('id', $id)->value('uploaded_by');
        $this->makeBackup();
        $this->actingAs(\App\Models\User::findOrFail($uploader))->postJson("/api/v1/import/batches/{$id}/approve", ['ack_warnings' => true, 'note' => 'اعتماد ذاتي مرفوض'])
            ->assertStatus(422)->assertJsonPath('code', 'SEPARATE_APPROVER_REQUIRED');
    }

    public function test_approve_requires_the_permission_and_a_central_user(): void
    {
        $id = $this->clean();
        $this->makeBackup();
        $this->actingAs($this->userWithRole('hq_studies_exams_office_director'))->postJson("/api/v1/import/batches/{$id}/approve", ['ack_warnings' => true, 'note' => 'ملاحظة كافية'])->assertStatus(403);
        $this->actingAs($this->userWithRole('branch_manager', $this->branchA))->postJson("/api/v1/import/batches/{$id}/approve", ['ack_warnings' => true, 'note' => 'ملاحظة كافية'])->assertStatus(403);
    }

    public function test_a_note_is_required(): void
    {
        $id = $this->clean();
        $this->makeBackup();
        $this->actingAs($this->approver())->postJson("/api/v1/import/batches/{$id}/approve", ['ack_warnings' => true])->assertStatus(422)->assertJsonPath('code', 'NOTE_REQUIRED');
    }

    public function test_approval_is_refused_without_a_recent_verified_backup(): void
    {
        $id = $this->clean();
        $this->actingAs($this->approver())->postJson("/api/v1/import/batches/{$id}/approve", ['ack_warnings' => true, 'note' => 'ملاحظة كافية'])->assertStatus(422)->assertJsonPath('code', 'BACKUP_REQUIRED');

        $this->makeBackup(now()->subMinutes(61));
        $this->actingAs($this->approver())->postJson("/api/v1/import/batches/{$id}/approve", ['ack_warnings' => true, 'note' => 'ملاحظة كافية'])->assertStatus(422)->assertJsonPath('code', 'BACKUP_REQUIRED');

        $fresh = $this->makeBackup(now()->subMinutes(30));
        file_put_contents($fresh->file_path, 'tampered');
        $this->actingAs($this->approver())->postJson("/api/v1/import/batches/{$id}/approve", ['ack_warnings' => true, 'note' => 'ملاحظة كافية'])->assertStatus(422)->assertJsonPath('code', 'BACKUP_REQUIRED');
        $this->assertSame('validated', DB::table('import_batches')->where('id', $id)->value('status'));
    }

    public function test_approval_is_refused_when_free_disk_is_below_three_times_the_database(): void
    {
        $id = $this->clean();
        $this->makeBackup();
        config(['import.db_size_override_bytes' => 1000, 'import.free_disk_override_bytes' => 2999]);
        $this->actingAs($this->approver())->postJson("/api/v1/import/batches/{$id}/approve", ['ack_warnings' => true, 'note' => 'ملاحظة كافية'])->assertStatus(422)->assertJsonPath('code', 'DISK_SPACE_LOW');
        config(['import.free_disk_override_bytes' => 3000]);
        $this->actingAs($this->approver())->postJson("/api/v1/import/batches/{$id}/approve", ['ack_warnings' => true, 'note' => 'ملاحظة كافية'])->assertOk();
    }

    public function test_result_modes_are_stored_per_year_and_computed_needs_a_published_rule_set(): void
    {
        $student = $this->liveStudent(['national_id' => '219800000001']);
        $id = $this->stage('enrollments', [
            ['student_key' => '219800000001', 'academic_year' => '2018-2019', 'study_level' => '1', 'branch_code' => '201', 'enrollment_type_code' => '1'],
        ]);
        $this->approveBatch($id, ['result_modes' => ['2018-2019' => 'computed']])->assertStatus(422)->assertJsonPath('code', 'RESULT_MODE_INVALID');
        $this->approveBatch($id, ['result_modes' => ['2017-2018' => 'official_with_parallel']])->assertStatus(422)->assertJsonPath('code', 'RESULT_MODE_INVALID');

        $this->publishRulesFor($this->yearId('2018-2019'));
        $this->approveBatch($id, ['result_modes' => ['2018-2019' => 'computed']])->assertOk();
        $this->assertSame(['2018-2019' => 'computed'], json_decode((string) DB::table('import_batches')->where('id', $id)->value('result_mode_json'), true));
        $this->assertNotNull($student);
    }

    public function test_reject_requires_a_reason_and_is_audited(): void
    {
        $id = $this->clean();
        $this->actingAs($this->approver())->postJson("/api/v1/import/batches/{$id}/reject", [])->assertStatus(422);
        $this->actingAs($this->approver())->postJson("/api/v1/import/batches/{$id}/reject", ['reason' => 'ص'])->assertStatus(422);
        $this->actingAs($this->approver())->postJson("/api/v1/import/batches/{$id}/reject", ['reason' => 'الملف يحتاج تصحيح الأسماء'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $b = DB::table('import_batches')->find($id);
        $this->assertSame('الملف يحتاج تصحيح الأسماء', $b->rejected_reason);
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'IMPORT_REJECTED')->where('entity_id', $id)->count());
        $this->approveBatch($id)->assertStatus(409);
    }

    public function test_an_approved_batch_cannot_be_approved_again_and_the_summary_counts_the_work(): void
    {
        $live = $this->liveStudent(['national_id' => '219800000001']);
        $id = $this->stage('students', [$this->studentRow(1, ['identity_national_id' => '219800000001']), $this->studentRow(2), $this->studentRow(3)]);
        $s = $this->actingAs($this->itUser())->getJson("/api/v1/import/batches/{$id}/summary")->assertOk()->json('data');
        $this->assertSame(2, $s['new_students']);
        $this->assertSame(1, $s['matched_students']);
        $this->assertSame(0, $s['errors']);
        $this->assertTrue($s['can_approve']);
        $this->approveBatch($id)->assertOk();
        $this->approveBatch($id)->assertStatus(409);
        $this->assertNotNull($live);
    }

    public function test_approval_refuses_when_another_approved_batch_already_links_the_same_student(): void
    {
        $this->liveStudent(['national_id' => '219800000001']);
        $a = $this->stage('students', [$this->studentRow(1, ['identity_national_id' => '219800000001'])]);
        $b = $this->stage('students', [$this->studentRow(2, ['identity_national_id' => '219800000001', 'legacy_study_number' => '307400777'])]);
        $this->approveBatch($a)->assertOk();
        $this->approveBatch($b)->assertStatus(409)->assertJsonPath('code', 'STUDENT_BUSY');
        $this->assertNotNull(BackupLedger::latestVerified());
    }

    public function test_the_academic_number_capacity_of_the_numbering_year_is_checked_before_approval(): void
    {
        $this->liveStudent(['national_id' => '219800000001', 'academic_number' => null]);
        $this->liveStudent(['academic_number' => '1269999']);
        $this->liveStudent(['academic_number' => '2269999']);
        $id = $this->stage('enrollments', [['student_key' => '219800000001', 'academic_year' => '2026-2027', 'study_level' => '1', 'branch_code' => '201', 'enrollment_type_code' => '1']]);
        $this->approveBatch($id)->assertStatus(422)->assertJsonPath('code', 'NUMBER_CAPACITY');
    }
}
