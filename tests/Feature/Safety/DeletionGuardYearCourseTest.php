<?php

namespace Tests\Feature\Safety;

use App\Models\AcademicYear;
use App\Models\BranchClass;
use App\Models\Course;
use App\Models\Department;
use App\Models\StudyYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Safety\Concerns\BuildsDeletionFixtures;
use Tests\TestCase;

/** US2 / FR-006, FR-007: academic years, courses, study years, departments and classes. */
class DeletionGuardYearCourseTest extends TestCase
{
    use RefreshDatabase, BuildsDeletionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDeletionFixtures();
    }

    private function emptyYear(): AcademicYear
    {
        return AcademicYear::create([
            'code' => '2031-2032', 'name' => '2031/2032', 'start_date' => '2031-09-01', 'end_date' => '2032-06-30',
            'is_current' => false, 'is_locked' => false, 'status' => 'DRAFT',
        ]);
    }

    public function test_year_with_grade_batches_is_blocked_with_409_not_422(): void
    {
        $y = $this->emptyYear();
        $s = $this->makeStudent();
        $c = $this->makeCourse($y->id, 'Y1');
        $this->makeGrade($s, $c, $y->id);

        $r = $this->actingAs($this->admin)->deleteJson("/api/v1/settings/years/{$y->id}");

        $r->assertStatus(409)->assertJsonPath('code', 'DELETION_BLOCKED')->assertJsonPath('success', false);
        $this->assertNotEmpty($r->json('blockers'));
        $this->assertNotNull(AcademicYear::find($y->id));
        $this->assertSame(1, $this->auditRowsFor('DELETION_BLOCKED'));
    }

    public function test_year_with_only_attendance_records_is_blocked_and_attendance_kept(): void
    {
        $y = $this->emptyYear();
        $s = $this->makeStudent();
        $attendanceId = \Illuminate\Support\Facades\DB::table('student_attendance')->insertGetId([
            'student_id' => $s->id, 'record_date' => '2031-10-01', 'status' => 'ABSENT',
            'academic_year_id' => $y->id, 'branch_id' => $s->branch_id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->admin)->deleteJson("/api/v1/settings/years/{$y->id}")
            ->assertStatus(409)->assertJsonPath('code', 'DELETION_BLOCKED');

        $this->assertNotNull(AcademicYear::find($y->id));
        $this->assertTrue(\Illuminate\Support\Facades\DB::table('student_attendance')->where('id', $attendanceId)->exists());
    }

    public function test_year_with_enrolled_students_is_blocked(): void
    {
        $y = $this->emptyYear();
        $this->makeStudent(['enrolled_academic_year_id' => $y->id]);

        $this->actingAs($this->admin)->deleteJson("/api/v1/settings/years/{$y->id}")
            ->assertStatus(409)->assertJsonPath('code', 'DELETION_BLOCKED');
        $this->assertNotNull(AcademicYear::find($y->id));
    }

    public function test_current_year_is_blocked_with_409(): void
    {
        $this->actingAs($this->admin)->deleteJson("/api/v1/settings/years/{$this->year->id}")
            ->assertStatus(409)->assertJsonPath('code', 'DELETION_BLOCKED');
        $this->assertNotNull(AcademicYear::find($this->year->id));
    }

    public function test_empty_year_is_still_deletable(): void
    {
        $y = $this->emptyYear();
        $this->actingAs($this->admin)->deleteJson("/api/v1/settings/years/{$y->id}")->assertOk();
        $this->assertNull(AcademicYear::find($y->id));
    }

    public function test_course_with_grades_is_deactivated_not_deleted(): void
    {
        $c = $this->makeCourse();
        $this->makeGrade($this->makeStudent(), $c);

        $this->actingAs($this->admin)->deleteJson("/api/v1/courses/{$c->id}")
            ->assertOk()->assertJsonPath('action', 'deactivated');

        $this->assertFalse((bool) Course::find($c->id)->is_active);
    }

    public function test_course_without_dependents_is_deleted(): void
    {
        $c = $this->makeCourse();
        $this->actingAs($this->admin)->deleteJson("/api/v1/courses/{$c->id}")
            ->assertOk()->assertJsonPath('action', 'deleted');
        $this->assertNull(Course::find($c->id));
    }

    public function test_study_year_with_students_is_blocked_409_and_empty_one_deleted(): void
    {
        $sy = StudyYear::create(['name' => 'مرحلة اختبار', 'level_order' => 77]);
        $this->makeStudent(['current_study_year_id' => $sy->id]);

        $this->actingAs($this->admin)->deleteJson("/api/v1/academic-structure/study-years/{$sy->id}")
            ->assertStatus(409)->assertJsonPath('code', 'DELETION_BLOCKED');
        $this->assertNotNull(StudyYear::find($sy->id));

        $empty = StudyYear::create(['name' => 'مرحلة فارغة', 'level_order' => 78]);
        $this->actingAs($this->admin)->deleteJson("/api/v1/academic-structure/study-years/{$empty->id}")->assertOk();
        $this->assertNull(StudyYear::find($empty->id));
    }

    public function test_department_with_students_is_blocked_409_and_empty_one_deleted(): void
    {
        $d = Department::create(['name' => 'قسم اختبار', 'code' => 'DG-D1']);
        $this->makeStudent(['department_id' => $d->id]);

        $this->actingAs($this->admin)->deleteJson("/api/v1/academic-structure/departments/{$d->id}")
            ->assertStatus(409)->assertJsonPath('code', 'DELETION_BLOCKED');
        $this->assertNotNull(Department::find($d->id));

        $e = Department::create(['name' => 'قسم فارغ', 'code' => 'DG-D2']);
        $this->actingAs($this->admin)->deleteJson("/api/v1/academic-structure/departments/{$e->id}")->assertOk();
        $this->assertNull(Department::find($e->id));
    }

    public function test_class_with_current_students_is_blocked_409_and_empty_one_deleted(): void
    {
        $full = BranchClass::create(['branch_id' => $this->branch->id, 'name' => 'فصل ممتلئ', 'stage' => 'x', 'max_capacity' => 30, 'current_students' => 5, 'available_seats' => 25]);
        $this->actingAs($this->admin)->deleteJson("/api/v1/academic-structure/classes/{$full->id}")
            ->assertStatus(409)->assertJsonPath('code', 'DELETION_BLOCKED');
        $this->assertNotNull(BranchClass::find($full->id));

        $empty = BranchClass::create(['branch_id' => $this->branch->id, 'name' => 'فصل فارغ', 'stage' => 'x', 'max_capacity' => 30, 'current_students' => 0, 'available_seats' => 30]);
        $this->actingAs($this->admin)->deleteJson("/api/v1/academic-structure/classes/{$empty->id}")->assertOk();
        $this->assertNull(BranchClass::find($empty->id));
    }
}
