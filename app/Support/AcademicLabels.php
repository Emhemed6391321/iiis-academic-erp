<?php

namespace App\Support;

/**
 * Arabic names for the stored academic codes (period keys, enrollment types, version status, policy values) and the display
 * formats for marks (hundredths / "80.00" strings) and basis points. Display only: nothing here changes a stored or API value.
 * public/js/academic-structure.js carries the same vocabulary for the screens.
 */
final class AcademicLabels
{
    public const PERIODS = [
        'REGISTRATION' => 'التسجيل', 'S1_COURSEWORK' => 'أعمال الفصل الأول', 'P1_COURSEWORK' => 'أعمال الفترة الأولى',
        'P1_EXAM' => 'امتحان الفترة الأولى', 'P2_COURSEWORK' => 'أعمال الفترة الثانية', 'P2_EXAM' => 'امتحان الفترة الثانية', 'S1_EXAM' => 'امتحان الفصل الأول', 'S2_COURSEWORK' => 'أعمال الفصل الثاني',
        'S2_EXAM' => 'امتحان الفصل الثاني', 'DIPLOMA_FINAL' => 'امتحان الدبلوم النهائي', 'SECOND_ROUND' => 'الدور الثاني',
        'SECOND_ROUND_DIPLOMA' => 'الدور الثاني للدبلوم',
    ];

    public const TYPES = ['REGULAR' => 'نظامي', 'INTISAB' => 'انتساب'];

    public const VERSION_STATUS = ['DRAFT' => 'مسودة', 'PUBLISHED' => 'منشور', 'FROZEN' => 'مجمّد'];

    public const ROUNDING = ['HALF_UP' => 'تقريب للأعلى عند النصف', 'NONE' => 'بلا تقريب', 'NEAREST' => 'الأقرب', 'UP' => 'للأعلى', 'DOWN' => 'للأدنى'];

    public const EXAM_MIN_MODE = ['NONE' => 'بلا حد', 'PERCENT' => 'نسبة من الدرجة الكبرى للامتحان', 'ABSOLUTE' => 'قيمة مطلقة'];

    public const RAISE_SCOPE = [
        'NONE' => 'بلا رفع', 'SUBJECT_TOTAL' => 'مجموع المقرر', 'EXAM_MIN' => 'حد الامتحان الأدنى',
        'SUBJECT_TOTAL_AND_EXAM_MIN' => 'مجموع المقرر وحد الامتحان الأدنى',
    ];

    public const TERM_SCHEME = ['SINGLE' => 'فترة واحدة', 'SEMESTRAL' => 'فصلي', 'PERIODS' => 'فترات'];

    public const TERM_KIND = ['YEAR' => 'سنة', 'SEMESTER' => 'فصل', 'PERIOD' => 'فترة', 'EXAM' => 'امتحان'];

    public const OVERALL_PASS = ['ALL_SUBJECTS' => 'النجاح في جميع المقررات'];

    public const EXCUSED_ABSENCE = ['SECOND_ROUND' => 'يحال إلى الدور الثاني', 'SPECIAL_EXAM' => 'يحال إلى امتحان خاص'];

    public const FAIL_OUTCOME = [
        'REPEAT_YEAR_ANY_FAIL' => 'إعادة السنة عند الرسوب في أي مقرر',
        'REPEAT_YEAR_IF_UNEXCUSED_ABSENT_AND_FAIL' => 'إعادة السنة عند الغياب بلا عذر مع الرسوب',
    ];

    public const EXCEPTIONAL_THEN = ['CONVERT_TO_INTISAB' => 'التحويل إلى انتساب', 'NONE' => 'لا شيء'];

    public const DAY_COUNTING = [
        'ANNOUNCEMENT_IS_DAY_1' => 'يوم الإعلان هو اليوم الأول', 'NEXT_DAY' => 'يبدأ العدّ من اليوم التالي للإعلان', 'WORKING_DAYS' => 'أيام العمل فقط',
    ];

    public const TIE_MODE = ['DENSE' => 'متصل (1، 2، 2، 3)', 'COMPETITION' => 'تنافسي (1، 2، 2، 4)', 'EXACT_N' => 'العدد المحدد بالضبط'];

    public const RAISE_TARGET = ['NONE' => 'بلا رفع', 'PASS_BAND_THRESHOLD' => 'حد فئة النجاح'];

    public static function period(?string $key): string
    {
        return $key === null ? '—' : (self::PERIODS[$key] ?? $key);
    }

