<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\Branch;
use App\Models\Department;
use App\Models\GradeBatch;
use App\Models\Student;
use App\Models\StudyYear;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * يتحقق من أن مدير الفرع (branch_manager) يستطيع تنفيذ كل صلاحياته الممنوحة
 * على بيانات فرعه فقط، ولا يستطيع تنفيذ ما هو خارج صلاحياته أو بيانات فرع آخر.
 */
class BranchManagerPermissionsTest extends TestCase
{
    use RefreshDatabase;

    /** الصلاحيات الممنوحة لمدير الفرع في AcademicSystemSeeder */
    private const GRANTED = [
        'branches.view',
        // feature 010: the branch side of the teachers department
        'teachers.view', 'teachers.manage', 'teachers.notes', 'teachers.timetable.view', 'teachers.timetable.manage', 'teachers.attendance', 'teachers.transfers.request', 'teachers.reports',
        // feature 012: the branch's own textbook store; the central store is granted by the general manager
        'books.view', 'books.branch',
        // feature 013: every member of staff watches the videos
        'videos.view',
        'digital_books.view',
        // contract item 4: the branch's own store; the central store is granted by the general manager
        'warehouse.view', 'warehouse.branch',
        // contract item 4: the branch's own task board
        'tasks.view', 'tasks.manage',
        'students.view',
        'students.create',
        'students.approve_branch', // feature 002: branch finalises its own registrations (granted to every role holding students.create)
        'students.submit_hq',
        'students.transfer',
        'students.requests.submit', // client decision 2026-11-10: filing student requests has its own permission
        'attendance.view',
        'attendance.record',
        'attendance.reports',
        'attendance.edit_after_warning', // client decision 2026-11-11: only the branch manager edits attendance after an absence warning
        'grades.view',
        'grades.enter_coursework',
        'grades.enter_final',
        'grades.submit_batch',
        'curriculum.view',
        'reports.print_official',
        'rules.view', // feature 003: read-only view of the year rule sets (contracts/permissions.md)
        'enrollments.view', // feature 003: read-only view of own-branch enrollments
        'marks.view', // feature 004 (INTEGRATION 3.2): the branch enters and approves its own raw marks
        'marks.enter',
        'marks.approve_branch',
        'marks.unlock_request',
        'marks.seats_branch',
        'results.view', // feature 005 (INTEGRATION 3.2): the branch requests release, announces, files appeals and plans its own rollover
        'results.request_release',
        'results.announce',
        'appeals.file',
        'enrollment_changes.request',
        'marks.audit_view', // decision M-10: a branch manager reads the mark audit history of the own branch only
        'documents.issue_branch', // feature 006 (INTEGRATION 3.2): the branch issues and reprints the official documents of its own students
        'documents.reprint',
        'documents.archive.view', // 2.18.3: the branch opens the archive of its own documents
        // feature 008 (INTEGRATION 3.2): own-branch reports; never comparison, view_preliminary or settings.manage
        'reports.stats.gender',
        'reports.stats.subjects',
        'reports.stats.grades',
        'reports.stats.top_students',
        'reports.stats.lists',
        'reports.stats.admin',
        'reports.stats.periodic',
        'reports.stats.periodic.submit',
        'reports.export',
    ];

    /** صلاحيات مركزية أو خارج نطاق مدير الفرع يجب أن تُرفض */
    private const DENIED = [
        'branches.manage',
        'students.approve_hq',
        'admin_requests.view_central',
        'admin_requests.decide.grade_level',
        'admin_requests.decide.age_exception',
        'students.delete',
        'grades.approve_hq',
        'curriculum.manage',
        'users.manage',
        'audit.view',
        'windows.manage',
        'marks.approve_central', // feature 004: central approval, unlock decisions, central seats and confidential numbers stay at HQ
        'marks.unlock_decide',
        'marks.enter_diploma',
        'marks.seats_central',
        'marks.confidential_manage',
        'results.compute', // feature 005: central results work stays at HQ / the exams officer
        'results.approve_release',
        'results.recompute_request',
        'results.recompute_approve',
        'appeals.review',
        'appeals.decide',
        'enrollment_changes.decide',
        'enrollment_changes.apply_suspension',
        'rollover.override',
        'year.close',
    ];

