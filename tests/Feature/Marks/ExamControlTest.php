<?php

namespace Tests\Feature\Marks;

use App\Models\Branch;
use App\Models\Marks\ExamHall;
use App\Models\Marks\ExamSeating;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Services\Marks\ExamControlService;
use App\Services\Marks\ExamControlSheets;
use Illuminate\Support\Facades\DB;

/** Feature 011: halls, distribution, committees, seat cards with a QR, minutes and envelopes. */
class ExamControlTest extends MarksTestCase
{
    use BuildsSeats;
    use BuildsSheets;

    private const URL = '/api/v1/marks/control';

    private function scope(array $extra = []): array
    {
        return $extra + ['year' => $this->yearId, 'season' => 'FIRST_TERM'];
    }

    private function query(array $extra = [], string $path = ''): string
    {
        return self::URL . $path . '?' . http_build_query($this->scope($extra));
    }

    private function hall(string $name, int $capacity, ?Branch $branch = null): ExamHall
    {
        return ExamHall::create(['branch_id' => ($branch ?? $this->branchA)->id, 'name' => $name, 'capacity' => $capacity]);
    }

    /** @return StudentEnrollment[] numbered level-1 students of branch A */
    private function students(array $names, array $extra = []): array
    {
        $out = array_map(fn ($n) => $this->enrollmentFor($this->branchA, 'REGULAR', 1, ['first_name' => $n] + $extra), $names);
        $this->generateSeats($this->branchUser('branch_manager'))->assertOk();

        return $out;
    }

    private function placeOf(StudentEnrollment $e): ?array
    {
        $row = ExamSeating::withoutGlobalScopes()->where('enrollment_id', $e->id)->first();

        return $row?->exam_hall_id === null ? null : [$row->exam_hall_id, $row->place];
    }

    private function audits(string $type): int
    {
        return DB::table('system_audit_trails')->where('event_type', $type)->count();
    }

    private function world(): void
    {
        $this->publishRules();
        $this->seatWorld();
    }

    /** @isolates POST api/v1/marks/control/distribute */
    public function test_distribution_fills_halls_in_seat_order_and_never_moves_a_seated_student(): void
    {
        $this->world();
        [$c, $a, $b] = $this->students(['جمال', 'أحمد', 'بكر']);
        $two = $this->hall('قاعة 2', 2);
        $ten = $this->hall('قاعة 10', 2);
        $manager = $this->branchUser('branch_manager');

        $this->actingAs($manager)->postJson(self::URL . '/distribute', $this->scope(['halls' => [$ten->id, $two->id]]))
            ->assertOk()->assertJsonPath('data.seated', 3)->assertJsonPath('data.left', 0);
        $this->assertSame([[$two->id, 1], [$two->id, 2], [$ten->id, 1]], [$this->placeOf($a), $this->placeOf($b), $this->placeOf($c)]);
        $this->assertSame(1, $this->audits('EXAM_SEATING_CHANGED'));

        // later arrivals take the free places; the one too many is reported, the seated ones stay
        [$d, $e] = $this->students(['أمين', 'أنور']);
        $this->actingAs($manager)->postJson(self::URL . '/distribute', $this->scope(['halls' => [$ten->id, $two->id]]))
            ->assertOk()->assertJsonPath('data.seated', 1)->assertJsonPath('data.left', 1);
        $this->assertSame([$two->id, 1], $this->placeOf($a));
        $this->assertSame([$ten->id, 2], $this->placeOf($d));
        $this->assertNull($this->placeOf($e));

        // a hall made smaller than the students in it takes nobody, even when a low place is empty
        $this->actingAs($manager)->putJson(self::URL . '/seat', $this->scope(['enrollment_id' => $c->id, 'hall_id' => null]))->assertOk();
        $ten->update(['capacity' => 1]);
        $this->actingAs($manager)->putJson(self::URL . '/seat', $this->scope(['enrollment_id' => $c->id, 'hall_id' => $ten->id]))->assertStatus(422);

        $other = $this->hall('قاعة ب', 5, $this->branchB);
        $this->actingAs($manager)->postJson(self::URL . '/distribute', $this->scope(['halls' => [$other->id]]))->assertStatus(422);
        $this->actingAs($manager)->postJson(self::URL . '/distribute', $this->scope(['halls' => [$two->id], 'branch_id' => $this->branchB->id]))->assertStatus(404);
        $this->actingAs($this->userWithRole('hq_exams_director'))->postJson(self::URL . '/distribute', $this->scope(['halls' => [$two->id], 'branch_id' => $this->branchA->id]))->assertStatus(403);
        $this->assertNull($this->placeOf($e));
    }

