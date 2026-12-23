<?php

namespace Tests\Feature\Teachers;

use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Department;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StudyYear;
use App\Models\Teachers\Teacher;
use App\Models\Teachers\TeachingAssignment;
use App\Models\Teachers\TeachingClass;
use App\Models\Teachers\TeachingPeriod;
use App\Models\Teachers\TimetableEntry;
use App\Models\User;
use App\Services\Teachers\TeacherPostingService;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Carbon;
use Tests\Support\AcademicTestCase;

/** Base of the teachers department tests: module open, today is Monday 2027-02-01 inside the current year, branches A and B with their staff. */
abstract class TeachersTestCase extends AcademicTestCase
{
    protected AcademicYear $year;
    private int $serial = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-02-01 09:00:00');
        FeatureSwitch::set('teachers_affairs', true);
        $this->year = AcademicYear::query()->where('is_current', true)->first() ?? AcademicYear::query()->create([
            'code' => '2026-2027', 'name' => '2026-2027', 'start_date' => '2026-09-01', 'end_date' => '2027-06-30', 'is_current' => true,
        ]);
        $this->year->forceFill(['start_date' => '2026-09-01', 'end_date' => '2027-06-30', 'is_current' => true, 'is_locked' => false])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function hq(): User { return $this->userWithRole('hq_teachers_affairs'); }
    protected function staff(?Branch $branch = null): User { return $this->userWithRole('branch_teachers_affairs', $branch ?? $this->branchA); }

    /** A user of the branch (or of the general administration when null) holding exactly these permissions. */
    protected function userWith(array $codes, ?Branch $branch = null): User
    {
        $role = Role::create(['name' => 'probe_' . (++$this->serial), 'display_name' => 'دور اختبار', 'scope_type' => $branch ? 'BRANCH_SCOPE' : 'GLOBAL_SCOPE']);
        $role->permissions()->sync(Permission::query()->whereIn('code', $codes)->pluck('id')->all());

        return User::factory()->create(['role_id' => $role->id, 'branch_id' => $branch?->id, 'must_change_password' => false]);
    }

    protected function teacher(?Branch $branch = null, array $attributes = []): Teacher
    {
        $n = ++$this->serial;
        $branch ??= $this->branchA;
        $job = $attributes['job_title'] ?? 'TEACHER';
        $contract = $attributes['contract_type'] ?? 'APPOINTED';
        unset($attributes['job_title'], $attributes['contract_type']);
        $teacher = Teacher::create($attributes + [
            'file_number' => sprintf('T-%05d', 90000 + $n), 'branch_id' => $branch->id, 'full_name' => 'معلم اختبار ' . $n, 'gender' => 'MALE',
            'birth_date' => '1985-03-10', 'nationality' => 'ليبي', 'identity_number' => (string) (119850000000 + $n), 'phone' => '0912345678',
            'appointment_date' => '2015-09-01', 'service_start_date' => '2015-09-01', 'status' => Teacher::ACTIVE,
        ]);
        app(TeacherPostingService::class)->openPrimary($teacher, (int) $branch->id, $job, $contract, '2015-09-01', null);

        return $teacher;
    }

    /** Lesson times 1..$count of the branch: 08:00-08:45, 09:00-09:45, ... @return array<int, TeachingPeriod> keyed by period number */
    protected function periods(?Branch $branch = null, int $count = 5): array
    {
        $out = [];
        for ($i = 1; $i <= $count; $i++) {
            $out[$i] = TeachingPeriod::create(['branch_id' => ($branch ?? $this->branchA)->id, 'period_no' => $i, 'start_time' => sprintf('%02d:00', 7 + $i), 'end_time' => sprintf('%02d:45', 7 + $i)]);
        }

        return $out;
    }

    protected function teachingClass(?Branch $branch = null, array $attributes = []): TeachingClass
    {
        return TeachingClass::create($attributes + [
            'branch_id' => ($branch ?? $this->branchA)->id, 'academic_year_id' => $this->year->id, 'study_year_id' => $this->level()->id, 'name' => 'فصل ' . (++$this->serial),
        ]);
    }

    protected function level(): StudyYear
    {
        return StudyYear::query()->orderBy('level_order')->first() ?? StudyYear::create(['name' => 'السنة الأولى', 'level_order' => 1]);
    }

    protected function course(array $attributes = []): Course
    {
        $n = ++$this->serial;
        $department = Department::query()->first() ?? Department::create(['code' => 'DAWAH', 'name' => 'شعبة الدعوة وأصول الدين']);

        return Course::create($attributes + [
            'study_year_id' => $this->level()->id, 'department_id' => $department->id, 'academic_year_id' => $this->year->id, 'semester' => 1,
            'code' => 'CRS-' . $n, 'name' => 'مقرر ' . $n, 'weekly_hours' => 2,
        ]);
    }

    protected function assignment(Teacher $teacher, TeachingClass $class, ?Course $course = null, int $weekly = 2): TeachingAssignment
    {
        return TeachingAssignment::create([
            'branch_id' => $class->branch_id, 'academic_year_id' => $class->academic_year_id, 'teacher_id' => $teacher->id, 'teaching_class_id' => $class->id,
            'course_id' => ($course ?? $this->course())->id, 'weekly_periods' => $weekly, 'started_on' => '2026-09-01',
        ]);
    }

    /** A weekly lesson running since the start of the year. $weekday: 0 = Sunday. */
    protected function lesson(TeachingAssignment $assignment, int $weekday, TeachingPeriod $period): TimetableEntry
    {
        return TimetableEntry::create([
            'branch_id' => $assignment->branch_id, 'academic_year_id' => $assignment->academic_year_id, 'teaching_class_id' => $assignment->teaching_class_id,
            'teaching_assignment_id' => $assignment->id, 'teacher_id' => $assignment->teacher_id, 'weekday' => $weekday, 'teaching_period_id' => $period->id, 'valid_from' => '2026-09-01',
        ]);
    }
}
