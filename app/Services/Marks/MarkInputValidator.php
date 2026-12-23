<?php

namespace App\Services\Marks;

use App\Exceptions\Marks\InvalidMarkInput;
use App\Models\Marks\Mark;

/**
 * Pure validation of one cell of a save batch (no database, no framework state): shape, status rules, whole
 * numbers only (owner 2026-12-23), never negative, and the frozen maximum. Derived values (total, percentage, grade, result) are never accepted.
 */
class MarkInputValidator
{
    public const MAX_CELLS = 200;

    public const DERIVED_KEYS = ['total', 'percentage', 'percent', 'grade', 'result', 'total_mark', 'band', 'passed', 'outcome'];

    /** @return string[] the derived keys present at the top level of the array */
    public function derivedKeys(array $payload): array
    {
        return array_values(array_intersect(self::DERIVED_KEYS, array_keys($payload)));
    }

    /**
     * @param  array<string, mixed>  $cell
     * @return array{status: string, value: ?string}  value as a two-decimal string, null when the status holds no value
     *
     * @throws InvalidMarkInput
     */
    public function normalise(array $cell): array
    {
        if ($this->derivedKeys($cell) !== []) {
            throw new InvalidMarkInput('لا يُقبل إدخال قيمة محسوبة (المجموع أو النسبة أو التقدير أو النتيجة)؛ تُحسب تلقائياً من القواعد.', InvalidMarkInput::DERIVED);
        }

        $version = $cell['expected_version'] ?? null;
        if (! is_int($version) && ! (is_string($version) && ctype_digit($version))) {
            throw new InvalidMarkInput('رقم نسخة الخانة مطلوب.');
        }
        if ((int) $version < 1) {
            throw new InvalidMarkInput('رقم نسخة الخانة غير صالح.');
        }

        $hasValue = array_key_exists('value', $cell) && $cell['value'] !== null;
        $status = $cell['status'] ?? ($hasValue ? Mark::VALUE : Mark::EMPTY);
        if (! is_string($status) || ! in_array($status, Mark::ENTRY_STATUSES, true)) {
            throw new InvalidMarkInput('حالة الرصد غير معروفة.');
        }

        if ($status !== Mark::VALUE) {
            if ($hasValue) {
                throw new InvalidMarkInput('لا تُسجَّل درجة مع هذه الحالة (غياب أو غش أو خانة فارغة).');
            }

            return ['status' => $status, 'value' => null];
        }
        if (! $hasValue) {
            throw new InvalidMarkInput('أدخل الدرجة أو اختر حالة أخرى.');
        }

        return ['status' => Mark::VALUE, 'value' => $this->wholeNumber($cell['value'])];
    }

    /**
     * @param  bool  $ruleRequired  false only for imported history, whose cells never carry a limit
     *
     * @throws InvalidMarkInput when the value exceeds the frozen maximum, or the cell has no maximum because the year has no rule for it
     */
    public function assertWithinMax(string $value, ?string $max, bool $ruleRequired = true): void
    {
        if ($max === null) {
            if ($ruleRequired) {
                throw new InvalidMarkInput(self::NO_RULE_MESSAGE);
            }

            return;
        }
        if ($this->hundredths($value) > $this->hundredths($max)) {
            $shown = rtrim(rtrim(number_format((float) $max, 2, '.', ''), '0'), '.');

            throw new InvalidMarkInput("الدرجة المدخلة أكبر من الحد الأعلى المسموح ({$shown}).", InvalidMarkInput::LIMIT_EXCEEDED);
        }
    }

    public const NO_RULE_MESSAGE = 'لا توجد قاعدة لصفة قيد هذا الطالب في قواعد هذا العام؛ لا تُرصد له درجة.';

    public const WHOLE_MESSAGE = 'الدرجة يجب أن تكون رقماً صحيحاً بلا كسور.';

    /** "28", 28 and "28.00" are the whole number 28; stored as "28.00" */
    private function wholeNumber(mixed $raw): string
    {
        if (is_int($raw) || is_float($raw)) {
            $text = is_float($raw) ? rtrim(rtrim(sprintf('%.10F', $raw), '0'), '.') : (string) $raw;
        } elseif (is_string($raw)) {
            $text = trim($raw);
        } else {
            throw new InvalidMarkInput(self::WHOLE_MESSAGE);
        }
        if (! preg_match('/^(\d+)(?:\.0*)?$/D', $text, $m)) {
            throw new InvalidMarkInput(self::WHOLE_MESSAGE);
        }

        return $m[1] . '.00';
    }

    private function hundredths(string $value): int
    {
        [$int, $frac] = array_pad(explode('.', $value, 2), 2, '0');

        return (int) $int * 100 + (int) str_pad(substr($frac, 0, 2), 2, '0');
    }
}
