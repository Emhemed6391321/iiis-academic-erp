<?php

namespace App\Services\Reports\Exporters;

use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\StudyYear;
use App\Models\User;
use App\Models\Subject;
use App\Services\Reports\ReportLabels;
use App\Services\Reports\ReportResult;
use App\Services\Results\ResultLabels;

/**
 * ONE flattening of a ReportResult (columns + rows + totals + meta) shared by the Excel file, the PDF and the printable page, so
 * the numbers on screen, in the file and on paper can never differ (SC-005). Numbers stay real numbers for Excel (percentages to two
 * decimals); the text forms are used for paper. A zero denominator reads «لا ينطبق», never 0.
 */
final class ReportTable
{
    public const NOT_APPLICABLE = 'لا ينطبق';

    /** @return list<string> header cells (a «الحالة» column is added when any row carries an approval state, as on screen) */
    public static function header(ReportResult $r): array
    {
        $cells = array_map(fn ($c) => (string) $c['label'], $r->columns);
        if (self::hasState($r)) {
            $cells[] = 'الحالة';
        }

        return $cells;
    }

    /** @return list<list<int|float|string>> */
    public static function rows(ReportResult $r, bool $text = false): array
    {
        $out = [];
        foreach ($r->rows as $row) {
            $line = [];
            foreach ($r->columns as $c) {
                $line[] = self::cell($row[$c['key']] ?? null, $c['type'] ?? null, $text);
            }
            if (self::hasState($r)) {
                $line[] = ReportLabels::approval($row['state'] ?? null);
            }
            $out[] = $line;
        }

        return $out;
    }

    /** @return ?list<int|float|string> */
    public static function totals(ReportResult $r, bool $text = false): ?array
    {
        $t = $r->totals;
        if ($t === [] || count(array_intersect(array_keys($t), array_column($r->columns, 'key'))) === 0) {
            return null;
        }
        $line = [];
        foreach ($r->columns as $i => $c) {
            $line[] = $i === 0 ? 'المجموع' : (array_key_exists($c['key'], $t) ? self::cell($t[$c['key']], $c['type'] ?? null, $text) : '');
        }
        if (self::hasState($r)) {
            $line[] = '';
        }

        return $line;
    }

    public static function cell(mixed $value, ?string $type, bool $text): int|float|string
    {
        if ($type === 'pct') {
            if ($value === null) {
                return self::NOT_APPLICABLE;
            }

            return $text ? number_format((float) $value, 2) . '%' : round((float) $value, 2);
        }
        if ($value === null || $value === '') {
            return $text ? '-' : '';
        }
        if ($type === 'int') {
            return is_numeric($value) ? (int) $value : (string) $value;
        }
        if ($type === 'num') {
            return is_numeric($value) ? ($text ? number_format((float) $value, 2) : round((float) $value, 2)) : (string) $value;
        }
        if (is_bool($value)) {
            return $value ? 'نعم' : 'لا';
        }

        return is_scalar($value) ? (is_int($value) || is_float($value) ? $value : (string) $value) : (string) json_encode($value);
    }

    public static function hasState(ReportResult $r): bool
    {
        foreach ($r->rows as $row) {
            if (isset($row['state'])) {
                return true;
            }
        }

        return false;
    }

    /** Readable one-line description of the filters applied (ids turned into names, no raw codes). */
    public static function filtersLine(array $filters): string
    {
        $parts = [];
        foreach ($filters as $key => $value) {
            if ($value === null || $value === '' || $value === false) {
                continue;
            }
            $text = match ($key) {
                'academic_year_id' => 'العام: ' . (AcademicYear::query()->whereKey($value)->value('name') ?? $value),
                'year_from' => 'من عام: ' . (AcademicYear::query()->whereKey($value)->value('name') ?? $value),
                'year_to' => 'إلى عام: ' . (AcademicYear::query()->whereKey($value)->value('name') ?? $value),
                'branch_id' => 'الفرع: ' . (Branch::query()->whereKey($value)->value('name') ?? $value),
                'study_level_id' => 'المستوى: ' . (StudyYear::query()->whereKey($value)->value('name') ?? $value),
                'subject_id' => 'المقرر: ' . (Subject::query()->whereKey($value)->value('default_name') ?? $value),
                'gender' => $value === 'ALL' ? null : 'الجنس: ' . ReportLabels::gender((string) $value),
                'round' => 'الدور: ' . ResultLabels::round((string) $value),
                'include_preliminary' => 'تتضمن الأرقام الأولية',
                'enrollment_type' => 'صفة القيد: ' . ResultLabels::enrollmentType((string) $value),
                'with_names' => 'بالأسماء',
                'min_failed' => 'الحد الأدنى للمقررات الراسب فيها: ' . $value,
                default => null,
            };
            if ($text !== null) {
                $parts[] = $text;
            }
        }

        return $parts === [] ? 'بلا مرشحات' : implode(' - ', $parts);
    }

    /** The approval / freshness line of the file header (FR-020). */
    public static function approvalLine(ReportResult $r): string
    {
        $m = $r->meta;
        $asOf = ! empty($m['data_as_of']) ? \Illuminate\Support\Carbon::parse($m['data_as_of'])->format('Y-m-d H:i') : 'غير متاح';
        $line = 'آخر تحديث للبيانات: ' . $asOf;
        if (isset($m['approval'])) {
            $line .= ' - فروع غير معتمدة: ' . (int) ($m['approval']['unapproved_branches'] ?? 0);
            if (! empty($m['approval']['unapproved_names'])) {
                $line .= ' (' . implode('، ', $m['approval']['unapproved_names']) . ')';
            }
        }
        if (! empty($m['includes_preliminary'])) {
            $line .= ' - تتضمن أرقاماً أولية غير داخلة في المجاميع الرسمية';
        }
        if (! empty($m['is_partial'])) {
            $line .= ' - بيانات جزئية';
        }

        return $line;
    }

    /** @return list<string> the five fixed header lines of every export (title, filters, generated at, generated by, freshness / approval) */
    public static function metaLines(ReportResult $r, User $user): array
    {
        return [
            $r->title,
            'المرشحات: ' . self::filtersLine((array) ($r->meta['filters'] ?? [])),
            'تاريخ التوليد: ' . now()->format('Y-m-d H:i'),
            'المنفِّذ: ' . $user->name,
            self::approvalLine($r),
        ];
    }

    public static function filename(ReportResult $r, string $ext): string
    {
        $year = isset($r->meta['filters']['academic_year_id']) ? (AcademicYear::query()->whereKey($r->meta['filters']['academic_year_id'])->value('name') ?? '') : '';
        $base = trim(preg_replace('/[\\\\\/:*?"<>|\s]+/u', '_', $r->title . ($year === '' ? '' : '_' . $year)), '_');

        return $base . '_' . now()->format('Ymd-Hi') . '.' . $ext;
    }

    /** @return list<string> notes printed under the table (tie rule, preliminary, partial, formula) */
    public static function notes(ReportResult $r): array
    {
        return array_values(array_filter((array) ($r->meta['notes'] ?? []), 'is_string'));
    }
}
