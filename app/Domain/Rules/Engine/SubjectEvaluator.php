<?php

namespace App\Domain\Rules\Engine;

use App\Domain\Rules\Input\EvaluationContext;
use App\Domain\Rules\Input\SubjectMarks;
use App\Domain\Rules\Result\Reason;
use App\Domain\Rules\Result\SubjectResult;
use App\Domain\Rules\Result\Trace;
use App\Domain\Rules\Snapshot\SubjectRuleSnapshot;
use App\Domain\Rules\Snapshot\TermRule;
use App\Domain\Rules\Snapshot\YearPolicy;
use App\Domain\Rules\Support\Decimal;
use App\Domain\Rules\Support\Rounding;

/**
 * Evaluates one subject in the fixed order of contracts/rule-engine.md:
 * exemption, absence/cheating, term aggregation, total rounding, exam minimum, pass conditions, raise, verdict.
 * Every number comes from the rule and the policy; nothing academic is written here.
 */
final class SubjectEvaluator
{
    private const RAISE_TOTAL = 'SUBJECT_TOTAL';
    private const RAISE_EXAM = 'EXAM_MIN';
    private const RAISE_BOTH = 'SUBJECT_TOTAL_AND_EXAM_MIN';

    public function evaluate(SubjectRuleSnapshot $rule, ?SubjectMarks $marks, EvaluationContext $ctx, YearPolicy $policy): SubjectResult
    {
        $trace = new Trace();
        $key = $rule->subjectId;

        if ($marks === null) {
            $trace->add('MARK_MISSING', $key, [], 'لا توجد درجات لهذا المقرر.');

            return $this->result($rule, SubjectResult::INCOMPLETE, [Reason::MARK_MISSING], $trace);
        }

        if ($marks->exemptRequested) {
            if (! $rule->isExemptible) {
                $trace->add('EXEMPT_NOT_ALLOWED', $key, [], 'هذا المقرر لا يقبل الإعفاء؛ يُرصد بصورة عادية.');
                $extra = [Reason::EXEMPT_NOT_ALLOWED];
            } elseif ($policy->requireMedicalReport && ! $ctx->medicalReportAttached) {
                $trace->add('EXEMPT_REJECTED_NO_REPORT', $key, [], 'طُلب الإعفاء دون تقرير طبي؛ لا يُعفى المقرر.');
                $extra = [Reason::EXEMPT_REJECTED_NO_REPORT];
            } else {
                $trace->add('EXEMPT_APPLIED', $key, [], 'أُعفي المقرر وخرج من المجموع الكلي.');

                return $this->result($rule, SubjectResult::EXEMPT, [Reason::EXEMPT_APPLIED], $trace, exempt: true);
            }
        } else {
            $extra = [];
        }

        if ($marks->cheating) {
            $trace->add('CHEATING_ZERO', $key, [], 'حالة غش: تُرصد الدرجة صفراً.');

            return $this->result($rule, SubjectResult::CHEATING, [...$extra, Reason::CHEATING_ZERO], $trace, mark: 0);
        }
        if ($marks->absence === SubjectMarks::ABSENCE_UNEXCUSED) {
            $trace->add('ABSENT_UNEXCUSED', $key, [], 'غياب بلا عذر: تُرصد الدرجة صفراً.');

            return $this->result($rule, SubjectResult::ABSENT, [...$extra, Reason::ABSENT_UNEXCUSED], $trace, mark: 0);
        }
        if ($marks->absence === SubjectMarks::ABSENCE_EXCUSED) {
            $trace->add('ABSENT_EXCUSED', $key, [], 'غياب بعذر: تُرصد الدرجة صفراً ويُحدد المسار لاحقاً.');

            return $this->result($rule, SubjectResult::ABSENT, [...$extra, Reason::ABSENT_EXCUSED], $trace, mark: 0);
        }

        $aggregate = $this->aggregate($rule, $marks, $trace);
        if ($aggregate instanceof Reason) {
            return $this->result($rule, SubjectResult::INCOMPLETE, [...$extra, $aggregate], $trace);
        }
        [$total, $coursework, $exam] = $aggregate;

        $reasons = $extra;
        $rounded = Rounding::toWholeMarks($total, $policy->roundingMode);
        if ($rounded !== $total) {
            $trace->add('TOTAL_ROUNDED', $key, ['from' => $total, 'to' => $rounded, 'mode' => $policy->roundingMode], 'قُرّب المجموع إلى أقرب درجة كاملة.');
            $reasons[] = Reason::ROUNDED_HALF_UP;
            $total = $rounded;
        }

        // Second-round criteria apply only to a subject the student actually re-sat; an empty value keeps the first-round one.
        if ($marks->secondRoundUncapped) {
            $trace->add('SECOND_ROUND_UNCAPPED', $key, [], 'جلس الطالب هذا المقرر في الدور الثاني لغياب بعذر: يُحتسب كجلسة الدور الأول بلا سقف الدور الثاني.');
        }
        $minMark = $marks->secondRoundResit && $rule->secondRoundMinMark !== null ? $rule->secondRoundMinMark : $rule->minMark;
        $examMin = $marks->secondRoundResit && $rule->secondRoundExamMin !== null ? $rule->secondRoundExamMin : $this->examMinimum($rule, $trace);
        $examRequired = $rule->requireExamMin && $examMin !== null;
        $totalOk = ! $rule->requireTotalMin || $total >= $minMark;
        $examOk = ! $examRequired ? true : ($exam === null ? null : $exam >= $examMin);
        $pass = $totalOk && $examOk !== false;

        $raised = false;
        $raiseDetail = null;
        if (! $pass) {
            [$pass, $total, $exam, $raised, $raiseDetail] = $this->raise($rule, $ctx, $total, $exam, $examMin, $minMark, $totalOk, $examOk, $trace, $reasons, $marks->secondRoundUncapped);
            if ($raised) {
                $totalOk = true;
                $examOk = $examRequired ? true : null;
            }
        }

        $final = [$totalOk ? Reason::TOTAL_MIN_MET : Reason::TOTAL_MIN_NOT_MET];
        if ($examRequired) {
            if ($exam === null) {
                $trace->add('EXAM_SPLIT_UNKNOWN', $key, [], 'لم يُدخل توزيع الأعمال والامتحان؛ حد الامتحان لا يُحكم عليه، والحكم على المجموع.');
                $final[] = Reason::EXAM_SPLIT_UNKNOWN;
            } else {
                $final[] = $examOk ? Reason::EXAM_MIN_MET : Reason::EXAM_MIN_NOT_MET;
            }
        }
        $reasons = [...$final, ...$reasons];

        return $this->result(
            $rule,
            $pass ? SubjectResult::PASS : SubjectResult::FAIL,
            $reasons,
            $trace,
            mark: $total,
            coursework: $coursework,
            exam: $exam,
            examMinEffective: $examMin,
            raised: $raised,
            raiseDetail: $raiseDetail,
        );
    }

