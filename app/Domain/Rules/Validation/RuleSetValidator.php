<?php

namespace App\Domain\Rules\Validation;

use App\Domain\Rules\Snapshot\RuleSetSnapshot;
use App\Domain\Rules\Snapshot\SubjectRuleSnapshot;
use App\Domain\Rules\Snapshot\TermRule;

/**
 * Validates a whole rule-set snapshot before publishing (contracts/rule-engine.md "المدقق").
 * Blocking ERROR findings stop a publish; WARNING findings are reported but do not block.
 */
final class RuleSetValidator
{
    /** @return Violation[] */
    public function validate(RuleSetSnapshot $snapshot): array
    {
        $out = [...(new PolicyShapeValidator())->validate($snapshot->policyRaw)];

        $out = [...$out, ...$this->requiredPolicyChoices($snapshot->policyRaw)];

        $topLevel = $snapshot->levels === [] ? -1 : max($snapshot->levels); // the diploma level carries the periodic assessments
        foreach ($snapshot->rules as $level => $bySubject) {
            foreach ($bySubject as $subjectId => $byType) {
                foreach ($byType as $type => $rule) {
                    $out = [...$out, ...$this->ruleFindings($rule, "rules.{$level}.{$subjectId}.{$type}", $topLevel)];
                }
                $out = [...$out, ...$this->pairing($level, $subjectId, $byType)];
            }
        }

        $out = [...$out, ...$this->levelTotals($snapshot)];

        foreach ($snapshot->levels as $level) {
            if (($snapshot->rules[$level] ?? []) === []) {
                $out[] = new Violation(Violation::WARNING, "levels.{$level}", 'LEVEL_HAS_NO_RULES', "المستوى {$level} لا يحتوي على قواعد مقررات بعد.");
            }
        }

        return $out;
    }

    /**
     * The studies office must choose these per year; nothing is assumed (publish only; published years are not re-checked).
     *
     * @param  array<string, mixed>  $policy
     * @return Violation[]
     */
    private function requiredPolicyChoices(array $policy): array
    {
        $fields = [
            ['appeals', 'day_counting', 'طريقة احتساب أيام التظلم'],
            ['appeals', 'deadline_days', 'عدد أيام التظلم'],
            ['second_round', 'excused_absence_treatment', 'معاملة الغياب بعذر'],
            ['registration_age', 'intisab_min_age', 'الحد الأدنى لسن الانتساب'],
        ];
        $out = [];
        foreach ($fields as [$section, $field, $label]) {
            $value = $policy[$section][$field] ?? null;
            if ($value === null || $value === '') {
                $out[] = new Violation(Violation::ERROR, "{$section}.{$field}", 'POLICY_CHOICE_REQUIRED', "لم يُحدَّد {$label} في قواعد هذا العام. حدّده قبل الاعتماد.");
            }
        }

        return $out;
    }

