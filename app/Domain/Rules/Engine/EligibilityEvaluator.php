<?php

namespace App\Domain\Rules\Engine;

use App\Domain\Rules\Result\Reason;
use App\Domain\Rules\Snapshot\YearPolicy;

/**
 * Year decision of one level from the subject verdicts and the year policy.
 * Returns [outcome, eligibleForNextStep, reason]. The engine is the only place that decides this.
 */
final class EligibilityEvaluator
{
    /** @return array{0: string, 1: bool, 2: Reason} */
    public static function decide(
        YearPolicy $policy,
        string $round,
        bool $incomplete,
        bool $passedAll,
        int $failed,
        int $excused,
        int $unexcused,
        bool $blocksSecondRound,
    ): array {
        if ($incomplete) {
            return ['INCOMPLETE', false, Reason::INCOMPLETE_SUBJECTS];
        }

        if ($round === 'FIRST') {
            if ($passedAll) {
                return ['PASSED', false, Reason::ALL_PASSED];
            }
            if ($blocksSecondRound) {
                return ['NOT_ELIGIBLE_ABSENCE', false, Reason::ABSENCE_LIMIT_REACHED];
            }
            if ($excused > 0) {
                return $policy->excusedAbsenceTreatment === 'SPECIAL_EXAM'
                    ? ['SPECIAL_EXAM_ELIGIBLE', true, Reason::EXCUSED_TO_SPECIAL_EXAM]
                    : ['SECOND_ROUND_ELIGIBLE', true, Reason::EXCUSED_TO_SECOND_ROUND];
            }
            if (! $policy->secondRoundEnabled) {
                return ['REPEAT_YEAR', false, Reason::FAILED_SUBJECTS_EXCEED_LIMIT];
            }
            if ($policy->maxFailedSubjects !== null && $failed > $policy->maxFailedSubjects) {
                return ['REPEAT_YEAR', false, Reason::FAILED_SUBJECTS_EXCEED_LIMIT];
            }

            return ['SECOND_ROUND_ELIGIBLE', true, Reason::FAILED_SUBJECTS_ELIGIBLE];
        }

        if ($passedAll) {
            return ['PASSED', false, Reason::ALL_PASSED];
        }
        $hasFailure = ($failed + $excused) > 0;
        if ($policy->failOutcome === 'REPEAT_YEAR_IF_UNEXCUSED_ABSENT_AND_FAIL') {
            if ($unexcused > 0 && $hasFailure) {
                return ['REPEAT_YEAR', false, Reason::SECOND_ROUND_FAIL_REPEAT_YEAR];
            }

            return ['INCOMPLETE', false, Reason::SECOND_ROUND_FAIL_OUTCOME_UNDEFINED];
        }

        return ['REPEAT_YEAR', false, Reason::SECOND_ROUND_FAIL_REPEAT_YEAR];
    }
}