    /** @return array{0: int, 1: ?int, 2: ?int}|Reason  total, coursework, exam (hundredths) or the reason it cannot be computed */
    private function aggregate(SubjectRuleSnapshot $rule, SubjectMarks $marks, Trace $trace): array|Reason
    {
        $key = $rule->subjectId;
        if ($marks->totalOnly !== null) {
            $trace->add('TOTAL_ONLY', $key, ['total' => $marks->totalOnly], 'أُدخل مجموع المقرر دون توزيع الأعمال والامتحان.');
            $error = $this->overMax($rule, $marks->totalOnly, null, null);

            return $error ?? [$marks->totalOnly, null, null];
        }
        if ($marks->terms === []) {
            $trace->add('MARK_MISSING', $key, [], 'لا توجد درجات لهذا المقرر.');

            return Reason::MARK_MISSING;
        }

        $cwSum = null;
        $exSum = null;
        foreach ($marks->terms as $term) {
            $ruleTerm = null;
            foreach ($rule->terms as $candidate) {
                if ($candidate->key === $term->termKey) {
                    $ruleTerm = $candidate;
                }
            }
            if ($ruleTerm === null) {
                $trace->add('RULE_MISSING', $key, ['term' => $term->termKey], 'الفترة غير معرّفة في قاعدة المقرر.');

                return Reason::RULE_MISSING;
            }
            if ($term->coursework !== null) {
                if ($ruleTerm->maxCoursework !== null && $term->coursework > $ruleTerm->maxCoursework) {
                    $trace->add('MARK_EXCEEDS_MAX', $key, ['term' => $term->termKey, 'mark' => $term->coursework, 'max' => $ruleTerm->maxCoursework], 'درجة الأعمال تتجاوز كبرى الفترة.');

                    return Reason::MARK_EXCEEDS_MAX;
                }
                $cwSum = ($cwSum ?? 0) + $term->coursework;
            }
            if ($term->exam !== null) {
                if ($ruleTerm->maxExam !== null && $term->exam > $ruleTerm->maxExam) {
                    $trace->add('MARK_EXCEEDS_MAX', $key, ['term' => $term->termKey, 'mark' => $term->exam, 'max' => $ruleTerm->maxExam], 'درجة الامتحان تتجاوز كبرى الفترة.');

                    return Reason::MARK_EXCEEDS_MAX;
                }
                // the exam of a periodic assessment (grade 3) is year coursework: the exam minimum judges the final exam alone
                if ($ruleTerm->kind === TermRule::KIND_PERIOD) {
                    $cwSum = ($cwSum ?? 0) + $term->exam;
                } else {
                    $exSum = ($exSum ?? 0) + $term->exam;
                }
            }
        }

        if ($cwSum === null && $exSum === null) {
            $trace->add('MARK_MISSING', $key, [], 'لم تُدخل أي درجة للفترات.');

            return Reason::MARK_MISSING;
        }
        $total = ($cwSum ?? 0) + ($exSum ?? 0);
        $error = $this->overMax($rule, $total, $cwSum, $exSum);
        if ($error !== null) {
            $trace->add('MARK_EXCEEDS_MAX', $key, ['total' => $total], 'مجموع الدرجات يتجاوز كبرى المقرر.');

            return $error;
        }
        $trace->add('TERMS_AGGREGATED', $key, ['coursework' => $cwSum ?? 0, 'exam' => $exSum ?? 0, 'total' => $total], 'جُمعت الفترات (SUM_TERMS).');

        return [$total, $cwSum, $exSum];
    }

