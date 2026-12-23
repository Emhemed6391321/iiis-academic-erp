<?php

namespace Tests\Feature\Teachers;

use App\Models\Teachers\ReserveDuty;
use App\Models\Teachers\Teacher;
use App\Models\Teachers\TeacherAttendance;
use App\Models\Teachers\TeacherSubstitution;
use App\Models\Teachers\TeachingPeriod;
use App\Models\Teachers\TimetableEntry;
use App\Models\User;
use App\Services\Teachers\TeacherPostingService;
use Illuminate\Support\Facades\DB;

class SubstitutionsTest extends TeachersTestCase
{
    private const API = '/api/v1/teachers/substitutions';
    private const DAY = '2027-02-01';

    private User $user;
    private Teacher $absent;
    private TimetableEntry $entry;
    /** @var array<int, TeachingPeriod> */
    private array $periods;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->staff();
        $this->periods = $this->periods();
        $this->absent = $this->teacher();
        $this->entry = $this->lesson($this->assignment($this->absent, $this->teachingClass()), 1, $this->periods[1]);
        $this->mark($this->absent, 'ABSENT');
        $this->actingAs($this->user);
    }

    private function mark(Teacher $teacher, string $status, ?int $branchId = null): void
    {
        TeacherAttendance::create([
            'branch_id' => $branchId ?? $this->branchA->id, 'academic_year_id' => $this->year->id, 'teacher_id' => $teacher->id,
            'record_date' => self::DAY, 'status' => $status, 'recorded_by' => $this->user->id,
        ]);
    }

    private function assign(Teacher $teacher, ?int $entryId = null)
    {
        return $this->postJson(self::API, ['entry_id' => $entryId ?? $this->entry->id, 'date' => self::DAY, 'teacher_id' => $teacher->id]);
    }

    private function candidateIds(): array
    {
        return array_column($this->getJson(self::API . '/candidates?date=' . self::DAY . '&entry_id=' . $this->entry->id)->assertOk()->json('data.items'), 'id');
    }

    public function test_cover_is_assigned_followed_up_and_cancelled(): void
    {
        $substitute = $this->teacher();

        $this->getJson(self::API)->assertOk()->assertJsonPath('data.summary', ['total' => 1, 'covered' => 0, 'uncovered' => 1])
            ->assertJsonPath('data.lessons.0.entry_id', $this->entry->id)->assertJsonPath('data.lessons.0.period.start', '08:00')
            ->assertJsonPath('data.lessons.0.absence_status', 'ABSENT')->assertJsonPath('data.lessons.0.substitution', null);

        $id = $this->assign($substitute)->assertOk()->json('data.id');
        $this->getJson(self::API)->assertJsonPath('data.summary.covered', 1)->assertJsonPath('data.lessons.0.substitution.teacher.id', $substitute->id)
            ->assertJsonPath('data.lessons.0.substitution.status', 'ASSIGNED');
        $this->assign($this->teacher())->assertStatus(409);

        $this->putJson(self::API . "/{$id}", ['status' => 'DONE', 'notes' => 'نفذت كاملة'])->assertOk();
        $this->putJson(self::API . "/{$id}", ['status' => 'CANCELLED'])->assertOk();
        $row = TeacherSubstitution::query()->findOrFail($id);
        $this->assertNull($row->active_slot);
        $this->assertSame('نفذت كاملة', $row->notes);
        $this->putJson(self::API . "/{$id}", ['status' => 'DONE'])->assertStatus(409);
        $this->putJson(self::API . "/{$id}", ['status' => 'WHAT'])->assertStatus(422);
        $this->assign($substitute)->assertOk();
        $this->assertSame(4, DB::table('system_audit_trails')->where('event_type', 'TEACHER_SUBSTITUTION_SAVED')->count());
    }

    public function test_only_free_teachers_of_the_branch_are_offered_best_first(): void
    {
        $covered = $this->teacher();
        $reserve = $this->teacher(null, ['specialization' => 'مقرر']);
        $plain = $this->teacher();
        $away = $this->teacher();
        $this->mark($away, 'LEAVE');
        $busy = $this->teacher();
        $this->lesson($this->assignment($busy, $this->teachingClass()), 1, $this->periods[1]);
        // busy by time in another branch: its period number differs, its hours overlap
        $elsewhere = $this->teacher();
        app(TeacherPostingService::class)->openAdditional($elsewhere, (int) $this->branchB->id, null);
        $other = TeachingPeriod::create(['branch_id' => $this->branchB->id, 'period_no' => 7, 'start_time' => '08:30', 'end_time' => '09:15']);
        $this->lesson($this->assignment($elsewhere, $this->teachingClass($this->branchB)), 1, $other);
        ReserveDuty::create([
            'branch_id' => $this->branchA->id, 'academic_year_id' => $this->year->id, 'teacher_id' => $reserve->id, 'weekday' => 1,
            'teaching_period_id' => $this->periods[1]->id, 'started_on' => '2027-01-01',
        ]);
        $second = $this->lesson($this->assignment($this->absent, $this->teachingClass()), 1, $this->periods[2]);
        $this->assign($covered, $second->id)->assertOk();
        $foreign = $this->teacher($this->branchB);

        $this->assertSame([$reserve->id, $plain->id, $covered->id], $this->candidateIds());
        $this->getJson(self::API . '/candidates?date=' . self::DAY . '&entry_id=' . $this->entry->id)
            ->assertJsonPath('data.items.0.on_reserve', true)->assertJsonPath('data.items.0.specialization_match', true)
            ->assertJsonPath('data.items.2.month_substitutions', 1);

        $this->assign($away)->assertStatus(422)->assertJsonPath('code', 'substitute_away');
        $this->assign($this->absent)->assertStatus(422)->assertJsonPath('code', 'substitute_away');
        $this->assign($busy)->assertStatus(422)->assertJsonPath('code', 'substitute_busy');
        $this->assign($elsewhere)->assertStatus(422)->assertJsonPath('code', 'substitute_busy');
        $this->assign($foreign)->assertNotFound();
        $this->assertSame(1, TeacherSubstitution::query()->count());
    }

    public function test_the_assigned_substitute_cannot_be_recorded_away(): void
    {
        $substitute = $this->teacher();
        app(TeacherPostingService::class)->openAdditional($substitute, (int) $this->branchB->id, null);
        $id = $this->assign($substitute)->assertOk()->json('data.id');
        $save = fn (string $status) => $this->postJson('/api/v1/teachers/attendance', ['date' => self::DAY, 'items' => [['teacher_id' => $substitute->id, 'status' => $status]]]);

        foreach (config('teachers.away_statuses') as $status) {
            $save($status)->assertStatus(422)->assertJsonPath('code', 'substitution_exists');
        }
        // the same person in the other branch he works in
        $this->actingAs($this->staff($this->branchB));
        $save('ABSENT')->assertStatus(422)->assertJsonPath('code', 'substitution_exists');

        $this->actingAs($this->user);
        $this->putJson(self::API . "/{$id}", ['status' => 'NOT_DONE'])->assertOk();
        $save('ABSENT')->assertOk();
        $this->putJson(self::API . "/{$id}", ['status' => 'DONE'])->assertStatus(422)->assertJsonPath('code', 'substitute_away');
    }

    public function test_a_cover_stays_listed_after_a_backdated_end_of_service_of_the_absent_teacher(): void
    {
        $id = $this->assign($this->teacher())->assertOk()->json('data.id');
        $this->actingAs($this->hq())->postJson("/api/v1/teachers/{$this->absent->id}/end-service", [
            'end_reason' => 'RESIGNATION', 'ended_on' => '2027-01-20', 'reason' => 'انقطع عن العمل',
        ])->assertOk();

        $this->actingAs($this->user)->getJson(self::API . '?date=' . self::DAY)->assertOk()->assertJsonPath('data.lessons.0.substitution.id', $id);
        $this->putJson(self::API . "/{$id}", ['status' => 'CANCELLED'])->assertOk();
        $this->getJson(self::API . '?date=' . self::DAY)->assertOk()->assertJsonPath('data.summary.total', 0);
    }

    public function test_the_lesson_must_need_cover_on_that_day(): void
    {
        $substitute = $this->teacher();
        $present = $this->teacher();
        $other = $this->lesson($this->assignment($present, $this->teachingClass()), 1, $this->periods[2]);
        $tomorrow = $this->lesson($this->assignment($this->absent, $this->teachingClass()), 2, $this->periods[1]);

        $this->assign($substitute, $other->id)->assertStatus(422)->assertJsonPath('code', 'teacher_present');
        $this->assign($substitute, $tomorrow->id)->assertStatus(422)->assertJsonPath('code', 'not_scheduled');
        $this->getJson(self::API . '/candidates?date=2027-02-02&entry_id=' . $tomorrow->id)->assertStatus(422)->assertJsonPath('code', 'future_date');
        $this->postJson(self::API, [])->assertStatus(422);

        $this->year->forceFill(['is_locked' => true])->save();
        $this->assign($substitute)->assertStatus(422)->assertJsonPath('code', 'year_closed');
    }

    public function test_permissions_and_branch_isolation(): void
    {
        $id = $this->assign($this->teacher())->assertOk()->json('data.id');
        $mine = $this->teacher($this->branchB);
        $this->actingAs($this->staff($this->branchB));

        $this->getJson(self::API . '?branch_id=' . $this->branchA->id)->assertOk()->assertJsonPath('data.lessons', []);
        $this->getJson(self::API . '/candidates?date=' . self::DAY . '&entry_id=' . $this->entry->id)->assertNotFound();
        $this->assign($mine)->assertNotFound();
        $this->putJson(self::API . "/{$id}", ['status' => 'CANCELLED'])->assertNotFound();

        $this->actingAs($this->userWith(['teachers.timetable.view'], $this->branchA));
        $this->getJson(self::API)->assertForbidden();
        $this->getJson(self::API . '/candidates?date=' . self::DAY . '&entry_id=' . $this->entry->id)->assertForbidden();
        $this->postJson(self::API, [])->assertForbidden();
        $this->putJson(self::API . "/{$id}", ['status' => 'DONE'])->assertForbidden();
    }

    public function test_the_page_and_the_day_order_render(): void
    {
        $substitute = $this->teacher();
        $this->assign($substitute)->assertOk();

        $this->get('/teachers/substitutions')->assertOk()->assertSee('تكليف معلم بديل');
        $this->get('/teachers/substitutions/print?date=' . self::DAY)->assertOk()->assertSee('كشف حصص الاحتياط')
            ->assertSee($this->absent->full_name)->assertSee($substitute->full_name)
            ->assertSee('<span dir="ltr">' . self::DAY . '</span>', false)->assertSee('<span dir="ltr">08:00 - 08:45</span>', false);
    }
}
