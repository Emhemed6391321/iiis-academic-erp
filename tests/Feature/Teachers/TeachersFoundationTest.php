<?php

namespace Tests\Feature\Teachers;

use App\Models\Role;
use App\Models\Teachers\Teacher;
use App\Models\Teachers\TeacherPosting;
use App\Models\Teachers\TimetableEntry;
use App\Services\Teachers\TeacherPostingService;
use App\Services\Teachers\TeachingCalendar;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/** The shared base of feature 010: tables, roles, visibility, postings and the calendar. */
class TeachersFoundationTest extends TeachersTestCase
{
    public function test_migrations_can_run_twice_and_the_new_roles_hold_their_permissions(): void
    {
        foreach (glob(database_path('migrations/2027_03_28_00000*_*.php')) as $file) {
            (require $file)->up();
        }

        $this->assertSame(12, DB::table('permissions')->where('module', 'teachers')->count());
        $this->assertSame(1, Role::where('name', 'hq_teachers_affairs')->count());
        $this->assertTrue($this->hq()->hasPermission('teachers.archive'));
        $this->assertTrue($this->staff()->hasPermission('teachers.timetable.manage'));
        $this->assertFalse($this->staff()->hasPermission('teachers.archive'));
        $this->assertFalse($this->userWithRole('branch_registrar', $this->branchA)->hasPermission('teachers.view'));
        $this->assertSame(3, DB::table('official_document_signatories')->where('document_code', 'teachers_sheet')->count());
    }

    public function test_the_module_is_closed_until_it_is_opened(): void
    {
        $staff = $this->staff();
        FeatureSwitch::set('teachers_affairs', false);

        $this->actingAs($staff)->getJson('/api/v1/teachers')->assertStatus(423)->assertJson(['code' => 'MODULE_CLOSED']);
        $this->actingAs($staff)->get('/')->assertOk()->assertDontSee('data-teachers-nav', false);
        FeatureSwitch::set('teachers_affairs', true);
        $this->actingAs($staff)->get('/')->assertOk()->assertSee('data-teachers-nav', false)->assertSee('قسم شؤون المعلمين');
        $this->actingAs($this->userWithRole('branch_registrar', $this->branchA))->get('/')->assertOk()->assertDontSee('data-teachers-nav', false);
    }

    public function test_a_teacher_is_seen_by_the_primary_and_the_additional_branch_only(): void
    {
        $mine = $this->teacher($this->branchA);
        $shared = $this->teacher($this->branchB);
        $foreign = $this->teacher($this->branchB);
        app(TeacherPostingService::class)->openAdditional($shared, (int) $this->branchA->id, null);

        $this->actingAs($this->staff());
        $this->assertEqualsCanonicalizing([$mine->id, $shared->id], Teacher::query()->pluck('id')->all());
        $this->assertSame(0, TeacherPosting::query()->where('teacher_id', $foreign->id)->count());
        $this->actingAs($this->hq());
        $this->assertSame(3, Teacher::query()->count());
    }

    public function test_moving_the_primary_branch_ends_the_lessons_there_and_keeps_the_history(): void
    {
        $user = $this->hq();
        $teacher = $this->teacher($this->branchA);
        $lesson = $this->lesson($this->assignment($teacher, $this->teachingClass()), 1, $this->periods()[1]);
        $movementId = DB::table('teacher_movements')->insertGetId([
            'movement_number' => 'TM-1', 'teacher_id' => $teacher->id, 'type' => 'TRANSFER', 'from_branch_id' => $this->branchA->id, 'to_branch_id' => $this->branchB->id,
            'reason' => 'اختبار', 'status' => 'COMPLETED', 'requested_by' => $user->id, 'active_slot' => null,
        ]);

        DB::transaction(fn () => app(TeacherPostingService::class)->movePrimary($teacher, (int) $this->branchB->id, $user, $movementId));

        $this->assertSame((int) $this->branchB->id, (int) $teacher->fresh()->branch_id);
        $this->assertSame(2, TeacherPosting::query()->where('teacher_id', $teacher->id)->count());
        $this->assertSame(1, TeacherPosting::query()->where('teacher_id', $teacher->id)->where('primary_slot', 1)->count());
        $lesson->refresh();
        $this->assertNull($lesson->active_slot);
        $this->assertSame('2027-01-31', $lesson->valid_to->toDateString());
        $this->assertSame(1, TimetableEntry::query()->onDate('2027-01-25')->count(), 'last week still shows the lesson');
        $this->assertSame(0, TimetableEntry::query()->onDate('2027-02-01')->count());
    }

    public function test_the_database_refuses_a_double_booked_teacher_and_no_row_is_deleted(): void
    {
        $period = $this->periods()[1];
        $teacher = $this->teacher();
        $this->lesson($this->assignment($teacher, $this->teachingClass()), 1, $period);
        try {
            $this->lesson($this->assignment($teacher, $this->teachingClass()), 1, $period);
            $this->fail('the second lesson at the same time was accepted');
        } catch (UniqueConstraintViolationException) {
            $this->assertSame(1, TimetableEntry::query()->count());
        }

        $this->expectException(LogicException::class);
        $teacher->delete();
    }

    public function test_teaching_days_leave_out_the_weekend_and_the_official_holidays(): void
    {
        DB::table('academic_calendar_events')->insert(['academic_year_id' => $this->year->id, 'title' => 'عطلة', 'event_date' => '2027-02-03', 'is_holiday' => 1]);

        $calendar = app(TeachingCalendar::class);
        $this->assertSame([0, 1, 2, 3, 4], array_keys($calendar->weekdays()));
        $this->assertSame(['2027-02-01', '2027-02-02', '2027-02-04', '2027-02-07'], $calendar->workingDates($this->year, '2027-02-01', '2027-02-07'));
    }
}
