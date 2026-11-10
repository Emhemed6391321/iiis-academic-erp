<?php

namespace App\Services\Academic;

use App\Domain\Rules\Validation\Violation;
use Illuminate\Support\Facades\DB;

/**
 * Cell-level checks of a batch of subject rules before anything is written (FR-054). Every finding carries the machine
 * path of the cell (rules.{index}.{field}), a stable code, an Arabic message and an Arabic description of the cell.
 * It checks shape, ranges, enumerations and the identity of the rule; the arithmetic of a whole level (sums, totals,
 * pairing of enrollment types) belongs to the version validator and is reported there, so a draft can be saved
 * half-way through editing.
 */
final class RuleBatchValidator
{
    private const ENUMS = [
        'exam_min_mode' => ['NONE', 'PERCENT', 'ABSOLUTE'],
        'exam_min_rounding' => ['NEAREST', 'UP', 'DOWN', 'NONE'],
        'raise_scope' => ['NONE', 'SUBJECT_TOTAL', 'EXAM_MIN', 'SUBJECT_TOTAL_AND_EXAM_MIN'],
        'term_scheme' => ['SINGLE', 'SEMESTRAL', 'PERIODS'],
        'combine_method' => ['SUM_TERMS'],
    ];
    private const DECIMALS = ['max_mark', 'min_mark', 'max_coursework', 'max_exam', 'exam_min_value', 'raise_points', 'second_round_max_exam', 'second_round_min_mark', 'second_round_exam_min', 'max_period'];
    private const BOOLEANS = ['require_total_min', 'require_exam_min', 'raise_in_second_round', 'is_exemptible'];
    private const NULLABLE = ['exam_min_percent_bp', 'exam_min_rounding', 'exam_min_value', 'raise_points', 'second_round_max_exam', 'second_round_min_mark', 'second_round_exam_min', 'max_period'];
    private const KEY_FIELDS = ['level', 'study_year_id', 'subject_id', 'enrollment_type', 'row_version'];
    private const TERM_KINDS = ['YEAR', 'SEMESTER', 'PERIOD', 'EXAM'];
    private const TERM_NUMBERS = ['max_coursework', 'max_exam', 'min_total', 'min_exam'];
    private const TERM_FIELDS = ['key', 'kind', 'label', 'max_coursework', 'max_exam', 'min_total', 'min_exam'];
    private const DECIMAL_CEILING = 99999.99;
    private const LABEL_MAX = 40;

    private const FIELD_LABELS = [
        'level' => 'المستوى', 'study_year_id' => 'المستوى', 'subject_id' => 'المقرر', 'enrollment_type' => 'صفة القيد',
        'max_mark' => 'الدرجة الكبرى', 'min_mark' => 'الدرجة الصغرى', 'max_coursework' => 'كبرى أعمال السنة', 'max_exam' => 'كبرى الامتحان', 'max_period' => 'حد الفترة الدورية',
        'exam_min_mode' => 'نمط حد الامتحان', 'exam_min_percent_bp' => 'نسبة حد الامتحان', 'exam_min_rounding' => 'تقريب حد الامتحان',
        'exam_min_value' => 'قيمة حد الامتحان', 'require_total_min' => 'اشتراط الصغرى', 'require_exam_min' => 'اشتراط حد الامتحان',
        'raise_points' => 'نقاط الرفع', 'raise_scope' => 'نطاق الرفع', 'raise_in_second_round' => 'الرفع في الدور الثاني',
        'second_round_max_exam' => 'سقف امتحان الدور الثاني', 'second_round_min_mark' => 'درجة النجاح في الدور الثاني', 'second_round_exam_min' => 'الحد الأدنى لامتحان الدور الثاني', 'is_exemptible' => 'قابل للإعفاء', 'term_scheme' => 'نظام الفترات',
        'combine_method' => 'طريقة الجمع', 'terms' => 'الفترات', 'notes' => 'ملاحظات', 'row_version' => 'رقم الإصدار',
    ];
    private const TYPE_LABELS = ['REGULAR' => 'نظامي', 'INTISAB' => 'انتساب'];

