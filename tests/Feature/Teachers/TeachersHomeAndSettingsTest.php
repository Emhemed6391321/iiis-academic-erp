<?php

namespace Tests\Feature\Teachers;

use App\Models\Teachers\TeacherAttendance;
use App\Models\Teachers\TeacherMovement;
use App\Services\Teachers\TeacherPostingService;
use App\Services\Teachers\TeachersSettings;
use Illuminate\Support\Facades\DB;

class TeachersHomeAndSettingsTest extends TeachersTestCase
{
    public function test_the_home_page_lists_what_waits_for_the_branch(): void
    {
        $this->day();

        $data = $this->actingAs($this->staff())->getJson('/api/v1/teachers/overview?branch_id=' . $this->branchB->id)->assertOk()->json('data');
        $this->assertSame([
            'معلمون منقولون ينتظرون قبول الفرع' => 1, 'ملفات ناقصة' => 2, 'حصص اليوم التي غاب معلمها ولا بديل لها' => 1, 'معلمون لم يُسجل حضورهم اليوم' => 1,
        ], array_column($data['todo'], 'count', 'label'));
        $this->assertSame([
            'المعلمون على رأس العمل' => 2, 'الفصول' => 1, 'الحصص الأسبوعية' => 1, 'المعلمون الغائبون اليوم' => 1, 'طلبات نقل وتكليف مفتوحة' => 1,
        ], array_column($data['figures'], 'value', 'label'));
        $this->assertSame(['2027-02-01', true, 1, 1], [$data['today']['date'], $data['today']['working'], $data['today']['lessons'], $data['today']['away']]);
        $this->assertContains('/teachers/movements?box=todo', array_column($data['todo'], 'href'));
        $this->assertContains('/teachers/movements?box=open', array_column($data['figures'], 'href'));

        $this->actingAs($this->staff())->get('/teachers')->assertOk()->assertSee('ما ينتظرك')->assertSee('ملفات ناقصة')->assertDontSee('ملفات تنتظر التوثيق')->assertDontSee('<h2>الفروع</h2>', false);
    }

    public function test_the_general_administration_decides_verifies_and_sees_the_branches(): void
    {
        $this->day();
        $hq = $this->hq();

        $todo = array_column($this->actingAs($hq)->getJson('/api/v1/teachers/overview')->assertOk()->json('data.todo'), 'count', 'label');
        $this->assertSame(1, $todo['طلبات نقل وتكليف تنتظر قرار الإدارة العامة']);
        $this->assertSame(4, $todo['ملفات تنتظر التوثيق']);
        $this->assertArrayNotHasKey('معلمون منقولون ينتظرون قبول الفرع', $todo);
        $this->actingAs($hq)->get('/teachers')->assertOk()->assertSee('<h2>الفروع</h2>', false)->assertSee($this->branchA->name)->assertSee($this->branchB->name);
        $this->actingAs($hq)->get('/teachers?branch_id=' . $this->branchB->id)->assertOk()->assertSee('/teachers/list?branch_id=' . $this->branchB->id, false)
            ->assertSee('/teachers/movements?box=open&amp;branch_id=' . $this->branchB->id, false);
    }

    public function test_a_teacher_away_in_two_branches_is_counted_once(): void
    {
        $shared = $this->teacher($this->branchA);
        app(TeacherPostingService::class)->openAdditional($shared, (int) $this->branchB->id, null);
        $hq = $this->hq();
        foreach ([$this->branchA, $this->branchB] as $branch) {
            TeacherAttendance::create([
                'branch_id' => $branch->id, 'academic_year_id' => $this->year->id, 'teacher_id' => $shared->id, 'record_date' => '2027-02-01',
                'status' => 'ABSENT', 'recorded_by' => $hq->id,
            ]);
        }

        $this->assertSame(1, $this->actingAs($hq)->getJson('/api/v1/teachers/overview')->assertOk()->json('data.today.away'));
    }

    public function test_nothing_is_offered_without_its_permission(): void
    {
        $this->day();
        $recorder = $this->userWith(['teachers.attendance'], $this->branchA);

        $this->actingAs($recorder)->getJson('/api/v1/teachers/overview')->assertStatus(403);
        $this->actingAs($recorder)->get('/teachers')->assertOk()->assertSee('حصص اليوم التي غاب معلمها')->assertDontSee('ملفات ناقصة')
            ->assertDontSee('ينتظرون قبول الفرع')->assertDontSee('href="/teachers/list', false);
        $this->actingAs($this->userWith([], $this->branchA))->get('/teachers')->assertStatus(403);
    }