    /** @return Violation[] */
    private function ruleFindings(SubjectRuleSnapshot $r, string $path, int $topLevel): array
    {
        $out = [];
        $numbers = ['max_mark' => $r->maxMark, 'min_mark' => $r->minMark, 'max_coursework' => $r->maxCoursework, 'max_exam' => $r->maxExam];
        foreach ($numbers as $field => $value) {
            if ($value < 0) {
                $out[] = new Violation(Violation::ERROR, "{$path}.{$field}", 'NEGATIVE_VALUE', 'القيمة لا يجوز أن تكون سالبة.');
            }
        }
        if ($r->minMark > $r->maxMark) {
            $out[] = new Violation(Violation::ERROR, "{$path}.min_mark", 'MIN_GT_MAX', 'الدرجة الصغرى لا يجوز أن تتجاوز الكبرى.');
        }
        if ($r->maxCoursework + $r->maxExam !== $r->maxMark) {
            $out[] = new Violation(Violation::ERROR, "{$path}.max_mark", 'SPLIT_SUM_MISMATCH', 'مجموع كبرى الأعمال وكبرى الامتحان يجب أن يساوي الكبرى.');
        }
        if ($r->examMinMode === 'ABSOLUTE' && $r->examMinValue !== null && $r->examMinValue > $r->maxExam) {
            $out[] = new Violation(Violation::ERROR, "{$path}.exam_min_value", 'EXAM_MIN_GT_EXAM_MAX', 'حد الامتحان الأدنى يتجاوز كبرى الامتحان.');
        }
        if ($r->examMinValue !== null && $r->examMinValue < 0) {
            $out[] = new Violation(Violation::ERROR, "{$path}.exam_min_value", 'NEGATIVE_VALUE', 'القيمة لا يجوز أن تكون سالبة.');
        }
        if ($r->examMinMode === 'PERCENT' && $r->examMinPercentBp === null) {
            $out[] = new Violation(Violation::ERROR, "{$path}.exam_min_percent_bp", 'EXAM_MIN_PERCENT_REQUIRED', 'حد الامتحان بالنسبة يتطلب نسبة محددة.');
        }

        // Second round: the exam cap stays inside the exam maximum, and the criteria inside what the round can award.
        if ($r->secondRoundMaxExam !== null && ($r->secondRoundMaxExam <= 0 || $r->secondRoundMaxExam > $r->maxExam)) {
            $out[] = new Violation(Violation::ERROR, "{$path}.second_round_max_exam", 'SECOND_ROUND_CAP_INVALID', 'سقف امتحان الدور الثاني يجب أن يكون أكبر من صفر ولا يتجاوز كبرى الامتحان.');
        }
        if ($r->secondRoundMinMark !== null && ($r->secondRoundMinMark < 0 || $r->secondRoundMinMark > $r->maxMark)) {
            $out[] = new Violation(Violation::ERROR, "{$path}.second_round_min_mark", 'SECOND_ROUND_MIN_INVALID', 'درجة النجاح في الدور الثاني يجب ألا تتجاوز الدرجة الكبرى.');
        }
        $secondRoundExamLimit = $r->secondRoundMaxExam ?? $r->maxExam;
        if ($r->secondRoundExamMin !== null && ($r->secondRoundExamMin < 0 || $r->secondRoundExamMin > $secondRoundExamLimit)) {
            $out[] = new Violation(Violation::ERROR, "{$path}.second_round_exam_min", 'SECOND_ROUND_EXAM_MIN_INVALID', 'الحد الأدنى لامتحان الدور الثاني يتجاوز سقف امتحانه.');
        }

        $out = [...$out, ...$this->termFindings($r, $path)];
        if ($r->enrollmentType === 'INTISAB') {
            $out = [...$out, ...$this->intisabFindings($r, $path)];
        }

        if ($r->maxPeriod !== null && ($r->maxPeriod < 0 || $r->maxPeriod > $r->maxCoursework)) {
            $out[] = new Violation(Violation::ERROR, "{$path}.max_period", $r->maxPeriod < 0 ? 'NEGATIVE_VALUE' : 'PERIOD_CAP_EXCEEDS_COURSEWORK', $r->maxPeriod < 0
                ? 'القيمة لا يجوز أن تكون سالبة.' : 'حد الفترة الدورية يتجاوز كبرى أعمال السنة.');
        }
        // M-6: grade-3 subjects that carry coursework need a period cap; until it is set cells fall back to the coursework maximum
        $periodsCapped = array_filter($r->terms, fn ($t) => $t->kind === TermRule::KIND_PERIOD && $t->maxCoursework !== null) !== [];
        if ($r->level === $topLevel && $r->maxPeriod === null && $r->maxCoursework > 0 && ! $periodsCapped) {
            $out[] = new Violation(Violation::WARNING, "{$path}.max_period", 'PERIOD_CAP_MISSING', 'لم يُحدَّد حد الفترة الدورية؛ يُستعمل مؤقتاً الحد الأقصى لأعمال السنة.');
        }

        if ($r->name === '') {
            $out[] = new Violation(Violation::ERROR, "{$path}.name", 'SUBJECT_MISSING', 'المقرر بلا اسم في الكتالوج.');
        }

        return $out;
    }

    /**
     * An Intisab student has no coursework and sits one exam at the end of the year, out of the whole maximum
     * (confirmed by the studies office 2026-12-09): no coursework anywhere, and nothing in a term before the last one.
     *
     * @return Violation[]
     */
    private function intisabFindings(SubjectRuleSnapshot $r, string $path): array
    {
        $out = [];
        if ($r->maxCoursework > 0) {
            $out[] = new Violation(Violation::ERROR, "{$path}.max_coursework", 'INTISAB_COURSEWORK', 'طالب الانتساب لا أعمال سنة له؛ اجعل كبرى أعمال السنة صفراً.');
        }
        foreach ($r->terms as $term) {
            if (in_array($term->key, ['S1', 'P1', 'P2'], true) && (($term->maxCoursework ?? 0) > 0 || ($term->maxExam ?? 0) > 0)) {
                $out[] = new Violation(Violation::ERROR, "{$path}.terms.{$term->key}", 'INTISAB_FINAL_EXAM_ONLY', 'طالب الانتساب له امتحان واحد في نهاية العام بالدرجة الكبرى: اجعل الفصل الأول صفراً وامتحان الفصل الثاني يساوي كبرى الامتحان.');
            }
        }

        return $out;
    }