    /** @var array<int, array{severity: string, path: string, code: string, message: string, cell: string}> */
    private array $errors = [];

    /**
     * @param  array<int, mixed>  $items
     * @param  string[]  $ruleFields  the rule columns a caller may set
     * @param  string[]  $requiredForNew  fields a brand-new rule must provide
     * @return array<int, array{severity: string, path: string, code: string, message: string, cell: string}>
     */
    public function validate(array $items, int $versionId, array $ruleFields, array $requiredForNew): array
    {
        $this->errors = [];
        $levels = DB::table('study_years')->pluck('level_order', 'id')->all();
        $ids = array_filter(array_map(fn ($i) => is_array($i) ? ($i['subject_id'] ?? null) : null, $items), 'is_int');
        $subjects = DB::table('subjects')->whereIn('id', $ids)->get(['id', 'default_name', 'study_year_id'])->keyBy('id');
        $seen = [];

        foreach (array_values($items) as $index => $item) {
            if (! is_array($item)) {
                $this->add($index, 'rule', 'RULE_NOT_OBJECT', 'القاعدة يجب أن تكون كائناً يحتوي حقولها.', 'القاعدة رقم ' . ($index + 1));

                continue;
            }

            $key = $this->identity($index, $item, $levels, $subjects, $seen);
            $cell = $key['cell'];

            foreach (array_keys($item) as $field) {
                if (! in_array($field, $ruleFields, true) && ! in_array($field, self::KEY_FIELDS, true)) {
                    $this->add($index, (string) $field, 'UNKNOWN_FIELD', "حقل غير معروف: {$field}", $cell);
                }
            }
            if (array_key_exists('row_version', $item) && $item['row_version'] !== null && (! is_int($item['row_version']) || $item['row_version'] < 1)) {
                $this->add($index, 'row_version', 'ROW_VERSION_INVALID', 'رقم الإصدار يجب أن يكون عدداً صحيحاً موجباً.', $cell);
            }

            $existing = $key['study_year_id'] !== null && $key['subject_id'] !== null && $key['type'] !== null
                ? DB::table('subject_rules')->where(['rule_set_version_id' => $versionId, 'study_year_id' => $key['study_year_id'], 'subject_id' => $key['subject_id'], 'enrollment_type' => $key['type']])->first()
                : null;

            if ($existing === null && $key['ok']) {
                foreach (array_diff($requiredForNew, array_keys($item)) as $missing) {
                    $this->add($index, $missing, 'RULE_INCOMPLETE', 'الحقل مطلوب لقاعدة جديدة.', $this->cell($cell, $missing));
                }
            }

            foreach (array_intersect_key($item, array_flip($ruleFields)) as $field => $value) {
                $this->field($index, (string) $field, $value, $cell);
            }

            $this->cross($index, $item, $existing, $cell);
        }

        return $this->errors;
    }

