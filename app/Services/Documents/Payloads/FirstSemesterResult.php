<?php

namespace App\Services\Documents\Payloads;

use App\Models\Marks\Mark;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Services\Academic\NoEffectiveRuleSet;
use App\Services\Academic\RuleSetResolver;
use App\Services\Marks\MarkReader;

/**
 * The first-semester success document of the transfer years: reads the APPROVED first-round S1 cells through MarkReader and the
 * semester caps from the effective rule set. No result release is involved (the year result does not exist yet).
 */
class FirstSemesterResult
{
    private const LABELS = [Mark::ABSENT_EXCUSED => 'غائب بعذر', Mark::ABSENT_UNEXCUSED => 'غائب', Mark::CHEATING => 'غش'];

    public function __construct(private readonly MarkReader $marks, private readonly RuleSetResolver $rules) {}

    /**
     * @return array{rows: array<int, array<string,mixed>>, missing: string[], applicable: bool, all_passed: bool}
     */
    public function compute(StudentEnrollment $enrollment): array
    {
        $level = (int) StudyYear::query()->whereKey($enrollment->study_year_id)->value('level_order');
        if (! in_array($level, [1, 2], true)) {
            return ['rows' => [], 'missing' => [], 'applicable' => false, 'all_passed' => false];
        }
        try {
            $snapshot = $this->rules->effectiveFor((int) $enrollment->academic_year_id);
        } catch (NoEffectiveRuleSet) {
            return ['rows' => [], 'missing' => [], 'applicable' => false, 'all_passed' => false];
        }

        $cells = [];
        foreach ($this->marks->approvedMarksFor((int) $enrollment->id, 'FIRST') as $m) {
            $cells[$m['subject_id']][$m['period_key']] = $m;
        }

        $rows = [];
        $missing = [];
        $allPassed = true;
        foreach ($snapshot->subjectRules($level, (string) $enrollment->enrollment_type) as $rule) {
            $s1 = null;
            foreach ($rule->terms as $t) {
                if ($t->key === 'S1') {
                    $s1 = $t;
                }
            }
            if ($rule->termScheme !== 'SEMESTRAL' || $s1 === null) {
                continue;
            }
            $needsCoursework = (int) ($s1->maxCoursework ?? 0) > 0 && $enrollment->enrollment_type !== 'INTISAB';
            $cw = $cells[$rule->subjectId]['S1_COURSEWORK'] ?? null;
            $ex = $cells[$rule->subjectId]['S1_EXAM'] ?? null;
            if ($ex === null || ($needsCoursework && $cw === null)) {
                $missing[] = $rule->name;

                continue;
            }
            $semMax = (int) ($s1->maxCoursework ?? 0) + (int) ($s1->maxExam ?? 0);
            $cwVal = $needsCoursework ? $this->hundredths($cw) : 0;
            $exVal = $this->hundredths($ex);
            $total = $cwVal + $exVal;
            $special = null;
            foreach ([$cw, $ex] as $cell) {
                if ($cell !== null && isset(self::LABELS[$cell['status']])) {
                    $special = self::LABELS[$cell['status']];
                }
            }
            $passed = $special === null && FirstSemesterVerdict::passes($total, $rule->maxMark, $rule->minMark, $semMax);
            $allPassed = $allPassed && $passed;
            $rows[] = [
                'no' => count($rows) + 1,
                'subject' => $rule->name,
                'coursework' => $needsCoursework ? $this->cell($cw, $cwVal) : '',
                'exam' => $this->cell($ex, $exVal),
                'total' => $this->fmt($total),
                'max' => $this->fmt($semMax),
                'status' => $special ?? ($passed ? 'ناجح' : 'راسب'),
            ];
        }

        return ['rows' => $rows, 'missing' => $missing, 'applicable' => $rows !== [] || $missing !== [], 'all_passed' => $allPassed && $rows !== []];
    }

    private function hundredths(array $cell): int
    {
        return $cell['value'] === null ? 0 : (int) round($cell['value'] * 100);
    }

    private function cell(array $cell, int $value): string
    {
        return self::LABELS[$cell['status']] ?? $this->fmt($value);
    }

    private function fmt(int $h): string
    {
        return number_format($h / 100, 2, '.', '');
    }
}
