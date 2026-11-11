<?php

namespace Tests\Feature\Results;

use App\Models\Marks\Mark;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\SubjectResult;
use App\Services\Results\ResultComputationService;
use App\Services\Results\RoundAssignmentService;
use Illuminate\Support\Str;
use Tests\Feature\Marks\BuildsSheets;
use Tests\Unit\Rules\RuleFixtures;

/**
 * Owner decision 2026-11-12: a subject sat in the second round because of an excused absence in round one is not capped by the
 * second-round rules; it counts in full, as a first-round sitting. A subject failed in round one stays capped.
 */
class ExcusedAbsenceSecondRoundTest extends ResultsTestCase
{
    use BuildsRounds;
    use BuildsSheets;

    /** Year A policy (excused absence -> second round) plus strict second-round criteria on 1101 and 1102 (cap 50, pass 72, exam min 45). */
    private function strictPolicy(): callable
    {
        $base = $this->policyA();

        return function (array $raw) use ($base): array {
            $raw = $base($raw);
            foreach ([1101, 1102] as $code) {
                $raw = RuleFixtures::setRule($raw, $code, 'REGULAR', 'second_round_max_exam', 50);
                $raw = RuleFixtures::setRule($raw, $code, 'REGULAR', 'second_round_min_mark', 72);
                $raw = RuleFixtures::setRule($raw, $code, 'REGULAR', 'second_round_exam_min', 45);
            }

            return $raw;
        };
    }

    /** 1101 excused-absent in the exam, 1102 failed (exam), everything else passed. */
    private function mixed(): callable
    {
        return function (int $code, string $field, float $cap) {
            if ($field === 'exam' && $code === 1101) {
                return 'ABSENT_EXCUSED';
            }
            if ($field === 'exam' && $code === 1102) {
                return round($cap * 0.2, 2);
            }

            return round($cap * 0.8, 2);
        };
    }

    /** @return array<string, \App\Models\StudentEnrollment> */
    private function setUpRound(): array
    {
        $this->publishRulesFor($this->yearId, $this->strictPolicy());
        $e = $this->firstRound($this->branchA, ['mixed' => $this->mixed(), 'failed' => 'fail1']);
        $this->confirmAll($this->branchA);

        return $e;
    }

    private function sub(int $enrollmentId, int $code, string $round = 'SECOND'): SubjectResult
    {
        return SubjectResult::withoutGlobalScopes()->where('enrollment_id', $enrollmentId)->where('round', $round)
            ->where('subject_id', $this->subjectByCode($code))->firstOrFail();
    }

    public function test_the_shared_decision_names_only_the_excused_subject(): void
    {
        $e = $this->setUpRound();

        $this->assertSame([$e['mixed']->id => [$this->subjectByCode(1101)]], app(RoundAssignmentService::class)->excusedResitSubjects([$e['mixed']->id, $e['failed']->id]));
    }

    public function test_the_excused_subject_counts_in_full_and_the_failed_one_stays_capped(): void
    {
        $e = $this->setUpRound();
        $service = app(ResultComputationService::class);
        // the same exam mark (50 of 56) in both subjects: coursework 19.2 -> total 69.2 = 69
        $this->roundMark($this->branchA, $e['mixed'], 1101, 50.0);
        $this->roundMark($this->branchA, $e['mixed'], 1102, 50.0);
        $this->roundMark($this->branchA, $e['failed'], 1101, 50.0);

        $this->assertInstanceOf(EnrollmentResult::class, $service->computeForEnrollment($e['mixed']->id, 'SECOND'));
        $this->assertInstanceOf(EnrollmentResult::class, $service->computeForEnrollment($e['failed']->id, 'SECOND'));

        $excused = $this->sub($e['mixed']->id, 1101);
        $this->assertSame('PASS', $excused->outcome, 'the first-round minimum applies, not the second-round 72');
        $this->assertTrue($excused->detail['second_round_uncapped']);
        $this->assertSame('EXCUSED_ABSENCE', $excused->detail['second_round_uncapped_reason']);

        $failed = $this->sub($e['mixed']->id, 1102);
        $this->assertSame('FAIL', $failed->outcome, 'a subject failed in round one stays capped');
        $this->assertArrayNotHasKey('second_round_uncapped', $failed->detail);

        $other = $this->sub($e['failed']->id, 1101);
        $this->assertSame('FAIL', $other->outcome, 'a failed student is unchanged');
        $this->assertArrayNotHasKey('second_round_uncapped', $other->detail);
    }

