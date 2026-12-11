<?php

namespace App\Domain\Rules\Validation;

use App\Domain\Rules\Support\Decimal;

/**
 * Checks the raw policy array against contracts/year-policy.schema.json (unknown keys, value ranges, bands).
 * Runs on the stored JSON before any snapshot is built, so retired keys cannot reach the engine.
 */
final class PolicyShapeValidator
{
    public const KNOWN_TOP_LEVEL_KEYS = [
        'schema_version', 'total_rounding', 'grade_bands', 'expected_totals', 'overall_pass', 'second_round', 'repeat',
        'appeals', 'supplementary', 'exemption', 'registration_age', 'central_approval', 'enrollment_changes', 'reports',
        'overall_raise',
    ];

    /** Allowed object keys of each nested section. */
    private const NESTED = [
        'total_rounding' => ['mode'],
        'second_round' => ['enabled', 'max_failed_subjects', 'absence_limit_by_type', 'excused_absence_treatment', 'fail_outcome'],
        'repeat' => ['max_consecutive_by_type', 'exceptional_year'],
        'appeals' => ['max_subjects', 'deadline_days', 'failed_only', 'day_counting'],
        'supplementary' => ['enabled', 'max_subjects'],
        'exemption' => ['require_medical_report'],
        'registration_age' => ['intisab_min_age'],
        'central_approval' => ['required_period_keys'],
        'enrollment_changes' => ['suspension_window_days', 'intisab_renewal_days'],
        'reports' => ['top_students_count', 'tie_mode'],
        'overall_raise' => ['points', 'target'],
    ];

    private const LEVEL_TYPES = ['REGULAR', 'INTISAB'];
    private const DAY_COUNTING = ['ANNOUNCEMENT_IS_DAY_1', 'NEXT_DAY', 'WORKING_DAYS'];
    private const PERIOD_KEYS = [
        'REGISTRATION', 'S1_COURSEWORK', 'P1_COURSEWORK', 'P1_EXAM', 'P2_COURSEWORK', 'P2_EXAM', 'S1_EXAM', 'S2_COURSEWORK', 'S2_EXAM',
        'DIPLOMA_FINAL', 'SECOND_ROUND', 'SECOND_ROUND_DIPLOMA',
    ];
    private const TIE_MODES = ['DENSE', 'COMPETITION', 'EXACT_N'];