    /**
     * @param  array<int, int>  $levels  study_year id => level order
     * @param  array<int, string>  $seen
     * @return array{ok: bool, cell: string, study_year_id: ?int, subject_id: ?int, type: ?string}
     */
    private function identity(int $index, array $item, array $levels, $subjects, array &$seen): array
    {
        $ok = true;
        $studyYearId = null;
        if (isset($item['study_year_id']) && is_int($item['study_year_id'])) {
            $studyYearId = isset($levels[$item['study_year_id']]) ? $item['study_year_id'] : null;
        } elseif (isset($item['level']) && is_int($item['level'])) {
            $found = array_search($item['level'], $levels, true);
            $studyYearId = $found === false ? null : (int) $found;
        }
        $level = $studyYearId === null ? null : $levels[$studyYearId];

        $subjectId = isset($item['subject_id']) && is_int($item['subject_id']) ? $item['subject_id'] : null;
        $subject = $subjectId === null ? null : $subjects->get($subjectId);
        $type = $item['enrollment_type'] ?? null;
        $typeOk = is_string($type) && isset(self::TYPE_LABELS[$type]);

        $cell = 'المستوى ' . ($level ?? '؟') . ' › ' . ($subject->default_name ?? 'مقرر غير معروف') . ' › ' . ($typeOk ? self::TYPE_LABELS[$type] : 'صفة قيد غير معروفة');

        if ($studyYearId === null) {
            $ok = false;
            $this->add($index, isset($item['study_year_id']) ? 'study_year_id' : 'level', 'LEVEL_UNKNOWN', 'المستوى غير معروف.', $cell);
        }
        if ($subject === null) {
            $ok = false;
            $this->add($index, 'subject_id', 'SUBJECT_UNKNOWN', 'المقرر غير موجود في الكتالوج.', $cell);
        } elseif ($studyYearId !== null && (int) $subject->study_year_id !== $studyYearId) {
            $ok = false;
            $this->add($index, 'subject_id', 'SUBJECT_LEVEL_MISMATCH', 'المقرر لا يتبع هذا المستوى في الكتالوج.', $cell);
        }
        if (! $typeOk) {
            $ok = false;
            $this->add($index, 'enrollment_type', 'ENROLLMENT_TYPE_INVALID', 'صفة القيد يجب أن تكون نظامي أو انتساب.', $cell);
        }

        if ($ok) {
            $signature = "{$studyYearId}|{$subjectId}|{$type}";
            if (isset($seen[$signature])) {
                $ok = false;
                $this->add($index, 'subject_id', 'DUPLICATE_RULE_KEY', 'القاعدة مكررة في الدفعة نفسها (الصف رقم ' . ($seen[$signature] + 1) . ').', $cell);
            } else {
                $seen[$signature] = $index;
            }
        }

        return ['ok' => $ok, 'cell' => $cell, 'study_year_id' => $studyYearId, 'subject_id' => $subject ? $subjectId : null, 'type' => $typeOk ? $type : null];
    }

    private function field(int $index, string $field, mixed $value, string $cell): void
    {
        $cellOf = $this->cell($cell, $field);
        if ($value === null) {
            if (! in_array($field, self::NULLABLE, true) && $field !== 'notes') {
                $this->add($index, $field, 'VALUE_REQUIRED', 'القيمة مطلوبة.', $cellOf);
            }

            return;
        }
        if (in_array($field, self::DECIMALS, true)) {
            if (! is_int($value) && ! is_float($value) && ! (is_string($value) && is_numeric($value))) {
                $this->add($index, $field, 'NUMBER_INVALID', 'القيمة يجب أن تكون رقماً.', $cellOf);
            } elseif ((float) $value < 0) {
                $this->add($index, $field, 'NEGATIVE_VALUE', 'القيمة لا يجوز أن تكون سالبة.', $cellOf);
            } elseif ((float) $value > self::DECIMAL_CEILING) {
                $this->add($index, $field, 'VALUE_TOO_LARGE', 'القيمة أكبر من الحد المسموح.', $cellOf);
            }
        } elseif ($field === 'exam_min_percent_bp') {
            if (! is_int($value) || $value < 0 || $value > 10000) {
                $this->add($index, $field, 'PERCENT_INVALID', 'النسبة يجب أن تكون عدداً صحيحاً بين 0 و10000 نقطة أساس.', $cellOf);
            }
        } elseif (in_array($field, self::BOOLEANS, true)) {
            if (! is_bool($value)) {
                $this->add($index, $field, 'BOOLEAN_INVALID', 'القيمة يجب أن تكون نعم أو لا.', $cellOf);
            }
        } elseif (isset(self::ENUMS[$field])) {
            if (! in_array($value, self::ENUMS[$field], true)) {
                $this->add($index, $field, 'ENUM_INVALID', 'القيمة غير مسموحة؛ الخيارات: ' . implode('، ', self::ENUMS[$field]) . '.', $cellOf);
            }
        } elseif ($field === 'terms') {
            $this->terms($index, $value, $cellOf);
        } elseif ($field === 'notes' && ! is_string($value)) {
            $this->add($index, $field, 'TEXT_INVALID', 'الملاحظات يجب أن تكون نصاً.', $cellOf);
        }
    }