    public function test_the_excused_subject_still_fails_below_the_first_round_minimum(): void
    {
        $e = $this->setUpRound();
        $this->roundMark($this->branchA, $e['mixed'], 1101, 1.0);
        $this->roundMark($this->branchA, $e['mixed'], 1102, 50.0);

        app(ResultComputationService::class)->computeForEnrollment($e['mixed']->id, 'SECOND');

        $this->assertSame('FAIL', $this->sub($e['mixed']->id, 1101)->outcome);
        $this->assertTrue($this->sub($e['mixed']->id, 1101)->detail['second_round_uncapped']);
    }

    public function test_the_cell_cap_follows_the_reason_and_the_writer_enforces_it(): void
    {
        $e = $this->setUpRound();
        $this->openMarksModule();
        $this->openPeriod('SECOND_ROUND', $this->yearId);
        $user = $this->branchUser('branch_manager');

        $s1101 = $this->sheetFor($user, $this->sheetPayload('SECOND_ROUND', 1, 1101, ['round' => 'SECOND']));
        $s1102 = $this->sheetFor($user, $this->sheetPayload('SECOND_ROUND', 1, 1102, ['round' => 'SECOND']));
        $cell = fn ($sheet, $enrollment) => Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->where('enrollment_id', $enrollment->id)->firstOrFail();

        $this->assertEquals($this->examMax(1101, $this->yearId), (float) $cell($s1101, $e['mixed'])->max_value, 'excused: the first-round exam cap');
        $this->assertEquals(50.0, (float) $cell($s1101, $e['failed'])->max_value, 'failed: the second-round cap');
        $this->assertEquals(50.0, (float) $cell($s1102, $e['mixed'])->max_value, 'failed in another subject: the second-round cap');

        $write = fn ($sheet, $mark, $value) => $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", ['batch_uuid' => (string) Str::uuid(), 'cells' => [
            ['mark_id' => $mark->id, 'value' => $value, 'expected_version' => $mark->version],
        ]]);
        $write($s1101, $cell($s1101, $e['mixed']), 55)->assertOk();
        $this->assertGreaterThanOrEqual(400, $write($s1101, $cell($s1101, $e['failed']), 55)->status());
        $this->assertNull($cell($s1101, $e['failed'])->raw_value, 'the capped cell refused the mark');
        $this->assertEquals(55.0, (float) $cell($s1101, $e['mixed'])->raw_value);
    }

    public function test_the_special_exam_route_is_unchanged(): void
    {
        $this->publishRulesFor($this->yearBId, $this->policyB());
        $e = $this->firstRound($this->branchA, ['x' => 'absent_excused'], $this->yearBId)['x'];
        $this->confirmAll($this->branchA, $this->yearBId);

        $this->assertSame('SPECIAL', $this->assignment($e, 'SPECIAL')->round);
        $this->assertSame([], app(RoundAssignmentService::class)->excusedResitSubjects([$e->id]), 'only SECOND-round assignments count');
    }

    public function test_the_special_exam_cell_takes_the_first_round_cap(): void
    {
        $base = $this->policyB();
        $this->publishRulesFor($this->yearBId, fn (array $raw): array => RuleFixtures::setRule($base($raw), 1101, 'REGULAR', 'second_round_max_exam', 50));
        $e = $this->firstRound($this->branchA, ['x' => 'absent_excused'], $this->yearBId)['x'];
        $this->confirmAll($this->branchA, $this->yearBId);
        $this->openMarksModule();
        $this->openPeriod('SECOND_ROUND', $this->yearBId);

        $sheet = $this->sheetFor($this->branchUser('branch_manager'), $this->sheetPayload('SECOND_ROUND', 1, 1101, ['round' => 'SPECIAL', 'academic_year_id' => $this->yearBId]));

        $cell = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->where('enrollment_id', $e->id)->firstOrFail();
        $this->assertEquals($this->examMax(1101, $this->yearBId), (float) $cell->max_value);
    }
}
