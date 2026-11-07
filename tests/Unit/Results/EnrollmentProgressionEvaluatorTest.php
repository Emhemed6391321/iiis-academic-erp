<?php

namespace Tests\Unit\Results;

use App\Domain\Rules\Result\LevelResult;
use App\Domain\Rules\Snapshot\YearPolicy;
use App\Services\Results\Dto\AbsenceFacts;
use App\Services\Results\Dto\EnrollmentFacts;
use App\Services\Results\EnrollmentProgressionEvaluator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Rules\RuleFixtures;

/**
 * T025: the pure mapper LevelResult + EnrollmentFacts + YearPolicy -> stored outcome. DB-free; two years' policies.
 * The evaluator never decides pass/fail, absence or eligibility itself: only the engine's outcome picks the mapping.
 */
final class EnrollmentProgressionEvaluatorTest extends TestCase
{
    private function policy(?callable $mutate = null): YearPolicy
    {
        $raw = RuleFixtures::raw('rulesets/y2018_plus.json')['policy'];

        return YearPolicy::fromArray($mutate ? $mutate($raw) : $raw);
    }

    private function level(string $engineOutcome, int $level = 1, string $type = 'REGULAR', string $reason = 'ALL_PASSED', bool $passedAll = true): LevelResult
    {
        return new LevelResult(
            ruleSetVersionId: 1, contentHash: str_repeat('a', 64), level: $level, enrollmentType: $type, round: 'FIRST',
            subjects: [], totalMark: 0, totalMax: 0, percentBp: null, gradeBand: null, passedAllSubjects: $passedAll, failedSubjectKeys: [],
            absence: ['unexcused' => 0, 'excused' => 0, 'limit' => null, 'blocks_second_round' => false],
            secondRoundEligible: false, secondRoundReason: $reason, outcome: $engineOutcome, warnings: [], trace: [],
        );
    }

    /** @param  array<int, array{academic_year_id: int, round: string, outcome: string}>  $previous */
    private function facts(int $level = 1, string $type = 'REGULAR', array $previous = [], bool $exceptional = false, ?AbsenceFacts $absence = null): EnrollmentFacts
    {
        return new EnrollmentFacts(enrollmentId: 1, levelOrder: $level, enrollmentType: $type, annualStatus: 'ENROLLED',
            isExceptionalYear: $exceptional, previousResults: $previous, absence: $absence ?? new AbsenceFacts);
    }

    private function prev(string ...$outcomes): array
    {
        $rows = [];
        foreach ($outcomes as $i => $outcome) {
            $rows[] = ['academic_year_id' => $i + 1, 'round' => 'FINAL', 'outcome' => $outcome];
        }

        return $rows;
    }

    /** @return array<string, array{string, int, ?string}> */
    public static function mappings(): array
    {
        return [
            'passed level 1' => ['PASSED', 1, 'PROMOTED'],
            'passed level 2' => ['PASSED', 2, 'PROMOTED'],
            'passed level 3 graduates' => ['PASSED', 3, 'GRADUATED'],
            'second round eligible' => ['SECOND_ROUND_ELIGIBLE', 1, 'SECOND_ROUND'],
            'special exam eligible' => ['SPECIAL_EXAM_ELIGIBLE', 2, 'SPECIAL_EXAM'],
            'absence blocks -> repeat' => ['NOT_ELIGIBLE_ABSENCE', 1, 'REPEAT'],
            'repeat year' => ['REPEAT_YEAR', 3, 'REPEAT'],
            'incomplete is not stored' => ['INCOMPLETE', 1, null],
        ];
    }

    #[DataProvider('mappings')]
    public function test_the_engine_outcome_maps_to_the_stored_outcome(string $engine, int $levelOrder, ?string $expected): void
    {
        $result = (new EnrollmentProgressionEvaluator)->evaluate($this->level($engine, $levelOrder), $this->facts($levelOrder), $this->policy());

        $expected === null ? $this->assertNull($result) : $this->assertSame($expected, $result->outcome);
    }

