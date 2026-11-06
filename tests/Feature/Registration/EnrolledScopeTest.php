<?php

namespace Tests\Feature\Registration;

use App\Models\Student;

/**
 * US3 / FR-022, Constitution I: files that are not (yet) enrolled never count as enrolled students.
 */
class EnrolledScopeTest extends RegistrationTestCase
{
    private function addFiles(): void
    {
        $this->makeStudentIn($this->branchA, '300000000001', 'PENDING_HQ');
        $this->makeStudentIn($this->branchA, '300000000002', 'REJECTED_REVISION');
        $this->makeStudentIn($this->branchA, '300000000003', 'NEW_DRAFT');
    }

    public function test_registry_statistics_count_only_registered_students(): void
    {
        $before = $this->actingAs($this->gm)->getJson('/api/v1/students/registry')->assertOk()->json('stats');
        $this->addFiles();
        $after = $this->actingAs($this->gm)->getJson('/api/v1/students/registry')->assertOk()->json('stats');

        foreach (['total', 'male', 'female', 'regular', 'intisab', 'active'] as $key) {
            $this->assertSame($before[$key], $after[$key], "registry stat {$key} must ignore unenrolled files");
        }
    }

    public function test_dashboard_counters_exclude_pending_rejected_and_draft_files_from_the_student_total(): void
    {
        $before = $this->actingAs($this->gm)->getJson('/api/v1/hq/dashboard?refresh=1')->assertOk()->json('kpis');
        $this->addFiles();
        $after = $this->actingAs($this->gm)->getJson('/api/v1/hq/dashboard?refresh=1')->assertOk()->json('kpis');

        $this->assertSame($before['total_students'], $after['total_students']);
        $this->assertSame($before['enrolled_students'], $after['enrolled_students']);
        $this->assertSame($before['pending_students'] + 1, $after['pending_students']);
        $this->assertSame($before['draft_students'] + 1, $after['draft_students']);
    }

    public function test_attendance_rosters_never_list_unenrolled_files(): void
    {
        $this->addFiles();

        $sheet = $this->actingAs($this->managerA)->getJson('/api/v1/attendance/sheet?branch_id=' . $this->branchA->id)->assertOk();
        $ids = collect($sheet->json('data') ?? $sheet->json('students') ?? [])->pluck('student_id')->all();
        $unenrolled = Student::withoutGlobalScopes()->whereIn('academic_status', ['PENDING_HQ', 'REJECTED_REVISION', 'NEW_DRAFT'])->pluck('id')->all();

        $this->assertNotEmpty($unenrolled);
        $this->assertEmpty(array_intersect($ids, $unenrolled));
        $this->assertContains($this->studentA->id, $ids);
    }

    public function test_the_enrolled_scope_matches_only_enrolled_active(): void
    {
        $this->addFiles();

        $this->assertSame(
            Student::withoutGlobalScopes()->where('academic_status', 'ENROLLED_ACTIVE')->count(),
            Student::withoutGlobalScopes()->enrolled()->count()
        );
    }
}
