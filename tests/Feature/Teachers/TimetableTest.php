<?php

namespace Tests\Feature\Teachers;

use App\Models\Teachers\ReserveDuty;
use App\Models\Teachers\TeacherAttendance;
use App\Models\Teachers\TeacherSubstitution;
use App\Models\Teachers\TeachingPeriod;
use App\Models\Teachers\TimetableEntry;
use App\Services\Teachers\TeacherPostingService;
use Illuminate\Support\Facades\DB;

/** Slice C: the weekly timetable. */
class TimetableTest extends TeachersTestCase
{
    private const API = '/api/v1/teachers/timetable';

    public function test_a_lesson_is_added_shown_and_audited(): void
    {
        $periods = $this->periods();
        $class = $this->teachingClass();
        $assignment = $this->assignment($this->teacher(), $class);
        $this->actingAs($this->staff());

        $this->getJson(self::API . "/slot-options?class_id={$class->id}&weekday=0&period_id={$periods[1]->id}")->assertOk()
            ->assertJsonPath('data.items.0.free', true)->assertJsonPath('data.items.0.remaining', 2);
        $this->postJson(self::API, ['assignment_id' => $assignment->id, 'weekday' => 0, 'period_id' => $periods[1]->id])->assertCreated();
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'TIMETABLE_CHANGED')->count());

        $this->getJson(self::API . "?view=class&id={$class->id}")->assertOk()
            ->assertJsonCount(5, 'data.weekdays')->assertJsonCount(5, 'data.periods')
            ->assertJsonPath('data.entries.0.weekday', 0)->assertJsonPath('data.entries.0.class', $class->name)
            ->assertJsonPath('data.assignments.0.remaining', 1)->assertJsonPath('data.can_manage', true);
    }

    public function test_class_and_teacher_conflicts_and_the_weekly_limit(): void
    {
        $periods = $this->periods();
        $class = $this->teachingClass();
        $teacher = $this->teacher();
        $first = $this->assignment($teacher, $class, null, 1);
        $second = $this->assignment($this->teacher(), $class);
        $elsewhere = $this->assignment($teacher, $this->teachingClass());
        $this->lesson($first, 1, $periods[1]);
        $this->actingAs($this->staff());
        $add = fn (int $assignment, int $day, int $period) => $this->postJson(self::API, ['assignment_id' => $assignment, 'weekday' => $day, 'period_id' => $periods[$period]->id]);

        $add($second->id, 1, 1)->assertStatus(422)->assertJsonPath('code', 'schedule_conflict'); // the class is taken
        $response = $add($elsewhere->id, 1, 1)->assertStatus(422)->assertJsonPath('code', 'schedule_conflict'); // the teacher is taken
        $this->assertStringContainsString($class->name, $response->json('message'));
        $add($first->id, 2, 1)->assertStatus(422)->assertJsonPath('code', 'weekly_limit');

        $options = $this->getJson(self::API . "/slot-options?class_id={$elsewhere->teaching_class_id}&weekday=1&period_id={$periods[1]->id}")->assertOk();
        $this->assertFalse($options->json('data.items.0.free'));
        $this->assertNotEmpty($options->json('data.items.0.why'));
        $add($elsewhere->id, 1, 2)->assertCreated();
    }

    public function test_an_overlap_in_another_branch_is_refused_by_time_and_names_only_the_branch(): void
    {
        $here = $this->periods();
        $teacher = $this->teacher($this->branchA);
        app(TeacherPostingService::class)->openAdditional($teacher, (int) $this->branchB->id, null);
        $late = TeachingPeriod::create(['branch_id' => $this->branchB->id, 'period_no' => 1, 'start_time' => '08:30', 'end_time' => '09:15']);
        $foreignClass = $this->teachingClass($this->branchB, ['name' => 'فصل بعيد']);
        $this->lesson($this->assignment($teacher, $foreignClass), 1, $late);
        $class = $this->teachingClass();
        $assignment = $this->assignment($teacher, $class);
        $this->actingAs($this->staff());

        foreach ([1, 2] as $no) {
            $message = $this->postJson(self::API, ['assignment_id' => $assignment->id, 'weekday' => 1, 'period_id' => $here[$no]->id])->assertStatus(422)->json('message');
            $this->assertStringContainsString($this->branchB->name, $message);
            $this->assertStringNotContainsString('فصل بعيد', $message);
        }
        $this->postJson(self::API, ['assignment_id' => $assignment->id, 'weekday' => 1, 'period_id' => $here[3]->id])->assertCreated();

        // the teacher's own week shows both branches
        $week = $this->getJson(self::API . "?view=teacher&id={$teacher->id}")->assertOk()->assertJsonCount(2, 'data.entries')->assertJsonCount(6, 'data.periods');
        $this->assertEqualsCanonicalizing([$this->branchA->name, $this->branchB->name], array_column($week->json('data.entries'), 'branch_name'));
        $this->get("/teachers/timetable/print?view=teacher&id={$teacher->id}")->assertOk()->assertSee($this->branchB->name);
    }

    public function test_a_change_keeps_the_past(): void
    {
        $period = $this->periods()[1];
        $class = $this->teachingClass();
        $old = $this->lesson($this->assignment($this->teacher(), $class), 1, $period);
        $next = $this->assignment($this->teacher(), $class);
        $this->actingAs($this->staff());

        $this->postJson(self::API . "/{$old->id}/end")->assertOk();
        $this->assertSame('2027-01-31', $old->fresh()->valid_to->toDateString());
        $this->postJson(self::API . "/{$old->id}/end")->assertStatus(409);
        $this->postJson(self::API, ['assignment_id' => $next->id, 'weekday' => 1, 'period_id' => $period->id])->assertCreated()->assertJsonPath('data.valid_from', '2027-02-01');

        $this->getJson(self::API . "?view=class&id={$class->id}&date=2027-01-25")->assertJsonCount(1, 'data.entries')->assertJsonPath('data.entries.0.id', $old->id);
        $this->getJson(self::API . "?view=class&id={$class->id}")->assertJsonCount(1, 'data.entries')->assertJsonPath('data.entries.0.assignment_id', $next->id);
    }

    public function test_a_lesson_is_added_again_on_the_same_day(): void
    {
        $period = $this->periods()[1];
        $class = $this->teachingClass();
        $teacher = $this->teacher();
        $assignment = $this->assignment($teacher, $class, null, 3);
        $this->actingAs($staff = $this->staff());
        $body = ['assignment_id' => $assignment->id, 'weekday' => 1, 'period_id' => $period->id];

        // added and removed the same day: the row never counts
        $first = $this->postJson(self::API, $body)->assertCreated()->json('data.id');
        $this->postJson(self::API . "/{$first}/end")->assertOk();
        $second = $this->postJson(self::API, $body)->assertCreated()->assertJsonPath('data.valid_from', '2027-02-01')->json('data.id');
        $this->assertSame(1, TimetableEntry::query()->onDate('2027-02-01')->count());

        // once today is recorded, today keeps the old row and the new one starts tomorrow
        TeacherAttendance::create([
            'branch_id' => $this->branchA->id, 'academic_year_id' => $this->year->id, 'teacher_id' => $teacher->id,
            'record_date' => '2027-02-01', 'status' => 'PRESENT', 'recorded_by' => $staff->id,
        ]);
        $this->postJson(self::API . "/{$second}/end")->assertOk();
        $third = $this->postJson(self::API, $body)->assertCreated()->assertJsonPath('data.valid_from', '2027-02-02')->json('data.id');
        $this->getJson(self::API . "?view=class&id={$class->id}&date=2027-02-01")->assertJsonCount(1, 'data.entries')->assertJsonPath('data.entries.0.id', $second);
        $this->getJson(self::API . "?view=class&id={$class->id}")->assertJsonCount(1, 'data.entries')->assertJsonPath('data.entries.0.id', $third);
    }

    public function test_an_open_reserve_duty_takes_the_teachers_hour_and_keeps_the_lesson_time(): void
    {
        $periods = $this->periods();
        $class = $this->teachingClass();
        $teacher = $this->teacher();
        $assignment = $this->assignment($teacher, $class);
        app(TeacherPostingService::class)->openAdditional($teacher, (int) $this->branchB->id, null);
        $there = TeachingPeriod::create(['branch_id' => $this->branchB->id, 'period_no' => 1, 'start_time' => '09:30', 'end_time' => '10:15']);
        $duty = fn (TeachingPeriod $p) => ReserveDuty::create([
            'branch_id' => $p->branch_id, 'academic_year_id' => $this->year->id, 'teacher_id' => $teacher->id, 'weekday' => 1,
            'teaching_period_id' => $p->id, 'started_on' => '2027-01-01',
        ]);
        $mine = $duty($periods[1]);
        $duty($there);
        $this->actingAs($this->staff());
        $body = ['assignment_id' => $assignment->id, 'weekday' => 1];

        // this branch by period, the other one by time only
        foreach ([1, 2, 3] as $no) {
            $this->postJson(self::API, $body + ['period_id' => $periods[$no]->id])->assertStatus(422)->assertJsonPath('code', 'schedule_conflict');
        }
        $this->getJson(self::API . "/slot-options?class_id={$class->id}&weekday=1&period_id={$periods[1]->id}")->assertOk()->assertJsonPath('data.items.0.free', false);
        $this->postJson(self::API, $body + ['period_id' => $periods[4]->id])->assertCreated();

        $drop = ['items' => array_map(fn (TeachingPeriod $p) => [
            'period_no' => $p->period_no, 'start_time' => $p->start_time, 'end_time' => $p->end_time, 'is_active' => $p->period_no !== 1,
        ], array_values($periods))];
        $this->putJson('/api/v1/teachers/periods', $drop)->assertStatus(422)->assertJsonPath('code', 'period_in_use');
        array_shift($drop['items']); // leaving the number out switches it off too
        $this->putJson('/api/v1/teachers/periods', $drop)->assertStatus(422)->assertJsonPath('code', 'period_in_use');
        $this->assertTrue($periods[1]->fresh()->is_active);

        $mine->update(['active_slot' => null]);
        $this->putJson('/api/v1/teachers/periods', $drop)->assertOk();
    }

    public function test_an_hour_the_teacher_already_had_today_starts_tomorrow(): void
    {
        $periods = $this->periods();
        $teacher = $this->teacher();
        $this->actingAs($staff = $this->staff());
        $add = fn (int $weekday, TeachingPeriod $p) => $this->postJson(self::API, [
            'assignment_id' => $this->assignment($teacher, $this->teachingClass())->id, 'weekday' => $weekday, 'period_id' => $p->id,
        ])->assertCreated()->json('data.valid_from');

        // a lesson of another class, ended today after today was recorded
        $old = $this->lesson($this->assignment($teacher, $this->teachingClass()), 1, $periods[1]);
        TeacherAttendance::create([
            'branch_id' => $this->branchA->id, 'academic_year_id' => $this->year->id, 'teacher_id' => $teacher->id,
            'record_date' => '2027-02-01', 'status' => 'PRESENT', 'recorded_by' => $staff->id,
        ]);
        $this->postJson(self::API . "/{$old->id}/end")->assertOk();
        $this->assertSame('2027-02-02', $add(1, $periods[1]));

        // cover for someone else today
        $other = $this->lesson($this->assignment($this->teacher(), $this->teachingClass()), 1, $periods[2]);
        TeacherSubstitution::create([
            'branch_id' => $this->branchA->id, 'academic_year_id' => $this->year->id, 'record_date' => '2027-02-01', 'timetable_entry_id' => $other->id,
            'teaching_period_id' => $periods[2]->id, 'absent_teacher_id' => $other->teacher_id, 'substitute_teacher_id' => $teacher->id,
            'status' => 'ASSIGNED', 'created_by' => $staff->id,
        ]);
        $this->assertSame('2027-02-02', $add(1, $periods[2]));
        $this->assertSame('2027-02-01', $add(2, $periods[2]));
        $this->assertSame('2027-02-01', $add(1, $periods[3]));
    }

    public function test_weekend_closed_year_and_switched_off_period_are_refused(): void
    {
        $periods = $this->periods();
        $class = $this->teachingClass();
        $assignment = $this->assignment($this->teacher(), $class);
        $old = $this->lesson($assignment, 2, $periods[2]);
        $this->actingAs($this->staff());
        $body = ['assignment_id' => $assignment->id, 'weekday' => 5, 'period_id' => $periods[1]->id];

        $this->postJson(self::API, $body)->assertStatus(422)->assertJsonPath('code', 'holiday');
        $this->getJson(self::API . "/slot-options?class_id={$class->id}&weekday=6&period_id={$periods[1]->id}")->assertStatus(422);
        $this->postJson(self::API, ['weekday' => 9] + $body)->assertStatus(422);
        $periods[5]->update(['is_active' => false]);
        $this->postJson(self::API, ['weekday' => 0, 'period_id' => $periods[5]->id] + $body)->assertNotFound();

        $this->year->forceFill(['is_locked' => true])->save();
        $this->postJson(self::API, ['weekday' => 0] + $body)->assertStatus(422)->assertJsonPath('code', 'year_closed');
        $this->postJson(self::API . "/{$old->id}/end")->assertStatus(422)->assertJsonPath('code', 'year_closed');
    }

    public function test_permissions_and_foreign_branch(): void
    {
        $theirs = $this->periods($this->branchB);
        $teacher = $this->teacher($this->branchB);
        $class = $this->teachingClass($this->branchB);
        $assignment = $this->assignment($teacher, $class);
        $lesson = $this->lesson($assignment, 1, $theirs[1]);
        $mine = $this->assignment($this->teacher(), $this->teachingClass());
        $body = ['assignment_id' => $assignment->id, 'weekday' => 0, 'period_id' => $theirs[2]->id];

        $this->actingAs($this->userWith(['teachers.view'], $this->branchA));
        $this->getJson(self::API . "?view=class&id={$class->id}")->assertForbidden();
        $this->get('/teachers/timetable')->assertForbidden();
        $this->get('/teachers/timetable/print?view=branch')->assertForbidden();
        $this->actingAs($this->userWith(['teachers.timetable.view'], $this->branchA));
        $this->getJson(self::API . "/slot-options?class_id={$class->id}&weekday=0&period_id={$theirs[2]->id}")->assertForbidden();
        $this->postJson(self::API, $body)->assertForbidden();
        $this->postJson(self::API . "/{$lesson->id}/end")->assertForbidden();

        $this->actingAs($this->staff());
        $this->getJson(self::API . "?view=class&id={$class->id}")->assertNotFound();
        $this->getJson(self::API . "?view=teacher&id={$teacher->id}")->assertNotFound();
        $this->getJson(self::API . "/slot-options?class_id={$class->id}&weekday=0&period_id={$theirs[2]->id}")->assertNotFound();
        $this->getJson(self::API . "/slot-options?class_id={$mine->teaching_class_id}&weekday=0&period_id={$theirs[2]->id}")->assertNotFound();
        $this->postJson(self::API, $body)->assertNotFound();
        $this->postJson(self::API, ['assignment_id' => $mine->id] + $body)->assertNotFound();
        $this->postJson(self::API . "/{$lesson->id}/end")->assertNotFound();
        $this->get("/teachers/timetable/print?view=class&id={$class->id}")->assertNotFound();
        $this->get("/teachers/timetable/print?view=teacher&id={$teacher->id}")->assertNotFound();
    }

    public function test_the_page_and_the_prints_render(): void
    {
        $periods = $this->periods();
        $class = $this->teachingClass();
        $teacher = $this->teacher();
        $course = $this->course();
        $this->lesson($this->assignment($teacher, $class, $course), 1, $periods[1]);
        $this->actingAs($this->staff());

        $this->get('/teachers/timetable')->assertOk()->assertSee('جداول الحصص')->assertSee('window.pageFn', false);
        $this->get("/teachers/timetable/print?view=class&id={$class->id}")->assertOk()->assertSee('الجدول الأسبوعي للفصل')->assertSee($course->name)->assertSee($teacher->full_name);
        $this->get("/teachers/timetable/print?view=teacher&id={$teacher->id}")->assertOk()->assertSee('الجدول الأسبوعي للمعلم')->assertSee($class->name);
        $this->get('/teachers/timetable/print?view=branch')->assertOk()->assertSee('جداول الحصص')->assertSee($class->name);
        $this->actingAs($this->hq())->get('/teachers/timetable')->assertOk();
        $this->get("/teachers/timetable/print?view=branch&branch_id={$this->branchB->id}")->assertOk()->assertSee('لا توجد فصول');
    }
}
