<?php

namespace App\Services\Reports\Queries;

use App\Exceptions\Reports\ReportException;
use App\Models\User;
use App\Support\AcademicLabels;
use App\Services\Reports\ReportConfig;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportResult;
use App\Services\Reports\Sources\MarksSource;

/**
 * US6 (client decision C-20): a mark is an outlier when |mark% - average of the student's OTHER subjects%| exceeds the configured
 * threshold (report_settings.outlier_threshold, default 30), compared inside the same period, component and round. Needs a branch
 * and a year (else 422). The marks are streamed ordered by student and processed one student at a time, so memory stays flat.
 * Percent = recorded value / the cell's own maximum; empty, absent and zero-maximum cells are ignored.
 */
class OutlierReport implements ReportQuery
{
    public function __construct(private readonly MarksSource $marks) {}

    public function run(array $filters, User $user): ReportResult
    {
        if (($filters['academic_year_id'] ?? null) === null) {
            throw ReportException::validation('academic_year_id', 'حدّد العام الدراسي.');
        }
        $this->marks->requireBranch($filters, $user);
        $threshold = ReportConfig::outlierThreshold();

        $cursor = $this->marks->marks($filters, $user)->where('marks.entry_status', 'VALUE')->where('marks.max_value', '>', 0)
            ->orderBy('marks.enrollment_id')->orderBy('marks.id')
            ->cursor(['marks.enrollment_id', 'marks.raw_value', 'marks.max_value', 'mark_sheets.subject_id', 'mark_sheets.period_key', 'mark_sheets.component', 'mark_sheets.round']);

        $found = [];
        $buffer = [];
        $current = null;
        $flush = function () use (&$buffer, &$found, $threshold): void {
            $groups = [];
            foreach ($buffer as $m) {
                $groups[$m['period'] . '|' . $m['component'] . '|' . $m['round']][] = $m;
            }
            foreach ($groups as $group) {
                $n = count($group);
                if ($n < 2) {
                    continue;
                }
                $sum = array_sum(array_column($group, 'pct'));
                foreach ($group as $m) {
                    $others = ($sum - $m['pct']) / ($n - 1);
                    if (abs($m['pct'] - $others) > $threshold) {
                        $found[] = $m + ['others' => round($others, 2), 'diff' => round($m['pct'] - $others, 2)];
                    }
                }
            }
            $buffer = [];
        };
        foreach ($cursor as $r) {
            if ($current !== null && $current !== $r->enrollment_id) {
                $flush();
            }
            $current = $r->enrollment_id;
            $buffer[] = ['enrollment_id' => (int) $r->enrollment_id, 'subject_id' => (int) $r->subject_id, 'period' => $r->period_key, 'component' => $r->component, 'round' => $r->round,
                'pct' => round((float) $r->raw_value * 100 / (float) $r->max_value, 2)];
        }
        $flush();

        usort($found, fn ($a, $b) => [-1 * abs($a['diff']), $a['enrollment_id']] <=> [-1 * abs($b['diff']), $b['enrollment_id']]);
        $total = count($found);
        [$page, $per, $offset] = $this->marks->paging($filters);
        $slice = array_slice($found, $offset, $per);

        $year = (int) $filters['academic_year_id'];
        $people = $this->marks->people(array_column($slice, 'enrollment_id'));
        $subjects = $this->marks->subjectNames($year);
        $periods = $this->marks->periodTitles($year);
        $rows = [];
        foreach ($slice as $i => $m) {
            $rows[] = [
                'serial' => $offset + $i + 1, 'student_name' => $people[$m['enrollment_id']]['name'] ?? null, 'academic_number' => $people[$m['enrollment_id']]['academic_number'] ?? null,
                'subject' => $subjects[$m['subject_id']] ?? '-', 'period' => $periods[$m['period']] ?? AcademicLabels::period($m['period']),
                'mark_pct' => $m['pct'], 'others_pct' => $m['others'], 'diff' => $m['diff'],
            ];
        }

        return new ReportResult('admin.outliers', 'الدرجات الشاذة', [
            ['key' => 'serial', 'label' => 'م', 'type' => 'int'], ['key' => 'student_name', 'label' => 'اسم الطالب'], ['key' => 'academic_number', 'label' => 'الرقم الأكاديمي'],
            ['key' => 'subject', 'label' => 'المقرر'], ['key' => 'period', 'label' => 'الفترة'], ['key' => 'mark_pct', 'label' => 'نسبة الدرجة', 'type' => 'pct'],
            ['key' => 'others_pct', 'label' => 'متوسط بقية المقررات', 'type' => 'pct'], ['key' => 'diff', 'label' => 'الفرق', 'type' => 'num'],
        ], $rows, ['count' => $total], $this->marks->meta($filters, ['threshold' => $threshold, 'notes' => ["الدرجة شاذة عندما يزيد فرقها عن متوسط بقية مقررات الطالب في الفترة نفسها على {$threshold} نقطة مئوية (إعداد قابل للتعديل)."]]), $this->marks->pagination($page, $per, $total));
    }
}