    public function test_male_and_female_students_never_share_a_hall(): void
    {
        $this->world();
        [$m] = $this->students(['أحمد'], ['gender' => 'MALE']);
        [$f] = $this->students(['أسماء'], ['gender' => 'FEMALE']);
        $one = $this->hall('قاعة 1', 10);
        $manager = $this->branchUser('branch_manager');

        $this->actingAs($manager)->postJson(self::URL . '/distribute', $this->scope(['halls' => [$one->id]]))->assertOk()->assertJsonPath('data.seated', 1)->assertJsonPath('data.left', 1);
        $this->assertNotNull($this->placeOf($m));
        $this->actingAs($manager)->putJson(self::URL . '/seat', $this->scope(['enrollment_id' => $f->id, 'hall_id' => $one->id]))->assertStatus(422)->assertJsonValidationErrors('hall_id');

        $two = $this->hall('قاعة 2', 10);
        $this->actingAs($manager)->postJson(self::URL . '/distribute', $this->scope(['halls' => [$one->id, $two->id]]))->assertOk();
        $this->assertSame([$two->id, 1], $this->placeOf($f));
    }

    public function test_students_without_a_number_deprived_or_suspended_are_not_seated(): void
    {
        $this->world();
        [$ok, $deprived, $suspended] = $this->students(['أحمد', 'درويش', 'سالم']);
        $unnumbered = $this->named($this->branchA, 'ياسر');
        $suspended->forceFill(['annual_status' => 'SUSPENDED'])->save();
        for ($i = 1; $i <= 12; $i++) {
            \App\Models\StudentAttendance::create([
                'student_id' => $deprived->student_id, 'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId,
                'record_date' => \Carbon\Carbon::parse('2026-09-01')->addDays($i)->format('Y-m-d'), 'status' => 'ABSENT_UNEXCUSED',
            ]);
        }
        $hall = $this->hall('قاعة 1', 10);

        $this->actingAs($this->branchUser('branch_manager'))->postJson(self::URL . '/distribute', $this->scope(['halls' => [$hall->id]]))
            ->assertOk()->assertJsonPath('data.seated', 1)->assertJsonPath('data.without_number', 1);
        $this->assertNotNull($this->placeOf($ok));
        foreach ([$deprived, $suspended, $unnumbered] as $e) {
            $this->assertNull($this->placeOf($e));
        }
    }

    /** @isolates PUT api/v1/marks/control/seat
     *  @isolates POST api/v1/marks/control/clear */
    public function test_moving_and_clearing_keep_the_row_and_stay_in_the_branch(): void
    {
        $this->world();
        [$a, $b] = $this->students(['أحمد', 'بكر']);
        $foreign = $this->named($this->branchB, 'بلال');
        [$one, $two] = [$this->hall('قاعة 1', 2), $this->hall('قاعة 2', 1)];
        $manager = $this->branchUser('branch_manager');
        $this->actingAs($manager)->postJson(self::URL . '/distribute', $this->scope(['halls' => [$one->id]]))->assertOk();

        $move = fn ($e, $hall, $user = null) => $this->actingAs($user ?? $manager)->putJson(self::URL . '/seat', $this->scope(['enrollment_id' => $e->id, 'hall_id' => $hall]));
        $move($a, $two->id)->assertOk();
        $this->assertSame([$two->id, 1], $this->placeOf($a));
        $move($b, $two->id)->assertStatus(422); // full
        $this->assertSame([$one->id, 2], $this->placeOf($b));
        $move($foreign, $one->id)->assertStatus(404);
        $move($a, $one->id, $this->userWithRole('hq_exams_director'))->assertStatus(403);
        $move($b, null)->assertOk();
        $this->assertNull($this->placeOf($b));

        $this->actingAs($this->otherBranchManager())->postJson(self::URL . '/clear', $this->scope())->assertOk()->assertJsonPath('data.freed', 0);
        $this->actingAs($manager)->postJson(self::URL . '/clear', $this->scope(['branch_id' => $this->branchB->id]))->assertStatus(404);
        $this->actingAs($this->userWithRole('hq_exams_director'))->postJson(self::URL . '/clear', $this->scope(['branch_id' => $this->branchA->id]))->assertStatus(403);
        $this->actingAs($manager)->postJson(self::URL . '/clear', $this->scope())->assertOk()->assertJsonPath('data.freed', 1);
        $this->assertNull($this->placeOf($a));
        $this->assertSame(2, DB::table('exam_seatings')->count(), 'rows are kept');
    }