    private User $manager;
    private Branch $ownBranch;
    private Branch $otherBranch;
    private Student $ownStudent;
    private Student $otherStudent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\AcademicSystemSeeder::class);
        User::query()->update(['must_change_password' => false]);

        $this->manager = User::where('email', 'manager.tip@iiis.sch.ly')->firstOrFail();
        $this->ownBranch = Branch::where('code', '01')->firstOrFail();
        $this->otherBranch = Branch::where('code', '02')->firstOrFail();

        $year = AcademicYear::where('is_current', true)->firstOrFail();
        $dept = Department::firstOrFail();
        $studyYear = StudyYear::firstOrFail();

        $this->ownStudent = $this->makeStudent($this->ownBranch, '119900000101', $dept, $studyYear, $year);
        $this->otherStudent = $this->makeStudent($this->otherBranch, '119900000202', $dept, $studyYear, $year);
    }

    private function makeStudent(Branch $branch, string $nationalId, Department $dept, StudyYear $studyYear, AcademicYear $year): Student
    {
        return Student::withoutGlobalScopes()->create([
            'national_id' => $nationalId,
            'branch_id' => $branch->id,
            'department_id' => $dept->id,
            'current_study_year_id' => $studyYear->id,
            'first_name' => 'طالب',
            'father_name' => 'أب',
            'grandfather_name' => 'جد',
            'family_name' => 'اختبار',
            'mother_name' => 'أم',
            'gender' => 'MALE',
            'birth_date' => '2005-05-01',
            'birth_place' => 'طرابلس',
            'phone' => '091-1111111',
            'guardian_phone' => '091-2222222',
            'study_type' => 'REGULAR',
            'academic_status' => 'ENROLLED_ACTIVE',
            'enrolled_academic_year_id' => $year->id,
        ]);
    }

    public function test_branch_manager_effective_permissions_match_the_granted_set_exactly()
    {
        $this->assertSame('branch_manager', $this->manager->role->name);
        $this->assertSame($this->ownBranch->id, (int) $this->manager->branch_id);

        $effective = $this->manager->role->permissions->pluck('code')->sort()->values()->all();
        $expected = collect(self::GRANTED)->sort()->values()->all();

        $this->assertSame($expected, $effective);
    }

    public function test_branch_manager_is_denied_every_permission_outside_the_branch_role()
    {
        foreach (self::DENIED as $code) {
            $this->assertFalse($this->manager->hasPermission($code), "صلاحية {$code} يجب ألا تكون متاحة لمدير الفرع");
        }
    }

    public function test_branch_manager_can_view_branch_directory_and_own_branch_details()
    {
        $this->actingAs($this->manager)->getJson('/api/v1/branches/directory')->assertOk();
        $this->actingAs($this->manager)->getJson("/api/v1/branches/{$this->ownBranch->id}/details")->assertOk();
    }

    public function test_branch_manager_cannot_view_another_branch_details()
    {
        $this->actingAs($this->manager)
            ->getJson("/api/v1/branches/{$this->otherBranch->id}/details")
            ->assertForbidden();
    }

    public function test_branch_manager_can_view_students_of_own_branch_only()
    {
        $this->actingAs($this->manager)->getJson('/api/v1/students')->assertOk();
        $this->actingAs($this->manager)->getJson("/api/v1/students/{$this->ownStudent->id}")->assertOk();
        $this->actingAs($this->manager)->getJson("/api/v1/students/{$this->otherStudent->id}")->assertNotFound();
    }

    public function test_branch_manager_can_create_a_student_note_for_own_student()
    {
        $this->actingAs($this->manager)
            ->postJson("/api/v1/students/{$this->ownStudent->id}/file/notes", ['note_text' => 'ملاحظة اختبار من مدير الفرع'])
            ->assertSuccessful();
    }

    public function test_branch_manager_can_submit_own_draft_student_to_hq()
    {
        $draft = $this->makeStudent($this->ownBranch, '119900000303', Department::firstOrFail(), StudyYear::firstOrFail(), AcademicYear::where('is_current', true)->firstOrFail());
        $draft->update(['academic_status' => 'NEW_DRAFT']);
        foreach (['BIRTH_CERT', 'BASIC_EDUCATION_CERT'] as $type) {
            \App\Models\StudentDocument::create([
                'student_id' => $draft->id, 'document_type' => $type, 'original_name' => $type . '.pdf', 'file_size' => 1024,
                'mime_type' => 'application/pdf', 'is_required' => true, 'file_path' => 'secure_vault/test/' . $type . '.enc',
                'file_hash' => 'x', 'uploaded_by' => $this->manager->id,
            ]);
        }

        $this->actingAs($this->manager)
            ->postJson("/api/v1/students/{$draft->id}/submit-hq")
            ->assertSuccessful()
            ->assertJsonPath('success', true);

        $this->assertSame('PENDING_HQ', $draft->fresh()->academic_status);
    }

    public function test_branch_manager_can_view_and_record_attendance_for_own_branch()
    {
        $this->actingAs($this->manager)->getJson('/api/v1/attendance/dashboard-stats')->assertOk();
        $this->actingAs($this->manager)->getJson('/api/v1/attendance/at-risk-students')->assertOk();

        $this->actingAs($this->manager)
            ->postJson("/api/v1/attendance/single-record/{$this->ownStudent->id}", ['status' => 'PRESENT', 'record_date' => now()->toDateString()])
            ->assertSuccessful();
    }

    /**
     * قسم الدراسة والامتحانات والكنترول مقفل حالياً (قريباً)، لذلك تُحجب واجهات الدرجات
     * بالدرع حتى لصاحب الصلاحية، ولا تصل أي عملية درجات إلى قاعدة البيانات.
     */
    public function test_grades_operations_are_locked_for_branch_manager_while_section_is_coming_soon()
    {
        $this->actingAs($this->manager)->getJson('/api/v1/grades/sheet?' . http_build_query([
            'branch_id' => $this->ownBranch->id,
            'academic_year_id' => AcademicYear::where('is_current', true)->value('id'),
            'department_id' => $this->ownStudent->department_id,
            'study_year_id' => $this->ownStudent->current_study_year_id,
            'semester' => 1,
        ]))->assertStatus(423)->assertJsonPath('status', 'shielded');

        $this->actingAs($this->manager)->postJson('/api/v1/grades/batch-save', [
            'batch_id' => 1,
            'grades' => [['id' => 1, 'coursework' => 1]],
        ])->assertStatus(423);

        $batch = GradeBatch::create([
            'batch_code' => 'BATCH-TEST-LOCK',
            'branch_id' => $this->ownBranch->id,
            'academic_year_id' => AcademicYear::where('is_current', true)->value('id'),
            'study_year_id' => $this->ownStudent->current_study_year_id,
            'department_id' => $this->ownStudent->department_id,
            'semester' => 1,
            'status' => 'DRAFT',
        ]);

        $this->actingAs($this->manager)
            ->postJson("/api/v1/grades/batches/{$batch->id}/submit-hq")
            ->assertStatus(423);

        $this->actingAs($this->manager)
            ->getJson('/api/v1/study-and-exams/dashboard')
            ->assertStatus(423);
    }

    public function test_branch_manager_can_issue_attendance_warning_for_own_student()
    {
        $this->actingAs($this->manager)
            ->postJson("/api/v1/attendance/issue-warning/{$this->ownStudent->id}", [
                'warning_level' => 'FIRST_WARNING',
                'unexcused_days' => 5,
            ])
            ->assertSuccessful();

        $this->actingAs($this->manager)
            ->postJson("/api/v1/attendance/issue-warning/{$this->otherStudent->id}", [
                'warning_level' => 'FIRST_WARNING',
                'unexcused_days' => 5,
            ])
            ->assertNotFound();
    }

    public function test_branch_manager_can_view_curriculum_courses()
    {
        $this->actingAs($this->manager)->getJson('/api/v1/courses')->assertOk();
    }

    public function test_branch_manager_can_print_official_certificate_for_own_student()
    {
        $this->actingAs($this->manager)
            ->getJson("/api/v1/students/{$this->ownStudent->id}/certificates/enrollment")
            ->assertSuccessful();
    }

    public function test_branch_manager_is_forbidden_from_central_actions()
    {
        $this->actingAs($this->manager)->postJson('/api/v1/branches', ['name' => 'فرع جديد', 'code' => '99'])->assertForbidden();
        // مسار الاعتماد المركزي للامتحانات محجوب بالدرع (ShieldedFeatureMiddleware) قبل فحص الصلاحية
        $this->actingAs($this->manager)->getJson('/api/v1/exams/pending-batches')->assertStatus(423);
        $this->actingAs($this->manager)->postJson("/api/v1/students/{$this->ownStudent->id}/approve-hq")->assertForbidden();
        $this->actingAs($this->manager)->getJson('/api/v1/audit/system-trails')->assertForbidden();
        $this->actingAs($this->manager)->postJson('/api/v1/courses', ['name' => 'مقرر'])->assertForbidden();
    }
}