    /** @return Violation[] */
    private function termFindings(SubjectRuleSnapshot $r, string $path): array
    {
        $out = [];
        // The exam of a periodic assessment (grade 3) is part of the year coursework, so its cap is counted on that side.
        $isPeriod = fn ($t) => $t->kind === TermRule::KIND_PERIOD;
        $coursework = array_map(fn ($t) => $isPeriod($t) && $t->maxExam !== null ? ($t->maxCoursework ?? 0) + $t->maxExam : $t->maxCoursework, $r->terms);
        $exam = array_map(fn ($t) => $t->maxExam, array_values(array_filter($r->terms, fn ($t) => ! $isPeriod($t))));
        $checks = [
            ['coursework', $coursework, $r->maxCoursework],
            ['exam', $exam, $r->maxExam],
        ];
        $periodic = array_filter($r->terms, $isPeriod) !== [];
        foreach ($checks as [$label, $caps, $max]) {
            $set = array_values(array_filter($caps, fn ($v) => $v !== null));
            if ($set === []) {
                continue;
            }
            $complete = count($set) === count($caps);
            if (array_sum($set) > $max || ($complete && array_sum($set) !== $max)) {
                $out[] = new Violation(Violation::ERROR, "{$path}.terms.{$label}", 'TERMS_SUM_MISMATCH', $periodic && $label === 'coursework'
                    ? 'مجموع درجات الفترات (أعمالاً وامتحاناً) يجب أن يساوي كبرى أعمال السنة.'
                    : 'مجموع سقوف الفترات لا يطابق كبرى المقرر.');
            }
        }

        // Grade 3: once every period states its marks (coursework, and an exam when it has one), the periods together make the year coursework.
        $periods = array_values(array_filter($r->terms, $isPeriod));
        foreach ($periods as $t) {
            if (($t->maxExam ?? 0) < 0 || ($t->maxCoursework ?? 0) < 0) {
                $out[] = new Violation(Violation::ERROR, "{$path}.terms.{$t->key}", 'NEGATIVE_VALUE', 'القيمة لا يجوز أن تكون سالبة.');
            }
            if ($t->maxExam !== null && $t->maxExam > 0 && $t->maxCoursework === null) {
                $out[] = new Violation(Violation::ERROR, "{$path}.terms.{$t->key}", 'PERIOD_COURSEWORK_REQUIRED', 'حدّد درجة أعمال الفترة ما دام لها امتحان (اكتب 0 إن لم تكن لها أعمال).');
            }
        }
        $split = array_filter($periods, fn ($t) => $t->maxCoursework !== null);
        if ($periods !== [] && count($split) === count($periods)) {
            $sum = array_sum(array_map(fn ($t) => $t->maxCoursework + ($t->maxExam ?? 0), $periods));
            if ($sum !== $r->maxCoursework && ! in_array('TERMS_SUM_MISMATCH', array_map(fn (Violation $v) => $v->code, $out), true)) {
                $out[] = new Violation(Violation::ERROR, "{$path}.terms.coursework", 'PERIODS_SUM_MISMATCH', 'مجموع درجات الفترات (أعمالاً وامتحاناً) يجب أن يساوي كبرى أعمال السنة.');
            }
        }

        return $out;
    }

    /**
     * @param  array<string, SubjectRuleSnapshot>  $byType
     * @return Violation[]
     */
    private function pairing(int $level, int $subjectId, array $byType): array
    {
        $out = [];
        foreach (['REGULAR', 'INTISAB'] as $type) {
            if (! isset($byType[$type])) {
                $out[] = new Violation(Violation::ERROR, "rules.{$level}.{$subjectId}.{$type}", 'RULE_MISSING_FOR_ENROLLMENT_TYPE', "لا توجد قاعدة لصفة القيد {$type} لهذا المقرر.");
            }
        }

        return $out;
    }

    /** @return Violation[] */
    private function levelTotals(RuleSetSnapshot $snapshot): array
    {
        $out = [];
        foreach ($snapshot->policy->expectedTotals as $level => $expected) {
            $sum = 0;
            foreach ($snapshot->subjectRules((int) $level, 'REGULAR') as $rule) {
                $sum += $rule->maxMark;
            }
            if ($sum !== 0 && $sum !== $expected) {
                $out[] = new Violation(Violation::ERROR, "policy.expected_totals.{$level}", 'LEVEL_TOTAL_MISMATCH', 'مجموع كبريات المستوى لا يطابق الإجمالي المتوقع.');
            }
        }

        return $out;
    }
}