    /** @isolates GET api/v1/marks/control
     *  @isolates POST api/v1/marks/control/halls
     *  @isolates PUT api/v1/marks/control/halls/{id} */
    public function test_halls_are_saved_audited_and_seen_by_their_branch_only(): void
    {
        $this->world();
        $this->students(['أحمد']);
        $manager = $this->branchUser('branch_manager');

        $id = $this->actingAs($manager)->postJson(self::URL . '/halls', ['name' => 'قاعة 1', 'capacity' => 30])->assertOk()->json('data.id');
        $this->actingAs($manager)->postJson(self::URL . '/halls', ['name' => 'قاعة 1', 'capacity' => 20])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->actingAs($manager)->postJson(self::URL . '/halls', ['name' => 'قاعة 2', 'capacity' => 0])->assertStatus(422);
        $this->actingAs($manager)->putJson(self::URL . "/halls/{$id}", ['name' => 'القاعة الكبرى', 'capacity' => 40, 'is_active' => false])->assertOk();
        $this->assertSame(2, $this->audits('EXAM_HALL_SAVED'));

        $this->actingAs($manager)->getJson($this->query())->assertOk()
            ->assertJsonPath('data.halls.0.name', 'القاعة الكبرى')->assertJsonPath('data.halls.0.is_active', false)
            ->assertJsonPath('data.levels.0.total', 1)->assertJsonPath('data.students.0.hall_id', null)->assertJsonPath('data.mixed', false);

        $other = $this->otherBranchManager();
        $this->actingAs($other)->getJson($this->query())->assertOk()->assertJsonPath('data.halls', [])->assertJsonPath('data.students', []);
        $this->actingAs($other)->getJson($this->query(['branch_id' => $this->branchA->id]))->assertStatus(404);
        $this->actingAs($other)->putJson(self::URL . "/halls/{$id}", ['name' => 'س', 'capacity' => 1])->assertStatus(404);
        $this->actingAs($other)->postJson(self::URL . '/halls', ['name' => 'س', 'capacity' => 1, 'branch_id' => $this->branchA->id])->assertStatus(404);
        $noRight = $this->userWithRole('hq_exams_director');
        $this->actingAs($noRight)->getJson($this->query(['branch_id' => $this->branchA->id]))->assertStatus(403);
        $this->actingAs($noRight)->postJson(self::URL . '/halls', ['name' => 'س', 'capacity' => 1, 'branch_id' => $this->branchA->id])->assertStatus(403);
        $this->actingAs($noRight)->putJson(self::URL . "/halls/{$id}", ['name' => 'س', 'capacity' => 1, 'branch_id' => $this->branchA->id])->assertStatus(403);
        $this->actingAs($this->hqDirector())->getJson($this->query())->assertStatus(422)->assertJsonValidationErrors('branch_id');
        $this->assertSame(1, DB::table('exam_halls')->count());
    }

    /** @isolates POST api/v1/marks/control/committees
     *  @isolates PUT api/v1/marks/control/committees/{id} */
    public function test_committees_need_one_head_and_stay_in_their_branch(): void
    {
        $this->world();
        $hall = $this->hall('قاعة 1', 5);
        $foreignHall = $this->hall('قاعة 1', 5, $this->branchB);
        $manager = $this->branchUser('branch_manager');
        $data = fn (array $members, array $extra = []) => $this->scope($extra + ['kind' => 'INVIGILATION', 'name' => 'لجنة 1', 'members' => $members]);
        $head = ['name' => 'علي', 'role' => 'HEAD'];
        $observer = ['name' => 'عمر', 'role' => 'OBSERVER', 'hall_id' => $hall->id];

        foreach ([[$observer], [$head, ['role' => 'HEAD'] + $observer], [$head, ['name' => 'علي'] + $observer], [$head, ['role' => 'CORRECTOR'] + $observer], [$head, ['hall_id' => $foreignHall->id] + $observer]] as $bad) {
            $this->actingAs($manager)->postJson(self::URL . '/committees', $data($bad))->assertStatus(422)->assertJsonValidationErrors('members');
        }
        $id = $this->actingAs($manager)->postJson(self::URL . '/committees', $data([$head, $observer]))->assertOk()->json('data.id');
        $this->actingAs($manager)->putJson(self::URL . "/committees/{$id}", $data([$head, $observer], ['is_active' => false]))->assertOk();
        $this->actingAs($manager)->getJson($this->query())->assertOk()->assertJsonPath('data.committees.0.is_active', false)->assertJsonPath('data.committees.0.members.1.hall_id', $hall->id);
        $this->assertSame(2, $this->audits('EXAM_COMMITTEE_SAVED'));

        $this->actingAs($this->otherBranchManager())->putJson(self::URL . "/committees/{$id}", $data([$head]))->assertStatus(404);
        $this->actingAs($manager)->postJson(self::URL . '/committees', $data([$head], ['branch_id' => $this->branchB->id]))->assertStatus(404);
        $noRight = $this->userWithRole('hq_exams_director');
        $this->actingAs($noRight)->postJson(self::URL . '/committees', $data([$head], ['branch_id' => $this->branchA->id]))->assertStatus(403);
        $this->actingAs($noRight)->putJson(self::URL . "/committees/{$id}", $data([$head], ['branch_id' => $this->branchA->id]))->assertStatus(403);
        $this->assertSame(1, DB::table('exam_committees')->count());
    }

