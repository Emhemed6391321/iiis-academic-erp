<?php

namespace Tests\Feature\Teachers;

use App\Models\Teachers\Teacher;
use App\Models\Teachers\TeacherAttendance;
use App\Models\Teachers\TeacherSubstitution;
use App\Services\Teachers\TeacherPostingService;
use Illuminate\Support\Facades\DB;

class TeacherAttendanceTest extends TeachersTestCase
{
    private const API = '/api/v1/teachers/attendance';

    private function save(array $items, string $date = '2027-02-01', array $extra = [])
    {
        return $this->postJson(self::API, $extra + ['date' => $date, 'items' => $items]);
    }

    private function row(Teacher $teacher, string $status, array $extra = []): array
    {
        return ['teacher_id' => $teacher->id, 'status' => $status] + $extra;
    }

    public function test_the_day_lists_the_branch_and_saving_upserts_with_one_audit_entry(): void
    {
        $late = $this->teacher();
        $absent = $this->teacher();
        $this->teacher($this->branchB);
        $this->lesson($this->assignment($absent, $this->teachingClass()), 1, $this->periods()[1]);
        $this->actingAs($this->staff());

        $day = $this->getJson(self::API)->assertOk()->assertJsonPath('data.recordable', true)->json('data');
        $this->assertSame([$late->id, $absent->id], array_column(array_column($day['items'], 'teacher'), 'id'));
        $this->assertSame([0, 1], array_column($day['items'], 'lessons'));
        $this->assertNull($day['items'][0]['status']);
        $this->assertSame(2, $day['summary']['unrecorded']);

        $items = [$this->row($late, 'LATE', ['late_minutes' => 10]), $this->row($absent, 'ABSENT', ['late_minutes' => 7, 'notes' => 'دون إذن'])];
        $this->save($items)->assertOk()->assertJsonPath('data.changed', 2);
        $this->save($items)->assertOk()->assertJsonPath('data.changed', 0);
        $this->save([$this->row($late, 'PRESENT', ['late_minutes' => 10])])->assertOk()->assertJsonPath('data.changed', 1);

        $this->assertSame(2, TeacherAttendance::query()->count());
        $this->assertSame(0, TeacherAttendance::query()->where('teacher_id', $late->id)->value('late_minutes'));
        $this->assertSame(0, TeacherAttendance::query()->where('teacher_id', $absent->id)->value('late_minutes'));
        $this->assertSame(2, DB::table('system_audit_trails')->where('event_type', 'TEACHER_ATTENDANCE_SAVED')->count());
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.summary.ABSENT', 1)->assertJsonPath('data.items.1.status_label', 'غائب');
    }

    public function test_dates_and_values_that_are_refused(): void
    {
        $teacher = $this->teacher();
        DB::table('academic_calendar_events')->insert(['academic_year_id' => $this->year->id, 'title' => 'عطلة', 'event_date' => '2027-01-27', 'is_holiday' => 1]);
        $this->actingAs($this->staff());
        $row = [$this->row($teacher, 'PRESENT')];

        $this->save($row, '2027-02-02')->assertStatus(422)->assertJsonPath('code', 'future_date');
        $this->save($row, '2027-01-29')->assertStatus(422)->assertJsonPath('code', 'holiday');
        $this->save($row, '2027-01-27')->assertStatus(422)->assertJsonPath('code', 'holiday');
        $this->save($row, '2001-01-01')->assertStatus(422)->assertJsonPath('code', 'outside_year');
        $this->save([$this->row($teacher, 'SICK')])->assertStatus(422);
        $this->save([$row[0], $row[0]])->assertStatus(422);
        $this->save([])->assertStatus(422);
        $this->getJson(self::API . '?date=2027-01-29')->assertOk()->assertJsonPath('data.recordable', false)->assertJsonPath('data.why', 'هذا اليوم عطلة.');

        $this->year->forceFill(['is_locked' => true])->save();
        $this->save($row)->assertStatus(422)->assertJsonPath('code', 'year_closed');
        $this->assertSame(0, TeacherAttendance::query()->count());
    }