    public function test_the_mapping_is_identical_under_the_policy_of_either_year(): void
    {
        $yearB = fn (array $p): array => array_replace_recursive($p, ['second_round' => ['absence_limit_by_type' => ['REGULAR' => 3, 'INTISAB' => 3], 'excused_absence_treatment' => 'SPECIAL_EXAM']]);
        $evaluator = new EnrollmentProgressionEvaluator;

        foreach (self::mappings() as [$engine, $levelOrder, $expected]) {
            $a = $evaluator->evaluate($this->level($engine, $levelOrder), $this->facts($levelOrder), $this->policy());
            $b = $evaluator->evaluate($this->level($engine, $levelOrder), $this->facts($levelOrder), $this->policy($yearB));
            $this->assertSame($a?->outcome, $b?->outcome, $engine);
        }
    }

    public function test_it_never_reads_absence_or_pass_fail_itself(): void
    {
        $evaluator = new EnrollmentProgressionEvaluator;
        // contradictory facts: 40 unexcused days, a passedAllSubjects flag that disagrees with the verdict, a failed history
        $facts = $this->facts(1, 'REGULAR', $this->prev('REPEAT', 'REPEAT'), false, new AbsenceFacts(unexcusedDays: 40, excusedDays: 9));

        $passed = $evaluator->evaluate($this->level('PASSED', 1, 'REGULAR', 'ALL_PASSED', false), $facts, $this->policy());
        $this->assertSame('PROMOTED', $passed->outcome);

        $failed = $evaluator->evaluate($this->level('REPEAT_YEAR', 1, 'REGULAR', 'FAILED_SUBJECTS_EXCEED_LIMIT', true), $this->facts(), $this->policy());
        $this->assertSame('REPEAT', $failed->outcome);

        $second = $evaluator->evaluate($this->level('SECOND_ROUND_ELIGIBLE', 1, 'REGULAR', 'FAILED_SUBJECTS_ELIGIBLE'), $facts, $this->policy());
        $this->assertSame('SECOND_ROUND', $second->outcome, 'absence days in the facts do not turn eligibility into a block');
    }

    public function test_consecutive_fails_count_the_trailing_failed_years_plus_this_one(): void
    {
        $evaluator = new EnrollmentProgressionEvaluator;
        $repeat = $this->level('REPEAT_YEAR');

        $this->assertSame(1, $evaluator->evaluate($repeat, $this->facts(), $this->policy())->consecutiveFails);
        $this->assertSame(2, $evaluator->evaluate($repeat, $this->facts(1, 'REGULAR', $this->prev('PROMOTED', 'REPEAT')), $this->policy())->consecutiveFails);
        $this->assertSame(3, $evaluator->evaluate($repeat, $this->facts(1, 'REGULAR', $this->prev('REPEAT', 'FAILED')), $this->policy())->consecutiveFails);
        $this->assertSame(1, $evaluator->evaluate($repeat, $this->facts(1, 'REGULAR', $this->prev('REPEAT', 'PROMOTED')), $this->policy())->consecutiveFails, 'a pass in between resets the run');
        $this->assertSame(0, $evaluator->evaluate($this->level('PASSED'), $this->facts(1, 'REGULAR', $this->prev('REPEAT')), $this->policy())->consecutiveFails, 'a passed year ends the run');
        $this->assertSame(0, $evaluator->evaluate($this->level('SECOND_ROUND_ELIGIBLE'), $this->facts(), $this->policy())->consecutiveFails, 'a pending round is not a fail');
        $this->assertSame(1, $evaluator->evaluate($this->level('SECOND_ROUND_ELIGIBLE'), $this->facts(1, 'REGULAR', $this->prev('REPEAT')), $this->policy())->consecutiveFails, 'a pending round keeps the earlier run');
    }

