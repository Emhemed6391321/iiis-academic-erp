<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Department;
use App\Models\ExcuseRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\StudyYear;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExcuseReviewAndBatchImportRulesTest extends TestCase
{
    use RefreshDatabase;

    private Branch $own;
    private Branch $other;
    private User $admin;
    private User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\AcademicSystemSeeder::class);
        User::query()->update(['must_change_password' => false]);

        $this->own = Branch::where('code', '01')->firstOrFail();
        $this->other = Branch::where('code', '02')->firstOrFail();

        $this->admin = User::factory()->create([
            'role_id' => Role::where('name', 'super_admin')->firstOrFail()->id,
            'branch_id' => null,
            'must_change_password' => false,
        ]);

        $role = Role::create(['name' => 'branch_reviewer_test', 'display_name' => 'مراجع فرع', 'scope_type' => 'BRANCH_SCOPE']);
        $role->permissions()->sync(Permission::whereIn('code', ['APPROVE_STUDENT_DATA', 'students.create', 'students.view'])->pluck('id'));
        $this->reviewer = User::factory()->create([
            'role_id' => $role->id,
            'branch_id' => $this->own->id,
            'must_change_password' => false,
        ]);
    }

    private function student(Branch $branch, string $nid): Student
    {
        $year = AcademicYear::where('is_current', true)->first()
            ?? AcademicYear::create(['name' => '2026/2027', 'code' => 'AY-EX', 'start_date' => '2026-09-01', 'end_date' => '2027-06-30', 'is_current' => true]);
        $studyYear = StudyYear::first() ?? StudyYear::create(['name' => 'السنة الأولى', 'level_order' => 1]);
        $dept = Department::first() ?? Department::create(['name' => 'الشريعة', 'code' => 'SHR-EX']);

        return Student::create([
            'first_name' => 'طالب', 'father_name' => 'أب', 'grandfather_name' => 'جد', 'family_name' => 'ع' . $nid,
            'mother_name' => 'أم', 'national_id' => $nid, 'birth_date' => '2005-01-01', 'birth_place' => 'طرابلس',
            'gender' => 'MALE', 'nationality' => 'ليبي', 'nationality_category' => 'LIBYAN',
            'phone' => '0911234567', 'guardian_phone' => '0921234567',
            'branch_id' => $branch->id, 'current_study_year_id' => $studyYear->id,
            'enrolled_academic_year_id' => $year->id, 'academic_year_id' => $year->id, 'department_id' => $dept->id,
            'academic_status' => 'ENROLLED_ACTIVE', 'study_type' => 'REGULAR', 'is_archived' => false,
            'academic_number' => 'ACN-' . $nid,
        ]);
    }

    private function excuse(Student $s, string $status = 'PENDING'): ExcuseRequest
    {
        return ExcuseRequest::forceCreate([
            'student_id' => $s->id, 'start_date' => '2026-10-05', 'end_date' => '2026-10-07',
            'reason' => 'مرض', 'status' => $status,
        ]);
    }

    private function att(Student $s, string $date, string $status): StudentAttendance
    {
        return StudentAttendance::withoutGlobalScopes()->forceCreate([
            'student_id' => $s->id, 'branch_id' => $s->branch_id, 'record_date' => $date, 'status' => $status,
        ]);
    }

    public function test_approval_turns_absence_in_range_into_excused_and_keeps_present_and_late(): void
    {
        $s = $this->student($this->own, '100000000001');
        $e = $this->excuse($s);
        $abs = $this->att($s, '2026-10-05', 'ABSENT');
        $present = $this->att($s, '2026-10-06', 'PRESENT');
        $late = $this->att($s, '2026-10-07', 'LATE');
        $outside = $this->att($s, '2026-10-08', 'ABSENT');

        $this->actingAs($this->reviewer)
            ->postJson("/api/v1/excuses/{$e->id}/review", ['status' => 'APPROVED', 'review_notes' => 'تقرير طبي'])
            ->assertOk()->assertJsonPath('success', true);

        $this->assertSame('EXCUSED', $abs->fresh()->status);
        $this->assertSame('PRESENT', $present->fresh()->status);
        $this->assertSame('LATE', $late->fresh()->status);
        $this->assertSame('ABSENT', $outside->fresh()->status);
        $this->assertSame('APPROVED', $e->fresh()->status);
        $this->assertSame('تقرير طبي', $e->fresh()->review_notes);
        $this->assertSame($this->reviewer->id, (int) $e->fresh()->reviewed_by);
        $this->assertDatabaseHas('system_audit_trails', ['event_type' => 'EXCUSE_APPROVED']);
    }

    /** 2.46.2: record_date is stored with 00:00:00, so the only (or last) day of an excuse used to stay unexcused */
    public function test_approval_reaches_a_one_day_excuse_and_the_last_day_of_a_longer_one(): void
    {
        $s = $this->student($this->own, '100000000009');
        $before = $this->att($s, '2026-10-04', 'ABSENT_UNEXCUSED');
        $first = $this->att($s, '2026-10-05', 'ABSENT_UNEXCUSED');
        $last = $this->att($s, '2026-10-07', 'ABSENT_UNEXCUSED');
        $single = $this->att($s, '2026-10-12', 'ABSENT_UNEXCUSED');
        $after = $this->att($s, '2026-10-13', 'ABSENT_UNEXCUSED');
        $long = $this->excuse($s);
        $day = ExcuseRequest::forceCreate(['student_id' => $s->id, 'start_date' => '2026-10-12', 'end_date' => '2026-10-12', 'reason' => 'مرض', 'status' => 'PENDING']);

        foreach ([$long, $day] as $e) {
            $this->actingAs($this->reviewer)->postJson("/api/v1/excuses/{$e->id}/review", ['status' => 'APPROVED'])->assertOk();
        }

        $this->assertSame(['ABSENT_UNEXCUSED', 'EXCUSED', 'EXCUSED', 'EXCUSED', 'ABSENT_UNEXCUSED'],
            array_map(fn ($a) => $a->fresh()->status, [$before, $first, $last, $single, $after]));
    }

    public function test_rejection_leaves_attendance_alone(): void
    {
        $s = $this->student($this->own, '100000000002');
        $e = $this->excuse($s);
        $abs = $this->att($s, '2026-10-05', 'ABSENT');

        $this->actingAs($this->reviewer)
            ->postJson("/api/v1/excuses/{$e->id}/review", ['status' => 'REJECTED'])->assertOk();

        $this->assertSame('ABSENT', $abs->fresh()->status);
        $this->assertSame('REJECTED', $e->fresh()->status);
    }

    public function test_decided_excuse_cannot_be_decided_again(): void
    {
        $s = $this->student($this->own, '100000000003');
        $e = $this->excuse($s, 'REJECTED');

        $this->actingAs($this->reviewer)
            ->postJson("/api/v1/excuses/{$e->id}/review", ['status' => 'APPROVED'])
            ->assertStatus(422)->assertJsonPath('success', false);

        $this->assertSame('REJECTED', $e->fresh()->status);
    }

    public function test_branch_reviewer_cannot_decide_excuse_of_another_branch(): void
    {
        $s = $this->student($this->other, '200000000004');
        $e = $this->excuse($s);

        $this->actingAs($this->reviewer)
            ->postJson("/api/v1/excuses/{$e->id}/review", ['status' => 'APPROVED'])
            ->assertStatus(403);

        $this->assertSame('PENDING', $e->fresh()->status);
    }

    public function test_global_admin_can_decide_any_branch(): void
    {
        $s = $this->student($this->other, '200000000005');
        $e = $this->excuse($s);

        $this->actingAs($this->admin)
            ->postJson("/api/v1/excuses/{$e->id}/review", ['status' => 'APPROVED'])->assertOk();
        $this->assertSame('APPROVED', $e->fresh()->status);
    }

    private function importRow(array $over = []): array
    {
        return array_merge([
            'national_id' => '120050099001', 'first_name' => 'عمر', 'father_name' => 'خالد', 'grandfather_name' => 'إبراهيم',
            'family_name' => 'الزواري', 'mother_name' => 'حنان', 'gender' => 'ذكر', 'birth_date' => '2009-06-15',
            'birth_place' => 'طرابلس', 'phone' => '0911112233', 'guardian_phone' => '0922223344', 'study_type' => 'نظامي',
        ], $over);
    }

    private function importPayload(array $rows): array
    {
        $this->student($this->own, '100000000009'); // makes sure a current year, study year and department exist
        return [
            'default_branch_id' => $this->own->id,
            'default_department_id' => Department::first()->id,
            'default_study_year_id' => StudyYear::first()->id,
            'students' => $rows,
        ];
    }

    public function test_branch_user_cannot_use_batch_import(): void
    {
        $payload = $this->importPayload([$this->importRow()]);
        $this->actingAs($this->reviewer)->postJson('/api/v1/students/import-batch', $payload)->assertStatus(403);
        $this->assertDatabaseMissing('students', ['national_id' => '120050099001']);
    }

    public function test_import_follows_the_registration_requirements_for_the_phones(): void
    {
        $req = \App\Services\Registration\RegistrationRequirementsRepository::defaults();
        foreach ($req['fields'] as $i => $f) {
            if (in_array($f['key'], ['phone', 'guardian_phone'], true)) {
                $req['fields'][$i]['required'] = false;
            }
        }
        \App\Services\AdminSettingsService::setSetting(\App\Services\Registration\RegistrationRequirementsRepository::KEY, $req, 'registration', null, 'json', $this->admin->id);

        $payload = $this->importPayload([
            $this->importRow(['national_id' => '120050099011', 'phone' => '', 'guardian_phone' => '']),
            $this->importRow(['national_id' => '120050099012', 'birth_place' => '']),
        ]);

        $res = $this->actingAs($this->admin)->postJson('/api/v1/students/import-batch', $payload);
        $res->assertOk()->assertJsonPath('imported_count', 1)->assertJsonPath('failed_count', 1);
        $this->assertDatabaseHas('students', ['national_id' => '120050099011']);
        $this->assertDatabaseMissing('students', ['national_id' => '120050099012']); // birth place is still mandatory
    }

    public function test_import_rejects_blank_required_values_unknown_branch_and_never_creates_a_branch(): void
    {
        $before = Branch::count();
        $payload = $this->importPayload([
            $this->importRow(['national_id' => '120050099001', 'phone' => '']),
            $this->importRow(['national_id' => '120050099002', 'gender' => '']),
            $this->importRow(['national_id' => '120050099003', 'birth_place' => '']),
            $this->importRow(['national_id' => '120050099004', 'branch' => 'فرع غير موجود تماما']),
            $this->importRow(['national_id' => '120050099005']),
        ]);

        $res = $this->actingAs($this->admin)->postJson('/api/v1/students/import-batch', $payload);
        $res->assertOk()->assertJsonPath('imported_count', 1)->assertJsonPath('failed_count', 4);

        $this->assertSame($before, Branch::count());
        $this->assertDatabaseMissing('students', ['national_id' => '120050099001']);
        $this->assertDatabaseHas('students', ['national_id' => '120050099005', 'phone' => '0911112233']);
        foreach ($res->json('errors') as $err) {
            $this->assertStringNotContainsStringIgnoringCase('SQLSTATE', $err['error']);
        }
    }

    public function test_import_duplicate_check_sees_students_of_every_branch(): void
    {
        $this->student($this->other, '120050099010');
        $payload = $this->importPayload([$this->importRow(['national_id' => '120050099010'])]);

        $res = $this->actingAs($this->admin)->postJson('/api/v1/students/import-batch', $payload);
        $res->assertStatus(422)->assertJsonPath('failed_count', 1);
        $this->assertStringContainsString('مسجل مسبقاً', $res->json('errors.0.error'));
        $this->assertStringNotContainsStringIgnoringCase('SQLSTATE', $res->json('errors.0.error'));
    }

    public function test_data_quality_checks_documents_table_and_export_honours_fields(): void
    {
        $s = $this->student($this->own, '100000000020');
        \App\Models\StudentDocument::withoutGlobalScopes()->forceCreate([
            'student_id' => $s->id, 'document_type' => 'NATIONAL_ID_CARD', 'file_path' => 'x/y.pdf',
            'file_hash' => str_repeat('a', 64), 'uploaded_by' => $this->admin->id,
        ]);

        $res = $this->actingAs($this->admin)->postJson('/api/v1/students/data-quality/audit', [
            'fields' => ['national_id_doc', 'birth_certificate_doc'],
        ]);
        $res->assertOk();
        $roster = collect($res->json('data.students_roster'))->firstWhere('id', $s->id);
        $this->assertNotNull($roster);
        $this->assertSame('100000000020', $roster['national_id']);
        $keys = array_column($roster['missing_fields'], 'key');
        $this->assertSame(['birth_certificate_doc'], $keys);

        $csv = $this->actingAs($this->admin)->get('/api/v1/students/data-quality/export?' . http_build_query([
            'fields' => ['birth_certificate_doc'], 'search' => 'zzzz-no-match',
        ]));
        $csv->assertOk();
        $this->assertStringNotContainsString('ACN-100000000020', $csv->streamedContent());
    }

    private function equivalencyKeysFor(Student $s): array
    {
        $res = $this->actingAs($this->admin)->postJson('/api/v1/students/data-quality/audit', ['fields' => ['equivalency_doc']]);
        $res->assertOk();
        $row = collect($res->json('data.students_roster'))->firstWhere('id', $s->id);

        return $row ? array_column($row['missing_fields'], 'key') : [];
    }

    public function test_equivalency_doc_is_required_only_for_direct_entrants_to_level_two_or_more(): void
    {
        $first = $this->student($this->own, '100000000031');
        $this->assertSame([], $this->equivalencyKeysFor($first));

        $direct = $this->student($this->own, '100000000032');
        $level2 = StudyYear::where('level_order', '>=', 2)->first()
            ?? StudyYear::create(['name' => 'السنة الثانية', 'level_order' => 2]);
        \Illuminate\Support\Facades\DB::table('student_enrollments')->insert([
            'student_id' => $direct->id, 'academic_year_id' => $direct->enrolled_academic_year_id,
            'study_year_id' => $level2->id, 'branch_id' => $direct->branch_id, 'enrollment_type' => 'NEW',
            'source' => 'MANUAL', 'annual_status' => 'ENROLLED', 'active_slot' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame(['equivalency_doc'], $this->equivalencyKeysFor($direct));

        \App\Models\StudentDocument::withoutGlobalScopes()->forceCreate([
            'student_id' => $direct->id, 'document_type' => 'EQUIVALENCY_CERT', 'file_path' => 'x/e.pdf',
            'file_hash' => str_repeat('b', 64), 'uploaded_by' => $this->admin->id,
        ]);
        $this->assertSame([], $this->equivalencyKeysFor($direct));
    }

    public function test_removed_field_keys_are_ignored_not_rejected(): void
    {
        $this->student($this->own, '100000000033');
        $this->actingAs($this->admin)->postJson('/api/v1/students/data-quality/audit', [
            'fields' => ['username', 'bus_route', 'registration_type', 'skills', 'email'],
        ])->assertOk()->assertJsonPath('data.summary.selected_fields_count', 1);
    }
}
