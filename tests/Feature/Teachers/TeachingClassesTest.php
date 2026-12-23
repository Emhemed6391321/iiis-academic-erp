<?php

namespace Tests\Feature\Teachers;

use App\Models\Teachers\Teacher;
use App\Models\Teachers\TeachingAssignment;
use App\Models\Teachers\TeachingClass;
use App\Models\Teachers\TeachingPeriod;
use App\Models\Teachers\TimetableEntry;
use App\Services\Teachers\TeacherPostingService;
use Illuminate\Support\Facades\DB;

/** Slice C: lesson times, classes and assignments. */
class TeachingClassesTest extends TeachersTestCase
{
    private const API = '/api/v1/teachers';

    private function slot(int $no, string $start, string $end, bool $active = true): array
    {
        return ['period_no' => $no, 'start_time' => $start, 'end_time' => $end, 'is_active' => $active];
    }

    private function audited(string $event): int
    {
        return DB::table('system_audit_trails')->where('event_type', $event)->count();
    }

    public function test_lesson_times_are_saved_as_a_whole_list_and_refuse_bad_times(): void
    {
        $this->actingAs($this->staff());
        $url = self::API . '/periods';
        $this->getJson($url)->assertOk()->assertJsonPath('data.items', [])->assertJsonPath('data.can_manage', true);
        $this->putJson($url, ['items' => [$this->slot(1, '08:00', '08:45'), $this->slot(2, '09:00', '09:45')]])->assertOk()->assertJsonCount(2, 'data.items');
        $this->assertSame(1, $this->audited('TEACHING_PERIODS_CHANGED'));

        $this->putJson($url, ['items' => [$this->slot(1, '08:00', '08:00')]])->assertStatus(422);
        $this->putJson($url, ['items' => [$this->slot(1, '08:00', '09:00'), $this->slot(2, '08:30', '09:45')]])->assertStatus(422);
        $this->putJson($url, ['items' => [$this->slot(1, '08:00', '08:45'), $this->slot(1, '09:00', '09:45')]])->assertStatus(422);
        $this->putJson($url, ['items' => [$this->slot(13, '08:00', '08:45')]])->assertStatus(422);

        // a dropped number is switched off, never deleted
        $this->putJson($url, ['items' => [$this->slot(1, '08:00', '08:45')]])->assertOk()->assertJsonPath('data.items.1.is_active', false);
        $this->assertSame(2, TeachingPeriod::query()->count());
    }

    public function test_a_period_with_lessons_stays_and_a_new_time_may_not_overlap_another_branch(): void
    {
        $here = $this->periods();
        $teacher = $this->teacher($this->branchA);
        app(TeacherPostingService::class)->openAdditional($teacher, (int) $this->branchB->id, null);
        $there = $this->periods($this->branchB);
        $this->lesson($this->assignment($teacher, $this->teachingClass()), 1, $here[1]);
        $this->lesson($this->assignment($teacher, $this->teachingClass($this->branchB)), 1, $there[3]); // 10:00-10:45

        $this->actingAs($this->staff());
        $rest = [$this->slot(2, '09:00', '09:45'), $this->slot(3, '10:00', '10:45')];
        $this->putJson(self::API . '/periods', ['items' => $rest])->assertStatus(422)->assertJsonPath('code', 'period_in_use');
        $this->putJson(self::API . '/periods', ['items' => array_merge([$this->slot(1, '08:00', '08:45', false)], $rest)])->assertStatus(422);
        $response = $this->putJson(self::API . '/periods', ['items' => [$this->slot(1, '10:15', '11:00')]])->assertStatus(422)->assertJsonPath('code', 'schedule_conflict');
        $this->assertStringContainsString($teacher->full_name, $response->json('message'));
        $this->assertSame('08:00', $here[1]->fresh()->start_time);
        $this->putJson(self::API . '/periods', ['items' => array_merge([$this->slot(1, '07:30', '08:15')], $rest)])->assertOk();
    }