    private function terms(int $index, mixed $terms, string $cell): void
    {
        if (! is_array($terms) || $terms === [] || ! array_is_list($terms)) {
            $this->add($index, 'terms', 'TERMS_INVALID', 'يجب تحديد فترة واحدة على الأقل.', $cell);

            return;
        }
        $keys = [];
        foreach ($terms as $i => $term) {
            $path = "terms.{$i}";
            if (! is_array($term)) {
                $this->add($index, $path, 'TERMS_INVALID', 'الفترة يجب أن تكون كائناً.', $cell);

                continue;
            }
            foreach (array_keys($term) as $name) {
                if (! in_array($name, self::TERM_FIELDS, true)) {
                    $this->add($index, "{$path}.{$name}", 'UNKNOWN_FIELD', "حقل غير معروف في الفترة: {$name}", $cell);
                }
            }
            $key = $term['key'] ?? null;
            if (! is_string($key) || preg_match('/^[A-Z0-9_]{1,12}$/', $key) !== 1) {
                $this->add($index, "{$path}.key", 'TERM_KEY_INVALID', 'مفتاح الفترة حروف لاتينية كبيرة وأرقام (حتى 12 خانة).', $cell);
            } elseif (in_array($key, $keys, true)) {
                $this->add($index, "{$path}.key", 'TERM_KEY_DUPLICATE', 'مفتاح الفترة مكرر.', $cell);
            } else {
                $keys[] = $key;
            }
            if (! in_array($term['kind'] ?? null, self::TERM_KINDS, true)) {
                $this->add($index, "{$path}.kind", 'TERM_KIND_INVALID', 'نوع الفترة غير معروف.', $cell);
            }
            if (isset($term['label']) && (! is_string($term['label']) || mb_strlen($term['label']) > self::LABEL_MAX)) {
                $this->add($index, "{$path}.label", 'TERM_LABEL_INVALID', 'عنوان الفترة نص قصير.', $cell);
            }
            foreach (self::TERM_NUMBERS as $name) {
                $value = $term[$name] ?? null;
                if ($value !== null && ((! is_int($value) && ! is_float($value) && ! (is_string($value) && is_numeric($value))) || (float) $value < 0)) {
                    $this->add($index, "{$path}.{$name}", 'NUMBER_INVALID', 'القيمة يجب أن تكون رقماً غير سالب.', $cell);
                }
            }
        }
    }

    /** Checks that need the merged state of the rule (stored values overlaid with the incoming ones). */
    private function cross(int $index, array $item, ?object $existing, string $cell): void
    {
        $value = function (string $field) use ($item, $existing) {
            return array_key_exists($field, $item) ? $item[$field] : ($existing->{$field} ?? null);
        };
        $min = $value('min_mark');
        $max = $value('max_mark');
        if (is_numeric($min) && is_numeric($max) && (float) $min > (float) $max) {
            $this->add($index, 'min_mark', 'MIN_GT_MAX', 'الدرجة الصغرى لا يجوز أن تتجاوز الكبرى.', $this->cell($cell, 'min_mark'));
        }
        if ($value('exam_min_mode') === 'PERCENT' && $value('exam_min_percent_bp') === null && (array_key_exists('exam_min_mode', $item) || array_key_exists('exam_min_percent_bp', $item))) {
            $this->add($index, 'exam_min_percent_bp', 'EXAM_MIN_PERCENT_REQUIRED', 'حد الامتحان بالنسبة يتطلب نسبة محددة.', $this->cell($cell, 'exam_min_percent_bp'));
        }
    }

    private function cell(string $cell, string $field): string
    {
        $root = explode('.', $field)[0];

        return $cell . ' › ' . (self::FIELD_LABELS[$root] ?? $root);
    }

    private function add(int $index, string $field, string $code, string $message, string $cell): void
    {
        $this->errors[] = ['severity' => Violation::ERROR, 'path' => "rules.{$index}.{$field}", 'code' => $code, 'message' => $message, 'cell' => $cell];
    }
}
