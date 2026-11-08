<?php

namespace Tests\Feature\Results;

use App\Models\Results\Appeal;
use App\Models\Results\AppealSubject;
use App\Models\Results\ResultRelease;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * T055: filing an appeal. Only after ANNOUNCED and before the deadline stored at announcement; the subject limit and the
 * failed-only rule come from the policy of the year the release was approved under; AP-YYYY-nnnnnn numbers; one open appeal per
 * (enrollment, round).
 */
class AppealFilingTest extends ResultsTestCase
{
    use BuildsAppeals;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_failed_subject_is_filed_within_the_window_and_audited(): void
    {
        $s = $this->announcedWorld();
        $subject = $this->failedSubjects($s['fail1'])[0];

        $r = $this->file($s['fail1'], [$subject])->assertStatus(201);

        $this->assertMatchesRegularExpression('/^AP-\d{4}-\d{6}$/', $r->json('data.appeal_number'));
        $this->assertSame('FILED', $r->json('data.status'));
        $this->assertNotEmpty($r->json('data.status_label'));
        $appeal = $this->appealRow((int) $r->json('data.id'));
        $this->assertSame($this->branchA->id, (int) $appeal->branch_id);
        $this->assertSame('FIRST', $appeal->round);
        $this->assertNotNull($appeal->deadline_at);
        $this->assertNotNull($appeal->open_key);
        $this->assertSame([$subject], AppealSubject::where('appeal_id', $appeal->id)->pluck('subject_id')->map(fn ($i) => (int) $i)->all());
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'APPEAL_FILED')->count());
    }

    public function test_filing_needs_the_round_to_be_announced(): void
    {
        $this->publishBothYears();
        $this->openResultsModule();
        $s = $this->firstRound($this->branchA, ['fail1' => 'fail1']);
        $subject = $this->failedSubjects($s['fail1'])[0];

        $this->file($s['fail1'], [$subject])->assertStatus(422)->assertJsonPath('code', 'gate_denied');

        $releases = app(\App\Services\Results\ReleaseService::class);
        $release = $releases->request($this->filer(), $this->branchA->id, $this->yearId, 'FIRST');
        $this->file($s['fail1'], [$subject])->assertStatus(422)->assertJsonPath('code', 'gate_denied');
        $releases->approveCentral($this->director(), $release, 'اعتماد النتائج لاختبار الطعون');
        $this->file($s['fail1'], [$subject])->assertStatus(422)->assertJsonPath('code', 'gate_denied');
        $this->assertSame(0, Appeal::withoutGlobalScopes()->count());
    }

    public function test_the_stored_deadline_closes_filing(): void
    {
        $s = $this->announcedWorld();
        $release = ResultRelease::withoutGlobalScopes()->where('branch_id', $this->branchA->id)->where('round', 'FIRST')->firstOrFail();
        $subject = $this->failedSubjects($s['failAll'])[0];

        Carbon::setTestNow($release->appeal_deadline_at->copy());
        $this->file($s['fail1'], [$this->failedSubjects($s['fail1'])[0]])->assertStatus(201); // the last second still counts

        Carbon::setTestNow($release->appeal_deadline_at->copy()->addSecond());
        $this->file($s['failAll'], [$subject])->assertStatus(422)->assertJsonPath('code', 'deadline_passed');

        // the fourth day (announcement day = day 1) is outside a three-day window
        Carbon::setTestNow($release->announced_at->copy()->addDays(3)->startOfDay());
        $this->file($s['failAll'], [$subject])->assertStatus(422)->assertJsonPath('code', 'deadline_passed');
    }

    public function test_the_policy_limit_is_enforced_and_the_first_three_are_accepted(): void
    {
        $s = $this->announcedWorld();
        $failed = $this->failedSubjects($s['failAll']);
        $this->assertGreaterThanOrEqual(4, count($failed), 'fixture must fail at least four subjects');

        $this->file($s['failAll'], array_slice($failed, 0, 4))->assertStatus(422)->assertJsonPath('code', 'limit_exceeded');
        $this->assertSame(0, Appeal::withoutGlobalScopes()->count());

        $this->file($s['failAll'], array_slice($failed, 0, 3))->assertStatus(201);
        $this->assertSame(3, AppealSubject::count());
    }

    public function test_a_passed_subject_cannot_be_appealed(): void
    {
        $s = $this->announcedWorld();
        $passed = $this->passedSubjects($s['fail1']);
        $this->assertNotEmpty($passed);

        $this->file($s['fail1'], [$passed[0]])->assertStatus(422)->assertJsonPath('code', 'not_failed_subject');
        $this->file($s['fail1'], [$this->failedSubjects($s['fail1'])[0], $passed[0]])->assertStatus(422)->assertJsonPath('code', 'not_failed_subject');
        $this->assertSame(0, Appeal::withoutGlobalScopes()->count());
    }

    public function test_bad_input_is_a_validation_error(): void
    {
        $s = $this->announcedWorld();
        $subject = $this->failedSubjects($s['fail1'])[0];
        $this->file($s['fail1'], [])->assertStatus(422);
        $this->file($s['fail1'], [999999])->assertStatus(422);
        $this->file($s['fail1'], [$subject], 'FINAL')->assertStatus(422);
        $this->file($s['fail1'], [$subject], 'FIRST', null, null)->assertStatus(422); // grounds are required
        $this->assertSame(0, Appeal::withoutGlobalScopes()->count());
    }

    /** M-17: a SPECIAL / SUPPLEMENTARY round of the same enrollment, built from its FIRST rows, with its own release in the given state. */
    private function lateRound(\App\Models\StudentEnrollment $e, string $round, string $state, ?Carbon $deadline = null): ResultRelease
    {
        $first = ResultRelease::withoutGlobalScopes()->where('branch_id', $this->branchA->id)->where('round', 'FIRST')->firstOrFail();
        foreach (\App\Models\Results\SubjectResult::withoutGlobalScopes()->where('enrollment_id', $e->id)->where('round', 'FIRST')->get() as $row) {
            $copy = $row->replicate();
            $copy->round = $round;
            $copy->save();
        }
        $attrs = $first->only(['appeal_max_subjects_snapshot', 'appeal_days_snapshot', 'rule_set_version_id']);

        return ResultRelease::withoutGlobalScopes()->create(array_merge(array_filter($attrs, fn ($v) => $v !== null), [
            'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId, 'round' => $round, 'state' => $state,
            'announced_at' => $state === 'ANNOUNCED' ? now() : null,
            'appeal_deadline_at' => $state === 'ANNOUNCED' ? ($deadline ?? now()->addDays(3)) : null,
        ]));
    }

    public static function lateRounds(): array
    {
        return [['SPECIAL'], ['SUPPLEMENTARY']];
    }

    /** @dataProvider lateRounds */
    public function test_special_and_supplementary_rounds_can_be_appealed(string $round): void
    {
        $s = $this->announcedWorld();
        $this->lateRound($s['fail1'], $round, 'ANNOUNCED');
        $subject = $this->failedSubjects($s['fail1'], $round)[0];

        $r = $this->file($s['fail1'], [$subject], $round)->assertStatus(201);

        $this->assertSame($round, $this->appealRow((int) $r->json('data.id'))->round);
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'APPEAL_FILED')->count());
        $this->file($s['fail1'], [$subject], $round)->assertStatus(422)->assertJsonPath('code', 'appeal_exists');
    }

    /** @dataProvider lateRounds */
    public function test_special_and_supplementary_rounds_obey_the_gate_and_their_own_deadline(string $round): void
    {
        $s = $this->announcedWorld();
        $release = $this->lateRound($s['fail1'], $round, 'CENTRAL_APPROVED');
        $subject = $this->failedSubjects($s['fail1'], $round)[0];

        $this->file($s['fail1'], [$subject], $round)->assertStatus(422)->assertJsonPath('code', 'gate_denied');

        $release->forceFill(['state' => 'ANNOUNCED', 'announced_at' => now(), 'appeal_deadline_at' => now()->addDay()])->save();
        Carbon::setTestNow($release->appeal_deadline_at->copy()->addSecond());
        $this->file($s['fail1'], [$subject], $round)->assertStatus(422)->assertJsonPath('code', 'deadline_passed');
        $this->assertSame(0, Appeal::withoutGlobalScopes()->count());
    }

    public function test_one_open_appeal_per_enrollment_and_round(): void
    {
        $s = $this->announcedWorld();
        $failed = $this->failedSubjects($s['failAll']);

        $this->file($s['failAll'], [$failed[0]])->assertStatus(201);
        $this->file($s['failAll'], [$failed[1]])->assertStatus(422)->assertJsonPath('code', 'appeal_exists');
        $this->assertSame(1, Appeal::withoutGlobalScopes()->count());

        // another student is unaffected
        $this->file($s['fail1'], [$this->failedSubjects($s['fail1'])[0]])->assertStatus(201);

        // the unique key itself backs the rule
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        DB::table('appeals')->where('enrollment_id', $s['fail1']->id)->update(['open_key' => $s['failAll']->id * 10 + 1]);
    }

    public function test_numbers_are_sequential_and_unique(): void
    {
        $s = $this->announcedWorld();
        $year = now()->format('Y');
        $a = $this->file($s['fail1'], [$this->failedSubjects($s['fail1'])[0]])->assertStatus(201)->json('data.appeal_number');
        $b = $this->file($s['failAll'], [$this->failedSubjects($s['failAll'])[0]])->assertStatus(201)->json('data.appeal_number');

        $this->assertSame("AP-{$year}-000001", $a);
        $this->assertSame("AP-{$year}-000002", $b);
        $this->assertSame(2, DB::table('appeals')->distinct()->count('appeal_number'));
    }

    public function test_a_year_with_other_limits_is_judged_by_its_own_policy(): void
    {
        $this->publishBothYears();
        $this->openResultsModule();
        $s = $this->firstRound($this->branchA, ['failAll' => $this->failEverything()], $this->yearBId);
        $release = $this->announce($this->branchA, $this->yearBId);
        $failed = $this->failedSubjects($s['failAll']);

        $this->assertSame(2, (int) $release->appeal_max_subjects_snapshot);
        $this->assertSame(5, (int) $release->appeal_days_snapshot);
        $this->file($s['failAll'], array_slice($failed, 0, 3))->assertStatus(422)->assertJsonPath('code', 'limit_exceeded');
        $this->file($s['failAll'], array_slice($failed, 0, 2))->assertStatus(201);
    }

    public function test_failed_only_off_lets_a_passed_subject_be_appealed(): void
    {
        $this->publishRulesFor($this->yearId, $this->policyA());
        $year = $this->yearWithPolicy('2034-2035', function (array $raw): array {
            $raw['policy']['appeals'] = ['max_subjects' => 3, 'deadline_days' => 3, 'failed_only' => false, 'day_counting' => 'ANNOUNCEMENT_IS_DAY_1'];

            return $raw;
        });
        $this->openResultsModule();
        $s = $this->firstRound($this->branchA, ['fail1' => 'fail1'], $year);
        $this->announce($this->branchA, $year);
        $passed = $this->passedSubjects($s['fail1']);

        $this->file($s['fail1'], [$passed[0]])->assertStatus(201);
    }

    public function test_a_closed_year_refuses_filing(): void
    {
        $s = $this->announcedWorld();
        DB::table('academic_years')->where('id', $this->yearId)->update(['lifecycle' => 'CLOSED']);

        $this->file($s['fail1'], [$this->failedSubjects($s['fail1'])[0]])->assertStatus(422)->assertJsonPath('code', 'year_closed');
    }
}
