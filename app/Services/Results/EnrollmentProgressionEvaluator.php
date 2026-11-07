<?php

namespace App\Services\Results;

use App\Domain\Rules\Result\LevelResult;
use App\Domain\Rules\Snapshot\YearPolicy;
use App\Models\Results\EnrollmentResult;
use App\Services\Results\Dto\EnrollmentFacts;
use App\Services\Results\Dto\YearOutcome;

/**
 * Pure mapper from the rule engine's year verdict (LevelResult) to the stored enrollment outcome (INTEGRATION 4.3).
 * It never re-derives pass/fail, absence blocking or round eligibility: those are the engine's alone, so contradictory
 * facts (absence days, previous results) cannot change the mapping. What it adds is history the database-free engine
 * cannot know: the count of consecutive failed years and the SUGGESTION of an exceptional year or an Intisab conversion
 * from repeat.* (never applied automatically). No database, no clock.
 */
final class EnrollmentProgressionEvaluator
{
    public const SUGGEST_INTISAB_CONVERSION = 'INTISAB_CONVERSION';
    public const SUGGEST_EXCEPTIONAL_YEAR = 'EXCEPTIONAL_YEAR';

    /** Last study level: a pass there is a graduation, not a promotion. */
    public const LAST_LEVEL_ORDER = 3;

    /** engine outcome => stored outcome; INCOMPLETE is deliberately absent (not stored). */
    private const MAP = [
        'SECOND_ROUND_ELIGIBLE' => EnrollmentResult::OUTCOME_SECOND_ROUND,
        'SPECIAL_EXAM_ELIGIBLE' => EnrollmentResult::OUTCOME_SPECIAL_EXAM,
        'NOT_ELIGIBLE_ABSENCE' => EnrollmentResult::OUTCOME_REPEAT,
        'REPEAT_YEAR' => EnrollmentResult::OUTCOME_REPEAT,
    ];

    /** Outcomes of earlier years that count as a failed year. */
    private const FAILED_YEAR = [EnrollmentResult::OUTCOME_REPEAT, EnrollmentResult::OUTCOME_FAILED];

    /** @return YearOutcome|null null when the engine could not decide (INCOMPLETE): nothing is stored */
    public function evaluate(LevelResult $level, EnrollmentFacts $facts, YearPolicy $policy): ?YearOutcome
    {
        $outcome = $this->map($level->outcome, $facts->levelOrder);
        if ($outcome === null) {
            return null;
        }

        $reader = new YearPolicyReader($policy);
        $consecutive = $this->runIncludingThisYear($outcome, $facts->previousResults);

        return new YearOutcome(
            outcome: $outcome,
            reasons: [$level->secondRoundReason],
            roundAssignments: $this->assignments($outcome, $level),
            consecutiveFails: $consecutive,
            suggestions: $this->suggestions($outcome, $consecutive, $facts, $reader),
        );
    }

    private function map(string $engineOutcome, int $levelOrder): ?string
    {
        if ($engineOutcome === 'PASSED') {
            return $levelOrder >= self::LAST_LEVEL_ORDER ? EnrollmentResult::OUTCOME_GRADUATED : EnrollmentResult::OUTCOME_PROMOTED;
        }

        return self::MAP[$engineOutcome] ?? null;
    }

    /**
     * Failed years in a row ending with this one: a fail extends the earlier run, a pass ends it, and a pending round
     * (second round / special exam) leaves the earlier run as it is until the round decides.
     *
     * @param  array<int, array{academic_year_id: int, round: string, outcome: string}>  $previous
     */
    private function runIncludingThisYear(string $outcome, array $previous): int
    {
        if (in_array($outcome, [EnrollmentResult::OUTCOME_PROMOTED, EnrollmentResult::OUTCOME_GRADUATED], true)) {
            return 0;
        }

        return $this->consecutiveFails($previous) + (in_array($outcome, self::FAILED_YEAR, true) ? 1 : 0);
    }

    /**
     * Trailing run of failed years in the earlier FINAL results (oldest first).
     *
     * @param  array<int, array{academic_year_id: int, round: string, outcome: string}>  $previous
     */
    public function consecutiveFails(array $previous): int
    {
        $count = 0;
        foreach (array_reverse(array_values($previous)) as $row) {
            if (! in_array($row['outcome'], self::FAILED_YEAR, true)) {
                break;
            }
            $count++;
        }

        return $count;
    }

    /** @return array<int, array{round: string, reason: string}> proposals only; the round-assignment service stores them */
    private function assignments(string $outcome, LevelResult $level): array
    {
        $excused = in_array($level->secondRoundReason, ['EXCUSED_TO_SECOND_ROUND', 'EXCUSED_TO_SPECIAL_EXAM'], true);
        $reason = $excused ? 'EXCUSED_ABSENCE' : 'FAILED';

        return match ($outcome) {
            EnrollmentResult::OUTCOME_SECOND_ROUND => [['round' => EnrollmentResult::ROUND_SECOND, 'reason' => $reason]],
            EnrollmentResult::OUTCOME_SPECIAL_EXAM => [['round' => EnrollmentResult::ROUND_SPECIAL, 'reason' => $reason]],
            default => [],
        };
    }

    /** @return string[] */
    private function suggestions(string $outcome, int $consecutive, EnrollmentFacts $facts, YearPolicyReader $policy): array
    {
        if ($outcome !== EnrollmentResult::OUTCOME_REPEAT) {
            return [];
        }
        $exceptional = $policy->exceptionalYear();
        $convertible = $facts->enrollmentType !== 'INTISAB';

        // failing the exceptional year itself: the year's "then" action applies (Q-005a, default CONVERT_TO_INTISAB)
        if ($facts->isExceptionalYear) {
            return $exceptional['then'] === 'CONVERT_TO_INTISAB' && $convertible ? [self::SUGGEST_INTISAB_CONVERSION] : [];
        }

        $max = $policy->maxConsecutiveFails($facts->enrollmentType);
        if ($max === null || $consecutive < $max) {
            return [];
        }

        if ($exceptional['enabled'] && $exceptional['count'] >= 1) {
            return [self::SUGGEST_EXCEPTIONAL_YEAR];
        }

        return $convertible ? [self::SUGGEST_INTISAB_CONVERSION] : [];
    }
}