    private function overMax(SubjectRuleSnapshot $rule, int $total, ?int $coursework, ?int $exam): ?Reason
    {
        if ($coursework !== null && $coursework > $rule->maxCoursework) {
            return Reason::MARK_EXCEEDS_MAX;
        }
        if ($exam !== null && $exam > $rule->maxExam) {
            return Reason::MARK_EXCEEDS_MAX;
        }

        return $total > $rule->maxMark ? Reason::MARK_EXCEEDS_MAX : null;
    }

    /** Exam minimum in hundredths, or null when the rule has no exam minimum. */
    private function examMinimum(SubjectRuleSnapshot $rule, Trace $trace): ?int
    {
        if ($rule->examMinMode === 'ABSOLUTE') {
            return $rule->examMinValue;
        }
        if ($rule->examMinMode !== 'PERCENT' || $rule->examMinPercentBp === null) {
            return null;
        }

        $rounding = $rule->examMinRounding ?? 'NEAREST';
        $exact = Rounding::divide($rule->maxExam * $rule->examMinPercentBp, Decimal::BP_SCALE, 'HALF_UP');
        $value = Rounding::toWholeMarks($exact, $rounding);
        $trace->add('EXAM_MIN_COMPUTED', $rule->subjectId, [
            'basis' => $rule->maxExam, 'pct_bp' => $rule->examMinPercentBp, 'rounding' => $rounding, 'value' => $value,
        ], 'حُسب الحد الأدنى للامتحان من نسبة مجموع الامتحانات.');

        return $value;
    }