    /** @isolates GET api/v1/marks/control/print */
    public function test_every_print_carries_the_saved_distribution_and_is_audited(): void
    {
        $this->world();
        [$a, $b] = $this->students(['أحمد', 'بكر']);
        [$one, $two] = [$this->hall('قاعة 1', 1), $this->hall('قاعة 2', 1)];
        $manager = $this->branchUser('branch_manager');
        $print = fn (string $doc, array $q = [], $user = null) => $this->actingAs($user ?? $manager)->get($this->query($q + ['doc' => $doc], '/print'), ['Accept' => 'text/html,application/json']);

        $print('cards')->assertStatus(422)->assertJsonPath('code', 'NOTHING_TO_PRINT'); // nobody seated yet
        $this->actingAs($manager)->postJson(self::URL . '/distribute', $this->scope(['halls' => [$one->id, $two->id]]))->assertOk();
        $this->actingAs($manager)->postJson(self::URL . '/committees', $this->scope(['kind' => 'INVIGILATION', 'name' => 'اللجنة الأولى', 'members' => [
            ['name' => 'علي الرئيس', 'role' => 'HEAD'], ['name' => 'عمر الملاحظ', 'role' => 'OBSERVER', 'hall_id' => $one->id],
        ]]))->assertOk();
        $subject = app(ExamControlService::class)->subjects($this->yearId, 'FIRST_TERM')->firstWhere('level_order', 1);
        $this->actingAs($manager)->postJson(self::URL . '/committees', $this->scope(['kind' => 'GRADING', 'name' => 'لجنة التصحيح', 'subject_id' => $subject['id'], 'members' => [['name' => 'سعد المصحح', 'role' => 'HEAD']]]))->assertOk();

        $cards = $print('cards')->assertOk()->getContent();
        foreach (['أحمد', 'بكر', $this->seatOf($a), $this->seatOf($b), 'قاعة 1', 'قاعة 2'] as $text) {
            $this->assertStringContainsString($text, $cards);
        }
        $this->assertSame(2, substr_count($cards, '<svg'), 'one QR per card');
        $this->assertStringNotContainsString('بكر', $print('cards', ['hall_id' => $one->id])->assertOk()->getContent());

        $list = $print('hall_list')->assertOk()->getContent();
        $this->assertSame(2, substr_count($list, '<section'));
        $this->assertStringContainsString('عمر الملاحظ', $list);
        $this->assertStringContainsString('سعد المصحح', $print('committees')->assertOk()->getContent());

        foreach (['envelope_questions', 'envelope_answers', 'minutes_opening', 'minutes_session'] as $doc) {
            $html = $print($doc, ['subject_id' => $subject['id'], 'date' => '2032-01-10', 'time' => '09:00'])->assertOk()->getContent();
            $this->assertSame(2, substr_count($html, '<section'), $doc);
            foreach ([$subject['name'], 'قاعة 1', '2032-01-10', '09:00', 'علي الرئيس'] as $text) {
                $this->assertStringContainsString(e($text), $html, $doc);
            }
        }
        $handover = $print('minutes_handover', ['subject_id' => $subject['id']])->assertOk()->getContent();
        $this->assertSame(1, substr_count($handover, '<section'));
        $this->assertStringContainsString('سعد المصحح', $handover);
        $this->assertSame(9, DB::table('system_audit_trails')->where('event_type', 'DOCUMENT_SHEET_PRINTED')->where('new_values', 'like', '%EXAM_%')->count());

        $print('cards', [], $this->otherBranchManager())->assertStatus(422);
        $print('cards', ['branch_id' => $this->branchB->id])->assertStatus(404);
        $print('cards', ['branch_id' => $this->branchA->id], $this->userWithRole('hq_exams_director'))->assertStatus(403);
    }