    public function test_the_suggestion_comes_from_the_repeat_policy_of_the_year(): void
    {
        $evaluator = new EnrollmentProgressionEvaluator;
        $repeat = $this->level('REPEAT_YEAR');
        $limit2 = fn (array $p): array => array_replace_recursive($p, ['repeat' => ['max_consecutive_by_type' => ['REGULAR' => 2, 'INTISAB' => 2]]]);
        $noExceptional = fn (array $p): array => array_replace_recursive($limit2($p), ['repeat' => ['exceptional_year' => ['enabled' => false]]]);

        // the seeded policy has no consecutive limit: nothing is suggested, however long the history
        $this->assertSame([], $evaluator->evaluate($repeat, $this->facts(1, 'REGULAR', $this->prev('REPEAT', 'REPEAT')), $this->policy())->suggestions);

        $this->assertSame([], $evaluator->evaluate($repeat, $this->facts(), $this->policy($limit2))->suggestions, 'one fail is below the limit');
        $this->assertSame(['EXCEPTIONAL_YEAR'], $evaluator->evaluate($repeat, $this->facts(1, 'REGULAR', $this->prev('REPEAT')), $this->policy($limit2))->suggestions);
        $this->assertSame(['INTISAB_CONVERSION'], $evaluator->evaluate($repeat, $this->facts(1, 'REGULAR', $this->prev('REPEAT')), $this->policy($noExceptional))->suggestions, 'exceptional years switched off in that year');
        $this->assertSame([], $evaluator->evaluate($repeat, $this->facts(1, 'INTISAB', $this->prev('REPEAT')), $this->policy($noExceptional))->suggestions, 'an Intisab student cannot be converted to Intisab');
        $this->assertSame([], $evaluator->evaluate($this->level('PASSED'), $this->facts(1, 'REGULAR', $this->prev('REPEAT')), $this->policy($limit2))->suggestions, 'a pass suggests nothing');
    }

    public function test_failing_the_exceptional_year_applies_the_year_then_action(): void
    {
        $evaluator = new EnrollmentProgressionEvaluator;
        $repeat = $this->level('REPEAT_YEAR');

        $this->assertSame(['INTISAB_CONVERSION'], $evaluator->evaluate($repeat, $this->facts(1, 'REGULAR', $this->prev('REPEAT'), true), $this->policy())->suggestions);

        $otherThen = fn (array $p): array => array_replace_recursive($p, ['repeat' => ['exceptional_year' => ['then' => 'NONE']]]);
        $this->assertSame([], $evaluator->evaluate($repeat, $this->facts(1, 'REGULAR', $this->prev('REPEAT'), true), $this->policy($otherThen))->suggestions);
    }

    public function test_round_proposals_follow_the_engine_reason_not_the_policy(): void
    {
        $evaluator = new EnrollmentProgressionEvaluator;

        $failed = $evaluator->evaluate($this->level('SECOND_ROUND_ELIGIBLE', 1, 'REGULAR', 'FAILED_SUBJECTS_ELIGIBLE'), $this->facts(), $this->policy());
        $this->assertSame([['round' => 'SECOND', 'reason' => 'FAILED']], $failed->roundAssignments);

        $excused = $evaluator->evaluate($this->level('SECOND_ROUND_ELIGIBLE', 1, 'REGULAR', 'EXCUSED_TO_SECOND_ROUND'), $this->facts(), $this->policy());
        $this->assertSame([['round' => 'SECOND', 'reason' => 'EXCUSED_ABSENCE']], $excused->roundAssignments);

        $special = $evaluator->evaluate($this->level('SPECIAL_EXAM_ELIGIBLE', 1, 'REGULAR', 'EXCUSED_TO_SPECIAL_EXAM'), $this->facts(), $this->policy());
        $this->assertSame([['round' => 'SPECIAL', 'reason' => 'EXCUSED_ABSENCE']], $special->roundAssignments);

        $this->assertSame([], $evaluator->evaluate($this->level('PASSED'), $this->facts(), $this->policy())->roundAssignments);
    }
}