    public function test_classes_are_added_and_guarded(): void
    {
        $this->actingAs($this->staff());
        $data = ['name' => 'أ', 'study_year_id' => $this->level()->id, 'gender_type' => 'MALE'];
        $id = $this->postJson(self::API . '/classes', $data)->assertCreated()->json('data.id');
        $this->assertSame(1, $this->audited('TEACHING_CLASS_SAVED'));
        $this->postJson(self::API . '/classes', $data)->assertStatus(409);
        $this->postJson(self::API . '/classes', ['gender_type' => 'X'] + $data)->assertStatus(422);
        $this->putJson(self::API . "/classes/{$id}", ['room' => 'قاعة 1'] + $data)->assertOk();

        $class = TeachingClass::query()->findOrFail($id);
        $lesson = $this->lesson($this->assignment($this->teacher(), $class), 1, $this->periods()[1]);
        $this->getJson(self::API . '/classes')->assertOk()->assertJsonPath('data.items.0.assigned_periods', 2)->assertJsonPath('data.items.0.scheduled', 1);
        $this->putJson(self::API . "/classes/{$id}", ['is_active' => false] + $data)->assertStatus(422)->assertJsonPath('code', 'class_has_lessons');
        $other = DB::table('study_years')->where('id', '!=', $class->study_year_id)->value('id')
            ?? DB::table('study_years')->insertGetId(['name' => 'السنة الثانية', 'level_order' => 2]);
        $this->putJson(self::API . "/classes/{$id}", ['study_year_id' => $other] + $data)->assertStatus(422)->assertJsonPath('code', 'class_in_use');

        $lesson->update(['active_slot' => null, 'valid_to' => '2027-01-31']);
        $this->putJson(self::API . "/classes/{$id}", ['is_active' => false] + $data)->assertOk();

        $this->year->forceFill(['is_locked' => true])->save();
        $this->postJson(self::API . '/classes', ['name' => 'ب'] + $data)->assertStatus(422)->assertJsonPath('code', 'year_closed');
        $this->getJson(self::API . '/classes')->assertJsonPath('data.can_manage', false);
    }

    public function test_assigning_a_course_checks_the_course_and_the_teacher(): void
    {
        $class = $this->teachingClass();
        $course = $this->course();
        $teacher = $this->teacher();
        $body = ['teaching_class_id' => $class->id, 'course_id' => $course->id, 'teacher_id' => $teacher->id, 'weekly_periods' => 2];

        $this->actingAs($this->hq());
        $this->postJson(self::API . '/assignments', ['teacher_id' => $this->teacher($this->branchB)->id] + $body)->assertStatus(422)->assertJsonPath('code', 'teacher_not_available');

        $this->actingAs($this->staff());
        $this->postJson(self::API . '/assignments', ['teacher_id' => $this->teacher($this->branchB)->id] + $body)->assertNotFound();
        $this->postJson(self::API . '/assignments', ['course_id' => $this->course(['study_year_id' => DB::table('study_years')->insertGetId(['name' => 'أخرى', 'level_order' => 9])])->id] + $body)
            ->assertStatus(422)->assertJsonPath('code', 'course_mismatch');
        $this->postJson(self::API . '/assignments', ['weekly_periods' => 0] + $body)->assertStatus(422);
        $this->postJson(self::API . '/assignments', $body)->assertCreated();
        $this->postJson(self::API . '/assignments', $body)->assertStatus(409);
        $this->assertSame(1, $this->audited('TEACHING_ASSIGNMENT_SAVED'));

        $this->getJson(self::API . "/assignments?class_id={$class->id}")->assertOk()
            ->assertJsonPath('data.items.0.teacher.full_name', $teacher->full_name)->assertJsonPath('data.items.0.class', $class->name)
            ->assertJsonPath('data.items.0.active', true)->assertJsonFragment(['code' => $course->code]);
    }

    public function test_weekly_count_and_ending_an_assignment(): void
    {
        $periods = $this->periods();
        $assignment = $this->assignment($this->teacher(), $this->teachingClass(), null, 3);
        $this->lesson($assignment, 1, $periods[1]);
        $this->lesson($assignment, 2, $periods[1]);
        $url = self::API . "/assignments/{$assignment->id}";

        $this->actingAs($this->staff());
        $this->putJson($url, ['weekly_periods' => 1])->assertStatus(422)->assertJsonPath('code', 'below_scheduled');
        $this->putJson($url, ['weekly_periods' => 2])->assertOk();
        $this->postJson($url . '/end', [])->assertStatus(422);
        $this->postJson($url . '/end', ['reason' => 'تغيير التوزيع'])->assertOk();
        $this->assertSame(0, TimetableEntry::query()->where('active_slot', 1)->count());
        $this->assertSame('2027-01-31', $assignment->fresh()->ended_on->toDateString());
        $this->assertSame(1, $this->audited('TEACHING_ASSIGNMENT_ENDED'));
        $this->postJson($url . '/end', ['reason' => 'تغيير التوزيع'])->assertStatus(409);
        $this->putJson($url, ['weekly_periods' => 4])->assertStatus(409);
    }