    public function test_the_qr_of_a_card_opens_without_login_and_only_with_its_signature(): void
    {
        $this->world();
        [$a] = $this->students(['أحمد']);
        $hall = $this->hall('قاعة 1', 5);
        $manager = $this->branchUser('branch_manager');
        $this->actingAs($manager)->postJson(self::URL . '/distribute', $this->scope(['halls' => [$hall->id]]))->assertOk();
        $url = ExamControlSheets::cardUrl(ExamSeating::withoutGlobalScopes()->value('id'));
        auth()->logout();
        $this->app['auth']->forgetGuards();

        $this->get($url)->assertOk()->assertSee('البطاقة صحيحة')->assertSee('أحمد')->assertSee($this->seatOf($a))->assertSee('قاعة 1');
        $this->get(strtok($url, '?'))->assertNotFound()->assertDontSee('أحمد');
        $this->get($url . '0')->assertNotFound()->assertDontSee('أحمد');

        $a->forceFill(['annual_status' => 'SUSPENDED'])->save();
        $this->get($url)->assertNotFound()->assertSee('البطاقة غير صالحة')->assertDontSee('أحمد');
    }

    public function test_the_diploma_uses_central_numbers_only_after_they_are_sent(): void
    {
        $this->world();
        $e = $this->named($this->branchA, 'أحمد', 3);
        $hall = $this->hall('قاعة 1', 5);
        $hq = $this->hqDirector();
        $run = fn () => $this->actingAs($hq)->postJson(self::URL . '/distribute', $this->scope(['season' => 'DIPLOMA', 'branch_id' => $this->branchA->id, 'halls' => [$hall->id]]))->assertOk();
        $this->actingAs($hq)->postJson('/api/v1/marks/seats/generate-central', ['year' => $this->yearId])->assertOk();

        $run()->assertJsonPath('data.seated', 0)->assertJsonPath('data.without_number', 1);
        $this->actingAs($hq)->postJson('/api/v1/marks/seats/send-central', ['year' => $this->yearId])->assertOk();
        $run()->assertJsonPath('data.seated', 1);
        $this->assertSame([$hall->id, 1], $this->placeOf($e));
    }

    public function test_the_second_round_seats_only_confirmed_students(): void
    {
        $this->world();
        [$passed, $failed] = $this->students(['أحمد', 'بكر']);
        $subject = app(ExamControlService::class)->subjects($this->yearId, 'SECOND_ROUND')->firstWhere('level_order', 1);
        $id = DB::table('round_assignments')->insertGetId([
            'enrollment_id' => $failed->id, 'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId, 'round' => 'SECOND',
            'reason' => 'FAILED_SUBJECTS', 'status' => 'CONFIRMED', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('round_assignment_subjects')->insert(['round_assignment_id' => $id, 'subject_id' => $subject['id']]);
        $hall = $this->hall('قاعة 1', 5);
        $manager = $this->branchUser('branch_manager');
        $season = ['season' => 'SECOND_ROUND'];

        $this->actingAs($manager)->postJson(self::URL . '/distribute', $this->scope($season + ['halls' => [$hall->id]]))->assertOk()->assertJsonPath('data.seated', 1);
        $this->assertNull($this->placeOf($passed));
        $html = $this->actingAs($manager)->get($this->query($season + ['doc' => 'envelope_questions'], '/print'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, '<section'), 'only the subject somebody sits');
        $this->assertStringContainsString(e($subject['name']), $html);
    }

    public function test_the_screen_opens_by_permission_and_a_closed_module_or_year_refuses(): void
    {
        $this->world();
        $manager = $this->branchUser('branch_manager');
        $html = $this->actingAs($manager)->get('/marks/control')->assertOk()->assertSee('controlPage()', false)->assertSee('بطاقات الجلوس')->getContent();
        $this->assertStringNotContainsString('id="filter-branch"', $html);
        $this->assertSame(substr_count($html, '<div'), substr_count($html, '</div>'));
        $this->assertStringContainsString('id="filter-branch"', $this->actingAs($this->hqDirector())->get('/marks/control')->assertOk()->getContent());
        $this->actingAs($this->userWithRole('hq_exams_director'))->get('/marks/control')->assertStatus(403);

        DB::table('academic_years')->where('id', $this->yearId)->update(['is_locked' => true]);
        $this->actingAs($manager)->postJson(self::URL . '/clear', $this->scope())->assertStatus(422)->assertJsonValidationErrors('year');
    }
}