    public static function type(?string $key): string
    {
        return $key === null ? '—' : (self::TYPES[$key] ?? $key);
    }

    public static function status(?string $key): string
    {
        return $key === null ? '—' : (self::VERSION_STATUS[$key] ?? $key);
    }

    /** @param  array<string, string>  $map */
    public static function pick(array $map, mixed $key): string
    {
        return $key === null || $key === '' ? '—' : ($map[(string) $key] ?? (string) $key);
    }

    /** "80.00" / "48.5" / 4800 (hundredths when $hundredths) -> "80" / "48.5" / "48"; null -> "—". */
    public static function mark(string|int|float|null $value, bool $hundredths = false): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        $number = $hundredths ? ((float) $value) / 100 : (float) $value;
        $text = rtrim(rtrim(number_format($number, 2, '.', ''), '0'), '.');

        return $text === '' ? '0' : $text;
    }

    /** Basis points -> "58.75%" (whole percentages without decimals). */
    public static function percentFromBp(int|float|null $bp): string
    {
        if ($bp === null) {
            return '—';
        }
        $text = rtrim(rtrim(number_format(((float) $bp) / 100, 2, '.', ''), '0'), '.');

        return ($text === '' ? '0' : $text) . '%';
    }

    /** "بلا حد" for a null limit, else the number. */
    public static function limit(int|float|null $value): string
    {
        return $value === null ? 'بلا حد' : (string) $value;
    }

    public static function yesNo(?bool $value): string
    {
        return $value === null ? '—' : ($value ? 'نعم' : 'لا');
    }

    /**
     * The year policy as printable sections: [title => list of [label, value]]. Grade bands and expected totals have their own helpers.
     *
     * @param  array<string, mixed>  $p
     * @return array<string, array<int, array{0: string, 1: string}>>
     */
    public static function policySections(array $p): array
    {
        $second = (array) ($p['second_round'] ?? []);
        $repeat = (array) ($p['repeat'] ?? []);
        $exceptional = (array) ($repeat['exceptional_year'] ?? []);
        $appeals = (array) ($p['appeals'] ?? []);
        $supp = (array) ($p['supplementary'] ?? []);
        $raise = (array) ($p['overall_raise'] ?? []);
        $reports = (array) ($p['reports'] ?? []);
        $bool = fn (array $a, string $k): string => self::yesNo(isset($a[$k]) ? (bool) $a[$k] : null);
        $num = fn (array $a, string $k): string => isset($a[$k]) ? (string) $a[$k] : '—';
        $byType = function (string $prefix, array $m): array {
            $rows = [];
            foreach (self::TYPES as $type => $name) {
                if (array_key_exists($type, $m)) {
                    $rows[] = [$prefix . ' (' . $name . ')', self::limit($m[$type])];
                }
            }

            return $rows;
        };
        $central = (array) ($p['central_approval']['required_period_keys'] ?? []);

        return [
            'التقريب والنجاح' => [
                ['تقريب المجموع', self::pick(self::ROUNDING, $p['total_rounding']['mode'] ?? null)],
                ['شرط النجاح العام', self::pick(self::OVERALL_PASS, $p['overall_pass'] ?? null)],
            ],
            'الدور الثاني' => array_merge(
                [
                    ['الدور الثاني مفعّل', $bool($second, 'enabled')],
                    ['أقصى عدد مقررات رسوب يسمح بالدور الثاني', self::limit($second['max_failed_subjects'] ?? null)],
                ],
                $byType('حد الغياب', (array) ($second['absence_limit_by_type'] ?? [])),
                [
                    ['الغياب بعذر', self::pick(self::EXCUSED_ABSENCE, $second['excused_absence_treatment'] ?? null)],
                    ['نتيجة الرسوب في الدور الثاني', self::pick(self::FAIL_OUTCOME, $second['fail_outcome'] ?? null)],
                ],
            ),
            'الإعادة' => array_merge(
                $byType('أقصى إعادة متتالية', (array) ($repeat['max_consecutive_by_type'] ?? [])),
                [
                    ['العام الاستثنائي مفعّل', $bool($exceptional, 'enabled')],
                    ['عدد الأعوام الاستثنائية', $num($exceptional, 'count')],
                    ['بعد العام الاستثنائي', self::pick(self::EXCEPTIONAL_THEN, $exceptional['then'] ?? null)],
                ],
            ),
            'التظلمات' => [
                ['أقصى عدد مقررات للتظلم', $num($appeals, 'max_subjects')],
                ['مهلة التظلم (أيام)', $num($appeals, 'deadline_days')],
                ['للمقررات الراسبة فقط', $bool($appeals, 'failed_only')],
                ['طريقة احتساب أيام المهلة', self::pick(self::DAY_COUNTING, $appeals['day_counting'] ?? null)],
            ],
            'الملاحق والإعفاء' => [
                ['الملحق مفعّل', $bool($supp, 'enabled')],
                ['أقصى عدد مقررات الملحق', self::limit($supp['max_subjects'] ?? null)],
                ['يشترط تقريراً طبياً للإعفاء', $bool((array) ($p['exemption'] ?? []), 'require_medical_report')],
            ],
            'القيد والسن' => [
                ['أدنى سن للانتساب', self::limit($p['registration_age']['intisab_min_age'] ?? null)],
                ['مهلة إيقاف القيد (أيام)', self::limit($p['enrollment_changes']['suspension_window_days'] ?? null)],
                ['مهلة تأكيد تجديد قيد المنتسب بعد الترحيل (أيام)', self::limit($p['enrollment_changes']['intisab_renewal_days'] ?? null)],
            ],
            'الاعتماد المركزي' => [
                ['الفترات التي تتطلب اعتماداً مركزياً', $central === [] ? 'لا شيء' : implode('، ', array_map(fn ($k) => self::period((string) $k), $central))],
            ],
            'التقارير والرفع العام' => [
                ['عدد الأوائل', self::limit($reports['top_students_count'] ?? null)],
                ['طريقة التعادل', self::pick(self::TIE_MODE, $reports['tie_mode'] ?? null)],
                ['نقاط الرفع العام', self::limit($raise['points'] ?? null)],
                ['هدف الرفع العام', self::pick(self::RAISE_TARGET, $raise['target'] ?? null)],
            ],
        ];
    }

    /**
     * Grade bands as "from X% to Y%": only the lower bound is stored; the upper bound is one basis point below the next band.
     *
     * @param  array<int, array<string, mixed>>  $bands
     * @return array<int, array{label: string, from: string, to: string}>
     */
    public static function bands(array $bands): array
    {
        $bands = array_values($bands);
        $out = [];
        foreach ($bands as $i => $band) {
            $next = $bands[$i + 1]['from_bp'] ?? null;
            $out[] = [
                'label' => (string) ($band['label'] ?? ''),
                'from' => self::percentFromBp($band['from_bp'] ?? null),
                'to' => $next === null ? self::percentFromBp(10000) : self::percentFromBp(((int) $next) - 1),
            ];
        }

        return $out;
    }

    /**
     * Expected totals of the levels (stored as hundredths) as [label, marks] rows.
     *
     * @param  array<int|string, mixed>  $totals
     * @return array<int, array{0: string, 1: string}>
     */
    public static function expectedTotals(array $totals): array
    {
        ksort($totals);
        $rows = [];
        foreach ($totals as $level => $total) {
            $rows[] = ['المستوى ' . $level, self::mark($total, true)];
        }

        return $rows;
    }

    /**
     * Exam minimum of a rule in words.
     *
     * @param  array<string, mixed>  $rule
     */
    public static function examMin(array $rule): string
    {
        $mode = (string) ($rule['exam_min_mode'] ?? 'NONE');
        if ($mode === 'PERCENT') {
            return self::percentFromBp(isset($rule['exam_min_percent_bp']) ? (int) $rule['exam_min_percent_bp'] : null)
                . ' (' . self::pick(self::ROUNDING, $rule['exam_min_rounding'] ?? null) . ')';
        }
        if ($mode === 'ABSOLUTE') {
            return self::mark($rule['exam_min_value'] ?? null);
        }

        return self::pick(self::EXAM_MIN_MODE, $mode);
    }

    /**
     * Raise of a rule in words.
     *
     * @param  array<string, mixed>  $rule
     */
    public static function raise(array $rule): string
    {
        $scope = (string) ($rule['raise_scope'] ?? 'NONE');
        if ($scope === 'NONE') {
            return 'بلا رفع';
        }
        $points = $rule['raise_points'] ?? null;

        return self::pick(self::RAISE_SCOPE, $scope) . ($points !== null ? ' — ' . self::mark($points) . ' درجة' : '')
            . (! empty($rule['raise_in_second_round']) ? ' (يسري في الدور الثاني)' : '');
    }
}
