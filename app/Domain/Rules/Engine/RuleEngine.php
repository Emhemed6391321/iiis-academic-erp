<?php

namespace App\Domain\Rules\Engine;

use App\Domain\Rules\Input\EvaluationContext;
use App\Domain\Rules\Input\StudentMarks;
use App\Domain\Rules\Input\SubjectMarks;
use App\Domain\Rules\Result\LevelResult;
use App\Domain\Rules\Result\Reason;
use App\Domain\Rules\Result\SubjectResult;
use App\Domain\Rules\Result\Trace;
use App\Domain\Rules\Snapshot\RuleSetSnapshot;
use App\Domain\Rules\Support\Rounding;

/**
 * The pure rules engine (Constitution II, V). No database, no framework, no clock: the same snapshot and marks
 * always produce the same bytes. Never throws on student input; problems come back as INCOMPLETE with reasons.
 */
final class RuleEngine
{
    public function evaluate(RuleSetSnapshot $rules, StudentMarks $marks, EvaluationContext $ctx): LevelResult
    {
        $policy = $rules->policy;
        $evaluator = new SubjectEvaluator();
        $level = new Trace();

        $subjects = [];
        $ruleIds = [];
        foreach ($rules->subjectRules($ctx->levelOrder, $ctx->enrollmentType) as $rule) {
            $ruleIds[$rule->subjectId] = true;
            $subjects[] = $evaluator->evaluate($rule, $marks->subjects[$rule->subjectId] ?? null, $ctx, $policy);
        }

        $extra = array_diff_key($marks->subjects, $ruleIds);
        ksort($extra);
        foreach (array_keys($extra) as $subjectId) {
            $subjects[] = self::orphan((int) $subjectId);
        }

        return $this->level($rules, $ctx, $subjects, $level);
    }

    public function evaluateSubject(RuleSetSnapshot $rules, SubjectMarks $marks, EvaluationContext $ctx): SubjectResult
    {
        $rule = $rules->rule($ctx->levelOrder, $marks->subjectId, $ctx->enrollmentType);
        if ($rule === null) {
            return self::orphan($marks->subjectId);
        }

        return (new SubjectEvaluator())->evaluate($rule, $marks, $ctx, $rules->policy);
    }

    /** @param SubjectResult[] $subjects */
    private function level(RuleSetSnapshot $rules, EvaluationContext $ctx, array $subjects, Trace $trace): LevelResult
    {
        $policy = $rules->policy;
        $totalMark = 0;
        $totalMax = 0;
        $incomplete = false;
        $passedAll = true;
        $failed = 0;
        $excused = 0;
        $unexcused = 0;
        $failedKeys = [];
        $warnings = [];

        foreach ($subjects as $s) {
            if ($s->status === SubjectResult::EXEMPT) {
                continue;
            }
            if ($s->status === SubjectResult::INCOMPLETE) {
                $incomplete = true;
                $passedAll = false;
                $failedKeys[] = $s->subjectKey;

                continue;
            }
            $totalMark += $s->mark ?? 0;
            $totalMax += $s->max;
            if ($s->status !== SubjectResult::PASS) {
                $passedAll = false;
                $failedKeys[] = $s->subjectKey;
            }
            if (in_array(Reason::EXAM_SPLIT_UNKNOWN->value, $s->reasonCodes, true) && ! in_array('EXAM_SPLIT_UNKNOWN', $warnings, true)) {
                $warnings[] = 'EXAM_SPLIT_UNKNOWN';
            }
            if ($s->status === SubjectResult::FAIL || $s->status === SubjectResult::CHEATING) {
                $failed++;
            }
            if ($s->status === SubjectResult::ABSENT) {
                if (in_array(Reason::ABSENT_UNEXCUSED->value, $s->reasonCodes, true)) {
                    $unexcused++;
                    $failed++;
                } else {
                    $excused++;
                }
            }
        }

        $percentBp = $incomplete || $totalMax <= 0 ? null : Rounding::basisPoints($totalMark, $totalMax);
        $band = $incomplete ? null : BandResolver::resolve($policy, $totalMark, $totalMax);

        $limit = array_key_exists($ctx->enrollmentType, $policy->absenceLimitByType) ? $policy->absenceLimitByType[$ctx->enrollmentType] : null;
        $blocks = $limit !== null && ($ctx->unexcusedAbsenceDays ?? $unexcused) > $limit;
        $absence = ['unexcused' => $unexcused, 'excused' => $excused, 'blocking_count' => $ctx->unexcusedAbsenceDays ?? $unexcused, 'limit' => $limit, 'blocks_second_round' => $blocks];

        [$outcome, $eligible, $reason] = EligibilityEvaluator::decide(
            $policy, $ctx->round, $incomplete, $passedAll, $failed, $excused, $unexcused, $blocks,
        );

        $trace->add('LEVEL_TOTAL', null, ['total_mark' => $totalMark, 'total_max' => $totalMax], 'مجموع المستوى من المقررات المحتسبة.');
        $trace->add('OUTCOME', null, ['outcome' => $outcome, 'reason' => $reason->value], 'القرار السنوي للمستوى.');

        return new LevelResult(
            ruleSetVersionId: $rules->versionId,
            contentHash: $rules->contentHash,
            level: $ctx->levelOrder,
            enrollmentType: $ctx->enrollmentType,
            round: $ctx->round,
            subjects: $subjects,
            totalMark: $totalMark,
            totalMax: $totalMax,
            percentBp: $percentBp,
            gradeBand: $band,
            passedAllSubjects: $passedAll,
            failedSubjectKeys: $failedKeys,
            absence: $absence,
            secondRoundEligible: $eligible,
            secondRoundReason: $reason->value,
            outcome: $outcome,
            warnings: $warnings,
            trace: $trace->steps(),
        );
    }

    /** A subject with marks but no rule for this level, or a rule requested for a subject that is not in the marks. */
    private static function orphan(int $subjectId): SubjectResult
    {
        $trace = new Trace();
        $trace->add('RULE_MISSING', $subjectId, [], 'لا توجد قاعدة لهذا المقرر في هذا المستوى وصفة القيد.');

        return new SubjectResult(
            subjectKey: $subjectId, officialCode: null, name: '', max: 0, min: 0, mark: null, coursework: null, exam: null,
            examMinEffective: null, exempt: false, raised: false, raiseDetail: null,
            status: SubjectResult::INCOMPLETE, reasonCodes: [Reason::RULE_MISSING->value], trace: $trace->steps(),
        );
    }
}