    /**
     * @param  array<string, mixed>  $policy
     * @return Violation[]
     */
    public function validate(array $policy): array
    {
        $out = [];
        foreach (array_keys($policy) as $key) {
            if (! in_array($key, self::KNOWN_TOP_LEVEL_KEYS, true)) {
                $out[] = self::unknown((string) $key, (string) $key);
            }
        }

        foreach (self::NESTED as $section => $allowed) {
            if (! isset($policy[$section])) {
                continue;
            }
            if (! is_array($policy[$section])) {
                $out[] = new Violation(Violation::ERROR, $section, 'POLICY_VALUE_INVALID', "القسم {$section} يجب أن يكون كائناً.");

                continue;
            }
            foreach (array_keys($policy[$section]) as $field) {
                if (! in_array($field, $allowed, true)) {
                    $out[] = self::unknown("{$section}.{$field}", (string) $field);
                }
            }
        }

        return [...$out, ...$this->values($policy)];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return Violation[]
     */
    private function values(array $p): array
    {
        $out = [];
        $mode = $p['total_rounding']['mode'] ?? null;
        if ($mode !== null && ! in_array($mode, ['HALF_UP', 'NONE'], true)) {
            $out[] = new Violation(Violation::ERROR, 'total_rounding.mode', 'POLICY_VALUE_INVALID', 'نمط تقريب المجموع يجب أن يكون HALF_UP أو NONE.');
        }

        foreach ((array) ($p['second_round']['absence_limit_by_type'] ?? []) as $type => $limit) {
            if (! in_array($type, self::LEVEL_TYPES, true)) {
                $out[] = self::unknown("second_round.absence_limit_by_type.{$type}", (string) $type);
            }
            if ($limit !== null && (! is_int($limit) || $limit < 0)) {
                $out[] = new Violation(Violation::ERROR, "second_round.absence_limit_by_type.{$type}", 'ABSENCE_LIMIT_INVALID', 'حد الغياب يجب أن يكون عدداً صحيحاً غير سالب أو فارغاً.');
            }
        }

        $treatment = $p['second_round']['excused_absence_treatment'] ?? null;
        if ($treatment !== null && ! in_array($treatment, ['SECOND_ROUND', 'SPECIAL_EXAM'], true)) {
            $out[] = new Violation(Violation::ERROR, 'second_round.excused_absence_treatment', 'POLICY_VALUE_INVALID', 'معاملة الغياب بعذر يجب أن تكون دورًا ثانياً أو امتحاناً خاصاً.');
        }
        $failOutcome = $p['second_round']['fail_outcome'] ?? null;
        if ($failOutcome === 'REPEAT_YEAR_IF_UNEXCUSED_ABSENT_AND_FAIL') {
            // retired option: already-published versions still compute it (EligibilityEvaluator), but no new draft may hold it
            $out[] = new Violation(Violation::ERROR, 'second_round.fail_outcome', 'POLICY_VALUE_INVALID', 'هذه السياسة لم تعد متاحة. اختر: يعيد السنة عند أي رسوب.');
        } elseif ($failOutcome !== null && $failOutcome !== 'REPEAT_YEAR_ANY_FAIL') {
            $out[] = new Violation(Violation::ERROR, 'second_round.fail_outcome', 'POLICY_VALUE_INVALID', 'نتيجة رسوب الدور الثاني غير معروفة.');
        }

        $day = $p['appeals']['day_counting'] ?? null;
        if ($day !== null && ! in_array($day, self::DAY_COUNTING, true)) {
            $out[] = new Violation(Violation::ERROR, 'appeals.day_counting', 'APPEALS_INVALID', 'طريقة احتساب أيام التظلم غير معروفة.');
        }
        foreach (['max_subjects', 'deadline_days'] as $field) {
            $value = $p['appeals'][$field] ?? null;
            if ($value !== null && (! is_int($value) || $value < 0)) {
                $out[] = new Violation(Violation::ERROR, "appeals.{$field}", 'APPEALS_INVALID', 'قيمة التظلم يجب أن تكون عدداً صحيحاً غير سالب.');
            }
        }

        return [...$out, ...$this->sections($p), ...$this->values2($p)];
    }

    /**
     * Types and ranges of the remaining policy sections (T092): counts are non-negative integers (null = no limit where the
     * schema allows it), switches are booleans, enumerations are closed.
     *
     * @param  array<string, mixed>  $p
     * @return Violation[]
     */
    private function sections(array $p): array
    {
        $out = [];
        $second = (array) ($p['second_round'] ?? []);
        $repeat = (array) ($p['repeat'] ?? []);
        $exceptional = (array) ($repeat['exceptional_year'] ?? []);

        $counts = [
            ['second_round.max_failed_subjects', $second['max_failed_subjects'] ?? null, 0],
            ['repeat.exceptional_year.count', $exceptional['count'] ?? null, 0],
            ['supplementary.max_subjects', $p['supplementary']['max_subjects'] ?? null, 0],
            ['registration_age.intisab_min_age', $p['registration_age']['intisab_min_age'] ?? null, 1],
            ['enrollment_changes.suspension_window_days', $p['enrollment_changes']['suspension_window_days'] ?? null, 0],
            ['enrollment_changes.intisab_renewal_days', $p['enrollment_changes']['intisab_renewal_days'] ?? null, 1],
            ['reports.top_students_count', $p['reports']['top_students_count'] ?? null, 1],
        ];
        foreach ((array) ($repeat['max_consecutive_by_type'] ?? []) as $type => $limit) {
            if (! in_array($type, self::LEVEL_TYPES, true)) {
                $out[] = self::unknown("repeat.max_consecutive_by_type.{$type}", (string) $type);

                continue;
            }
            $counts[] = ["repeat.max_consecutive_by_type.{$type}", $limit, 0];
        }
        foreach ($counts as [$path, $value, $min]) {
            if ($value !== null && (! is_int($value) || $value < $min)) {
                $out[] = new Violation(Violation::ERROR, $path, 'POLICY_VALUE_INVALID', $min > 0 ? 'القيمة يجب أن تكون عدداً صحيحاً موجباً.' : 'القيمة يجب أن تكون عدداً صحيحاً غير سالب.');
            }
        }

        $switches = [
            'second_round.enabled' => $second['enabled'] ?? null,
            'repeat.exceptional_year.enabled' => $exceptional['enabled'] ?? null,
            'appeals.failed_only' => $p['appeals']['failed_only'] ?? null,
            'supplementary.enabled' => $p['supplementary']['enabled'] ?? null,
            'exemption.require_medical_report' => $p['exemption']['require_medical_report'] ?? null,
        ];
        foreach ($switches as $path => $value) {
            if ($value !== null && ! is_bool($value)) {
                $out[] = new Violation(Violation::ERROR, $path, 'POLICY_VALUE_INVALID', 'القيمة يجب أن تكون نعم أو لا.');
            }
        }

        $then = $exceptional['then'] ?? null;
        if ($then !== null && ! in_array($then, ['CONVERT_TO_INTISAB', 'NONE'], true)) {
            $out[] = new Violation(Violation::ERROR, 'repeat.exceptional_year.then', 'POLICY_VALUE_INVALID', 'نتيجة السنة الاستثنائية غير معروفة.');
        }
        $target = $p['overall_raise']['target'] ?? null;
        if ($target !== null && ! in_array($target, ['NONE', 'PASS_BAND_THRESHOLD'], true)) {
            $out[] = new Violation(Violation::ERROR, 'overall_raise.target', 'POLICY_VALUE_INVALID', 'هدف الرفع الإجمالي غير معروف.');
        }
        $points = $p['overall_raise']['points'] ?? null;
        if ($points !== null && (! is_numeric($points) || $points < 0)) {
            $out[] = new Violation(Violation::ERROR, 'overall_raise.points', 'POLICY_VALUE_INVALID', 'نقاط الرفع يجب أن تكون عدداً غير سالب.');
        }
        if (($p['overall_pass'] ?? 'ALL_SUBJECTS') !== 'ALL_SUBJECTS') {
            $out[] = new Violation(Violation::ERROR, 'overall_pass', 'POLICY_VALUE_INVALID', 'شرط النجاح العام غير معروف.');
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $p
     * @return Violation[]
     */
    private function values2(array $p): array
    {
        $out = $this->bands($p['grade_bands'] ?? []);

        foreach ((array) ($p['expected_totals'] ?? []) as $level => $total) {
            if (! ctype_digit((string) $level) || (int) $level < 1 || ! is_int($total) || $total < 1) {
                $out[] = new Violation(Violation::ERROR, "expected_totals.{$level}", 'POLICY_VALUE_INVALID', 'الإجمالي المتوقع للمستوى يجب أن يكون عدداً موجباً.');
            }
        }

        foreach ((array) ($p['central_approval']['required_period_keys'] ?? []) as $period) {
            if (! in_array($period, self::PERIOD_KEYS, true)) {
                $out[] = new Violation(Violation::ERROR, 'central_approval.required_period_keys', 'POLICY_VALUE_INVALID', "مفتاح فترة غير معروف: {$period}");
            }
        }

        $tie = $p['reports']['tie_mode'] ?? null;
        if ($tie !== null && ! in_array($tie, self::TIE_MODES, true)) {
            $out[] = new Violation(Violation::ERROR, 'reports.tie_mode', 'POLICY_VALUE_INVALID', 'نمط ترتيب التعادل غير معروف.');
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, mixed>>  $bands
     * @return Violation[]
     */
    private function bands(array $bands): array
    {
        if ($bands === []) {
            return [new Violation(Violation::ERROR, 'grade_bands', 'BANDS_NOT_COVERING', 'يجب تعريف تقدير واحد على الأقل.')];
        }

        $out = [];
        $previous = null;
        foreach (array_values($bands) as $i => $band) {
            $from = $band['from_bp'] ?? null;
            $path = "grade_bands.{$i}.from_bp";
            if (! is_int($from) || $from < 0 || $from > Decimal::BP_SCALE) {
                $out[] = new Violation(Violation::ERROR, $path, 'BANDS_NOT_COVERING', 'حد التقدير يجب أن يكون بين 0 و 10000 نقطة أساس.');

                continue;
            }
            if ($i === 0 && $from !== 0) {
                $out[] = new Violation(Violation::ERROR, $path, 'BANDS_NOT_COVERING', 'أول تقدير يجب أن يبدأ من 0.');
            }
            if ($previous !== null && $from <= $previous) {
                $out[] = new Violation(Violation::ERROR, $path, 'BANDS_NOT_COVERING', 'حدود التقديرات يجب أن تتصاعد تصاعداً صارماً.');
            }
            $previous = $from;
        }

        return $out;
    }

    private static function unknown(string $path, string $key): Violation
    {
        return new Violation(Violation::ERROR, $path, 'UNKNOWN_POLICY_KEY', "مفتاح غير معروف في السياسة: {$key}");
    }
}