    /**
     * Raise (+N) for a failing subject. Applies only when every failing condition is inside raise_scope,
     * each deficit is at most N, and the round allows it. Returns [pass, total, exam, raised, raiseDetail].
     *
     * @param  Reason[]  $reasons  appended with RAISE_* codes (by reference)
     * @return array{0: bool, 1: int, 2: ?int, 3: bool, 4: ?array<string, mixed>}
     */
    private function raise(SubjectRuleSnapshot $rule, EvaluationContext $ctx, int $total, ?int $exam, ?int $examMin, int $minMark, bool $totalOk, ?bool $examOk, Trace $trace, array &$reasons, bool $firstRoundSitting = false): array
    {
        $key = $rule->subjectId;
        $points = $rule->raisePoints;
        $unchanged = [false, $total, $exam, false, null];
        $totalDeficit = $totalOk ? null : $minMark - $total;
        $examDeficit = $examOk === false ? $examMin - $exam : null;

        if ($points === null || $points <= 0 || $rule->raiseScope === 'NONE' || ($totalDeficit === null && $examDeficit === null)) {
            return $unchanged;
        }

        $allowsTotal = in_array($rule->raiseScope, [self::RAISE_TOTAL, self::RAISE_BOTH], true);
        $allowsExam = in_array($rule->raiseScope, [self::RAISE_EXAM, self::RAISE_BOTH], true);
        if (($totalDeficit !== null && ! $allowsTotal) || ($examDeficit !== null && ! $allowsExam)) {
            $trace->add('RAISE_OUT_OF_SCOPE', $key, ['scope' => $rule->raiseScope], 'نطاق الرفع لا يشمل النقص القائم.');

            return $unchanged;
        }
        if ($ctx->round !== 'FIRST' && ! $firstRoundSitting && ! $rule->raiseInSecondRound) {
            $reasons[] = Reason::RAISE_NOT_APPLICABLE_ROUND;
            $trace->add('RAISE_NOT_APPLICABLE_ROUND', $key, ['points' => $points], 'قاعدة الرفع لا تُطبق في هذه الدورة.');

            return $unchanged;
        }
        if (($totalDeficit !== null && $totalDeficit > $points) || ($examDeficit !== null && $examDeficit > $points)) {
            $reasons[] = Reason::RAISE_DEFICIT_TOO_LARGE;
            $trace->add('RAISE_DEFICIT_TOO_LARGE', $key, ['points' => $points], 'النقص أكبر من درجة الرفع.');

            return $unchanged;
        }

        $newTotal = $total + $points;
        $newExam = $examDeficit === null ? $exam : $exam + $points;
        $pass = (! $rule->requireTotalMin || $newTotal >= $minMark)
            && ($examDeficit === null || $newExam >= $examMin);
        if (! $pass) {
            return $unchanged;
        }

        if ($totalDeficit !== null) {
            $reasons[] = Reason::RAISED_SUBJECT_TOTAL;
        }
        if ($examDeficit !== null) {
            $reasons[] = Reason::RAISED_EXAM_MIN;
        }
        $trace->add('RAISE_APPLIED', $key, [
            'points' => $points, 'total_raised' => $totalDeficit === null ? 0 : 1, 'exam_raised' => $examDeficit === null ? 0 : 1,
        ], 'رُفعت الدرجة بقاعدة الرفع فنجح المقرر.');

        return [true, $newTotal, $newExam, true, [
            'total_raised' => $totalDeficit !== null, 'exam_raised' => $examDeficit !== null, 'points' => $points,
        ]];
    }

    /** @param  Reason[]  $reasons */
    private function result(
        SubjectRuleSnapshot $rule,
        string $status,
        array $reasons,
        Trace $trace,
        bool $exempt = false,
        ?int $mark = null,
        ?int $coursework = null,
        ?int $exam = null,
        ?int $examMinEffective = null,
        bool $raised = false,
        ?array $raiseDetail = null,
    ): SubjectResult {
        return new SubjectResult(
            subjectKey: $rule->subjectId,
            officialCode: $rule->officialCode,
            name: $rule->name,
            max: $rule->maxMark,
            min: $rule->minMark,
            mark: $mark,
            coursework: $coursework,
            exam: $exam,
            examMinEffective: $examMinEffective,
            exempt: $exempt,
            raised: $raised,
            raiseDetail: $raiseDetail,
            status: $status,
            reasonCodes: array_map(fn (Reason $r) => $r->value, $reasons),
            trace: $trace->steps(),
        );
    }
}