    public function test_replacing_the_teacher_moves_the_slots_or_lists_every_clash(): void
    {
        $periods = $this->periods();
        $assignment = $this->assignment($this->teacher(), $this->teachingClass());
        $this->lesson($assignment, 1, $periods[1]);
        $this->lesson($assignment, 2, $periods[2]);
        $busy = $this->teacher();
        $other = $this->assignment($busy, $this->teachingClass());
        $this->lesson($other, 1, $periods[1]);
        $this->lesson($other, 2, $periods[2]);
        $free = $this->teacher();
        $url = self::API . "/assignments/{$assignment->id}/replace";
        $reason = 'إجازة طويلة للمعلم';

        $this->actingAs($this->staff());
        $this->postJson($url, ['teacher_id' => $free->id])->assertStatus(422);
        $this->postJson($url, ['teacher_id' => $assignment->teacher_id, 'reason' => $reason])->assertStatus(422)->assertJsonPath('code', 'same_teacher');
        $this->postJson($url, ['teacher_id' => $busy->id, 'reason' => $reason])->assertStatus(422)->assertJsonCount(2, 'errors.conflicts');
        $this->assertSame(1, $assignment->fresh()->active_slot);

        $id = $this->postJson($url, ['teacher_id' => $free->id, 'reason' => $reason])->assertOk()->json('data.id');
        $new = TeachingAssignment::query()->findOrFail($id);
        $this->assertSame($free->id, (int) $new->teacher_id);
        $this->assertSame(2, $new->openEntries()->count());
        $this->assertSame(2, TimetableEntry::query()->onDate('2027-01-25')->where('teaching_assignment_id', $assignment->id)->count()
            + TimetableEntry::query()->onDate('2027-01-26')->where('teaching_assignment_id', $assignment->id)->count());
        $this->assertSame(1, $this->audited('TEACHING_ASSIGNMENT_REPLACED'));
    }

    public function test_permissions_and_foreign_branch(): void
    {
        $class = $this->teachingClass($this->branchB);
        $assignment = $this->assignment($this->teacher($this->branchB), $class);
        $data = ['name' => 'أ', 'study_year_id' => $this->level()->id, 'gender_type' => 'MALE'];

        $this->actingAs($this->userWith(['teachers.view'], $this->branchA));
        foreach (['/periods', '/classes', '/assignments'] as $path) {
            $this->getJson(self::API . $path)->assertForbidden();
        }
        $this->actingAs($this->userWith(['teachers.timetable.view'], $this->branchA));
        $this->getJson(self::API . '/classes')->assertOk()->assertJsonPath('data.can_manage', false);
        $this->putJson(self::API . '/periods', [])->assertForbidden();
        $this->postJson(self::API . '/classes', $data)->assertForbidden();
        $this->putJson(self::API . "/classes/{$class->id}", $data)->assertForbidden();
        $this->postJson(self::API . '/assignments', [])->assertForbidden();
        $this->putJson(self::API . "/assignments/{$assignment->id}", [])->assertForbidden();
        $this->postJson(self::API . "/assignments/{$assignment->id}/end", [])->assertForbidden();
        $this->postJson(self::API . "/assignments/{$assignment->id}/replace", [])->assertForbidden();

        $this->actingAs($this->staff());
        // a branch user is held to their own branch whatever branch they ask for
        $this->getJson(self::API . "/classes?branch_id={$this->branchB->id}")->assertOk()->assertJsonPath('data.items', []);
        $this->getJson(self::API . "/periods?branch_id={$this->branchB->id}")->assertOk()->assertJsonPath('data.items', []);
        $this->getJson(self::API . '/assignments')->assertOk()->assertJsonPath('data.items', []);
        $this->getJson(self::API . "/assignments?class_id={$class->id}")->assertNotFound();
        $this->putJson(self::API . "/classes/{$class->id}", $data)->assertNotFound();
        $this->postJson(self::API . '/assignments', ['teaching_class_id' => $class->id, 'course_id' => 1, 'teacher_id' => 1, 'weekly_periods' => 1])->assertNotFound();
        $this->putJson(self::API . "/assignments/{$assignment->id}", ['weekly_periods' => 1])->assertNotFound();
        $this->postJson(self::API . "/assignments/{$assignment->id}/end", ['reason' => 'سبب كاف'])->assertNotFound();
        $this->postJson(self::API . "/assignments/{$assignment->id}/replace", ['teacher_id' => 1, 'reason' => 'سبب كاف'])->assertNotFound();

        $this->actingAs($this->hq());
        $this->getJson(self::API . '/periods')->assertStatus(422)->assertJsonPath('code', 'branch_required');
    }

    public function test_the_classes_page_renders(): void
    {
        $this->actingAs($this->staff())->get('/teachers/classes')->assertOk()->assertSee('الفصول وإسناد المقررات')->assertSee('window.pageFn', false);
        $this->actingAs($this->hq())->get('/teachers/classes')->assertOk();
        $this->actingAs($this->userWith(['teachers.view'], $this->branchA))->get('/teachers/classes')->assertForbidden();
    }
}