    public function test_a_holiday_asks_for_no_attendance(): void
    {
        $this->day();
        DB::table('academic_calendar_events')->insert(['academic_year_id' => $this->year->id, 'title' => 'عطلة', 'event_date' => '2027-02-01', 'is_holiday' => 1]);

        $data = $this->actingAs($this->staff())->getJson('/api/v1/teachers/overview')->assertOk()->json('data');
        $this->assertFalse($data['today']['working']);
        $this->assertArrayNotHasKey('معلمون لم يُسجل حضورهم اليوم', array_column($data['todo'], 'count', 'label'));
        $this->actingAs($this->staff())->get('/teachers')->assertOk()->assertSee('ليس يوم دراسة');
    }

    public function test_settings_are_saved_validated_and_audited(): void
    {
        $hq = $this->hq();
        $this->actingAs($hq)->getJson('/api/v1/teachers/settings')->assertOk()->assertJson(['data' => ['default_weekly_quota' => 16, 'transfer_window_open' => true]]);

        foreach ([['default_weekly_quota' => 0, 'transfer_window_open' => true], ['default_weekly_quota' => 41, 'transfer_window_open' => true], ['default_weekly_quota' => 10]] as $bad) {
            $this->actingAs($hq)->putJson('/api/v1/teachers/settings', $bad)->assertStatus(422);
        }
        $this->actingAs($hq)->putJson('/api/v1/teachers/settings', ['default_weekly_quota' => 18, 'transfer_window_open' => false, 'reason' => 'بداية العام'])
            ->assertOk()->assertJson(['success' => true, 'data' => ['default_weekly_quota' => 18, 'transfer_window_open' => false]]);

        $this->assertSame(18, TeachersSettings::defaultQuota());
        $this->assertFalse(TeachersSettings::transferWindowOpen());
        $row = DB::table('system_audit_trails')->where('event_type', 'TEACHERS_SETTINGS_CHANGED')->first();
        $this->assertNotNull($row);
        $this->assertStringContainsString('18', (string) $row->new_values);

        $this->actingAs($this->staff())->getJson('/api/v1/teachers/settings')->assertStatus(403);
        $this->actingAs($this->staff())->putJson('/api/v1/teachers/settings', ['default_weekly_quota' => 5, 'transfer_window_open' => true])->assertStatus(403);
    }

    public function test_the_settings_page_shows_each_part_to_its_permission(): void
    {
        $this->actingAs($this->hq())->get('/teachers/settings')->assertOk()->assertSee('الإعدادات العامة')->assertSee('أوقات الحصص')->assertSee('اختر الفرع');
        $this->actingAs($this->staff())->get('/teachers/settings')->assertOk()->assertSee('أوقات الحصص')->assertDontSee('الإعدادات العامة')->assertDontSee('<select', false);
        $this->actingAs($this->userWith(['teachers.settings']))->get('/teachers/settings')->assertOk()->assertSee('الإعدادات العامة')->assertDontSee('<h2>أوقات الحصص</h2>', false);
        $this->actingAs($this->userWith(['teachers.view'], $this->branchA))->get('/teachers/settings')->assertStatus(403);
    }

    /** Branch A today: two teachers, one absent with a lesson and no substitute, one not recorded; one teacher coming from B. */
    private function day(): void
    {
        $absent = $this->teacher($this->branchA);
        $this->teacher($this->branchA);
        $there = $this->teacher($this->branchB);
        $user = $this->hq();
        $this->lesson($this->assignment($absent, $this->teachingClass()), 1, $this->periods()[1]);
        TeacherAttendance::create([
            'branch_id' => $this->branchA->id, 'academic_year_id' => $this->year->id, 'teacher_id' => $absent->id, 'record_date' => '2027-02-01',
            'status' => 'ABSENT', 'recorded_by' => $user->id,
        ]);
        $this->movement('TM-2', $there->id, $this->branchB->id, $this->branchA->id, 'PENDING_RECEIVER', $user->id);
        // waits for the general administration and does not concern branch A
        $third = (int) DB::table('branches')->whereNotIn('id', [$this->branchA->id, $this->branchB->id])->value('id');
        $this->movement('TM-1', $this->teacher($this->branchB)->id, $this->branchB->id, $third, 'PENDING_CENTRAL', $user->id);
    }

    private function movement(string $number, int $teacher, int $from, int $to, string $status, int $user): void
    {
        TeacherMovement::create([
            'movement_number' => $number, 'teacher_id' => $teacher, 'type' => 'TRANSFER', 'from_branch_id' => $from, 'to_branch_id' => $to,
            'reason' => 'سبب الطلب', 'status' => $status, 'requested_by' => $user,
        ]);
    }
}