    public function test_an_absent_teacher_with_cover_cannot_be_marked_present(): void
    {
        $absent = $this->teacher();
        $substitute = $this->teacher();
        $period = $this->periods()[1];
        $lesson = $this->lesson($this->assignment($absent, $this->teachingClass()), 1, $period);
        $user = $this->staff();
        $this->actingAs($user);
        $this->save([$this->row($absent, 'ABSENT')])->assertOk();
        TeacherSubstitution::create([
            'branch_id' => $this->branchA->id, 'academic_year_id' => $this->year->id, 'record_date' => '2027-02-01', 'timetable_entry_id' => $lesson->id,
            'teaching_period_id' => $period->id, 'absent_teacher_id' => $absent->id, 'substitute_teacher_id' => $substitute->id, 'created_by' => $user->id,
        ]);

        $this->save([$this->row($absent, 'PRESENT')])->assertStatus(422)->assertJsonPath('code', 'substitution_exists');
        $this->save([$this->row($absent, 'EXCUSED')])->assertOk();
        $this->assertSame('EXCUSED', TeacherAttendance::query()->where('teacher_id', $absent->id)->value('status'));
    }

    public function test_the_month_sheet_counts_the_teaching_days_and_keeps_a_teacher_who_left(): void
    {
        $teacher = $this->teacher();
        $this->actingAs($this->staff());
        $this->save([$this->row($teacher, 'PRESENT')], '2027-01-25')->assertOk();
        $this->save([$this->row($teacher, 'ABSENT')])->assertOk();
        $hq = $this->hq();
        DB::transaction(fn () => app(TeacherPostingService::class)->movePrimary($teacher, (int) $this->branchB->id, $hq, $this->movement($teacher, $hq->id)));
        $this->actingAs($this->staff());

        $data = $this->getJson(self::API . '/month?month=2027-02')->assertOk()->json('data');
        $this->assertSame('2027-02-01', $data['days'][0]['date']);
        $this->assertSame('الاثنين', $data['days'][0]['label']);
        $this->assertNotContains('2027-02-05', array_column($data['days'], 'date'));
        $this->assertSame(['2027-02-01' => 'ABSENT'], $data['rows'][0]['marks']);
        $this->assertSame(1, $data['rows'][0]['totals']['ABSENT']);
        $this->assertSame(0, $data['rows'][0]['totals']['PRESENT']);
        $this->assertSame($teacher->id, $this->getJson(self::API . '?date=2027-01-25')->json('data.items.0.teacher.id'));
    }

    public function test_permissions_and_branch_isolation(): void
    {
        $foreign = $this->teacher($this->branchB);
        $this->actingAs($this->staff($this->branchB));
        $this->save([$this->row($foreign, 'ABSENT')])->assertOk();

        $this->teacher();
        $this->actingAs($this->staff());
        $this->save([$this->row($foreign, 'PRESENT')], '2027-02-01', ['branch_id' => $this->branchB->id])->assertNotFound();
        $this->assertNotContains($foreign->id, array_column(array_column($this->getJson(self::API . '?branch_id=' . $this->branchB->id)->json('data.items'), 'teacher'), 'id'));
        $this->assertNotContains($foreign->id, array_column(array_column($this->getJson(self::API . '/month?branch_id=' . $this->branchB->id)->json('data.rows'), 'teacher'), 'id'));
        $this->assertSame('ABSENT', TeacherAttendance::withoutGlobalScopes()->where('teacher_id', $foreign->id)->value('status'));
        $this->actingAs($this->hq())->getJson(self::API)->assertStatus(422)->assertJsonPath('code', 'branch_required');

        $reader = $this->userWith(['teachers.reports'], $this->branchA);
        $this->actingAs($reader)->getJson(self::API . '/month')->assertOk();
        $this->actingAs($reader)->getJson(self::API)->assertForbidden();
        $this->actingAs($reader)->postJson(self::API, [])->assertForbidden();
        $this->actingAs($this->userWith([], $this->branchA))->getJson(self::API . '/month')->assertForbidden();
    }

    public function test_the_page_and_the_month_sheet_render(): void
    {
        $teacher = $this->teacher();
        $this->actingAs($this->staff());
        $this->save([$this->row($teacher, 'ABSENT')])->assertOk();

        $this->get('/teachers/attendance')->assertOk()->assertSee('الباقون حاضرون');
        $this->get('/teachers/attendance/print?month=2027-02')->assertOk()->assertSee('كشف حضور المعلمين')->assertSee($teacher->full_name)
            ->assertSee('<span dir="ltr">2027-02</span>', false);
        $this->actingAs($this->userWith([], $this->branchA))->get('/teachers/attendance')->assertForbidden();
    }

    private function movement(Teacher $teacher, int $userId): int
    {
        return DB::table('teacher_movements')->insertGetId([
            'movement_number' => 'TM-' . $teacher->id, 'teacher_id' => $teacher->id, 'type' => 'TRANSFER', 'from_branch_id' => $this->branchA->id,
            'to_branch_id' => $this->branchB->id, 'reason' => 'اختبار', 'status' => 'COMPLETED', 'requested_by' => $userId, 'active_slot' => null,
        ]);
    }
}
