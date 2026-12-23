<?php

namespace Tests\Feature\Teachers;

use App\Models\Teachers\ReserveDuty;
use App\Models\Teachers\TeachingPeriod;
use App\Services\Teachers\TeacherPostingService;
use Illuminate\Support\Facades\DB;

class ReservesTest extends TeachersTestCase
{
    private const API = '/api/v1/teachers/reserves';

    public function test_a_teacher_is_added_listed_and_ended_with_an_audit_entry_each_time(): void
    {
        $periods = $this->periods();
        $teacher = $this->teacher();
        $this->actingAs($this->staff());

        $id = $this->postJson(self::API, ['teacher_id' => $teacher->id, 'weekday' => 1, 'period_id' => $periods[2]->id])->assertOk()->json('data.id');

        $data = $this->getJson(self::API)->assertOk()->assertJsonPath('data.can_manage', true)->json('data');
        $this->assertSame([0, 1, 2, 3, 4], array_column($data['weekdays'], 'n'));
        $this->assertCount(5, $data['periods']);
        $this->assertSame([['id' => $id, 'weekday' => 1, 'period_id' => $periods[2]->id, 'teacher' => ['id' => $teacher->id, 'full_name' => $teacher->full_name]]], $data['items']);

        $this->postJson(self::API . "/{$id}/end")->assertOk();
        $this->assertNull(ReserveDuty::query()->findOrFail($id)->active_slot);
        $this->assertSame('2027-01-31', ReserveDuty::query()->findOrFail($id)->ended_on->toDateString());
        $this->postJson(self::API . "/{$id}/end")->assertStatus(409);
        $this->assertSame(2, DB::table('system_audit_trails')->where('event_type', 'RESERVE_DUTY_CHANGED')->count());
    }

    public function test_refusals(): void
    {
        $periods = $this->periods();
        $teacher = $this->teacher();
        $this->lesson($this->assignment($teacher, $this->teachingClass()), 1, $periods[1]);
        $free = $this->teacher();
        $this->actingAs($this->staff());
        $add = fn (int $teacherId, int $weekday, int $periodId) => $this->postJson(self::API, ['teacher_id' => $teacherId, 'weekday' => $weekday, 'period_id' => $periodId]);

        $add($teacher->id, 1, $periods[1]->id)->assertStatus(422)->assertJsonPath('code', 'teacher_busy');
        $add($free->id, 5, $periods[1]->id)->assertStatus(422)->assertJsonPath('code', 'weekend');
        $add($free->id, 1, $periods[1]->id)->assertOk();
        $add($free->id, 1, $periods[1]->id)->assertStatus(409);
        $periods[3]->update(['is_active' => false]);
        $add($free->id, 1, $periods[3]->id)->assertStatus(422)->assertJsonPath('code', 'period_inactive');
        $this->postJson(self::API, [])->assertStatus(422);

        $this->year->forceFill(['is_locked' => true])->save();
        $add($free->id, 2, $periods[1]->id)->assertStatus(422)->assertJsonPath('code', 'year_closed');
    }

    public function test_two_duties_at_the_same_hour_in_two_branches_are_refused(): void
    {
        $periods = $this->periods();
        $teacher = $this->teacher();
        app(TeacherPostingService::class)->openAdditional($teacher, (int) $this->branchB->id, null);
        $same = TeachingPeriod::create(['branch_id' => $this->branchB->id, 'period_no' => 3, 'start_time' => '08:30', 'end_time' => '09:00']);
        $later = TeachingPeriod::create(['branch_id' => $this->branchB->id, 'period_no' => 4, 'start_time' => '11:00', 'end_time' => '11:45']);
        $add = fn (int $periodId) => $this->postJson(self::API, ['teacher_id' => $teacher->id, 'weekday' => 1, 'period_id' => $periodId]);

        $this->actingAs($this->staff());
        $add($periods[1]->id)->assertOk();
        $this->actingAs($this->staff($this->branchB));
        $add($same->id)->assertStatus(422)->assertJsonPath('code', 'teacher_busy');
        $add($later->id)->assertOk();

        // moving a lesson time onto the other branch's duty is refused as well
        $this->putJson('/api/v1/teachers/periods', ['items' => [
            ['period_no' => 3, 'start_time' => '07:00', 'end_time' => '07:45', 'is_active' => true],
            ['period_no' => 4, 'start_time' => '08:15', 'end_time' => '09:00', 'is_active' => true],
        ]])->assertStatus(422)->assertJsonPath('code', 'schedule_conflict');
        $this->assertSame('11:00', $later->fresh()->start_time);
    }

    public function test_permissions_and_branch_isolation(): void
    {
        $foreignPeriods = $this->periods($this->branchB);
        $foreign = $this->teacher($this->branchB);
        $this->actingAs($this->staff($this->branchB));
        $id = $this->postJson(self::API, ['teacher_id' => $foreign->id, 'weekday' => 1, 'period_id' => $foreignPeriods[1]->id])->assertOk()->json('data.id');

        $periods = $this->periods();
        $mine = $this->teacher();
        $this->actingAs($this->staff());
        $this->assertSame([], $this->getJson(self::API . '?branch_id=' . $this->branchB->id)->assertOk()->json('data.items'));
        $this->postJson(self::API . "/{$id}/end")->assertNotFound();
        $this->postJson(self::API, ['teacher_id' => $foreign->id, 'weekday' => 1, 'period_id' => $periods[1]->id])->assertNotFound();
        $this->postJson(self::API, ['teacher_id' => $mine->id, 'weekday' => 1, 'period_id' => $foreignPeriods[1]->id])->assertNotFound();

        $viewer = $this->userWith(['teachers.timetable.view'], $this->branchA);
        $this->actingAs($viewer)->getJson(self::API)->assertOk()->assertJsonPath('data.can_manage', false);
        $this->actingAs($viewer)->postJson(self::API, [])->assertForbidden();
        $this->actingAs($viewer)->postJson(self::API . "/{$id}/end")->assertForbidden();
        $this->actingAs($this->userWith([], $this->branchA))->getJson(self::API)->assertForbidden();
    }

    public function test_the_page_and_the_sheet_render(): void
    {
        $periods = $this->periods();
        $teacher = $this->teacher();
        ReserveDuty::create([
            'branch_id' => $this->branchA->id, 'academic_year_id' => $this->year->id, 'teacher_id' => $teacher->id, 'weekday' => 1,
            'teaching_period_id' => $periods[1]->id, 'started_on' => '2027-01-01',
        ]);

        $this->actingAs($this->staff())->get('/teachers/reserves')->assertOk()->assertSee('إضافة معلم إلى الاحتياط');
        $this->actingAs($this->staff())->get('/teachers/reserves/print')->assertOk()->assertSee('جدول الاحتياط الأسبوعي')->assertSee($teacher->full_name)
            ->assertSee('<span dir="auto">' . $this->year->name . '</span>', false);
        $this->actingAs($this->hq())->get('/teachers/reserves')->assertOk()->assertSee('اختر الفرع');
        $this->actingAs($this->hq())->get('/teachers/reserves/print')->assertNotFound();
    }
}
