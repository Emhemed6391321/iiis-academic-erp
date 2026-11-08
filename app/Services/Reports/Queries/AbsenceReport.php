<?php

namespace App\Services\Reports\Queries;

use App\Models\User;
use App\Support\AcademicLabels;
use App\Services\Reports\Rate;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportResult;
use App\Services\Reports\Sources\MarksSource;
use Illuminate\Support\Facades\DB;

/**
 * US6: absence by subject (and branch for central users). Counts only; student names appear on the drill-down (`with_names=1`,
 * one branch + year), which is a NAMED list: exporting or printing it is audited first (FR-022).
 */
class AbsenceReport implements ReportQuery
{
    private const KIND = ['ABSENT_EXCUSED' => 'غياب بعذر', 'ABSENT_UNEXCUSED' => 'غياب بدون عذر'];

    public function __construct(private readonly MarksSource $marks) {}

    public function run(array $filters, User $user): ReportResult
    {
        return ($filters['with_names'] ?? false) ? $this->named($filters, $user) : $this->counts($filters, $user);
    }

    private function counts(array $filters, User $user): ReportResult
    {
        $byBranch = $user->hasGlobalAccessScope() && ($filters['branch_id'] ?? null) === null;
        $q = $this->marks->marks($filters, $user)->where('marks.entry_status', '!=', 'EMPTY');
        $select = 'mark_sheets.subject_id as subject_id, ' . ($byBranch ? 'mark_sheets.branch_id as branch_id, ' : '')
            . "count(*) as entered, sum(case when marks.entry_status = 'ABSENT_EXCUSED' then 1 else 0 end) as excused, "
            . "sum(case when marks.entry_status = 'ABSENT_UNEXCUSED' then 1 else 0 end) as unexcused";
        $raw = $q->selectRaw($select)->groupBy('mark_sheets.subject_id')->when($byBranch, fn ($g) => $g->groupBy('mark_sheets.branch_id'))->get();

        $subjects = $this->marks->subjectNames((int) $filters['academic_year_id']);
        $branches = $this->marks->branchNames();
        $rows = $raw->map(function ($r) use ($subjects, $branches, $byBranch) {
            $absent = (int) $r->excused + (int) $r->unexcused;

            return ['subject' => $subjects[$r->subject_id] ?? '-'] + ($byBranch ? ['branch' => $branches[$r->branch_id] ?? '-', 'branch_id' => (int) $r->branch_id] : [])
                + ['entered' => (int) $r->entered, 'absent_excused' => (int) $r->excused, 'absent_unexcused' => (int) $r->unexcused, 'absent' => $absent, 'absent_pct' => Rate::pct($absent, (int) $r->entered)];
        })->sortBy(fn ($r) => [$r['subject'], $r['branch'] ?? ''])->values()->all();

        $t = ['entered' => array_sum(array_column($rows, 'entered')), 'absent_excused' => array_sum(array_column($rows, 'absent_excused')), 'absent_unexcused' => array_sum(array_column($rows, 'absent_unexcused'))];
        $t['absent'] = $t['absent_excused'] + $t['absent_unexcused'];
        $t['absent_pct'] = Rate::pct($t['absent'], $t['entered']);

        return new ReportResult('admin.absence', 'تقرير الغياب', [
            ['key' => 'subject', 'label' => 'المقرر'], ...($byBranch ? [['key' => 'branch', 'label' => 'الفرع']] : []),
            ['key' => 'entered', 'label' => 'الدرجات المرصودة', 'type' => 'int'], ['key' => 'absent_excused', 'label' => 'غياب بعذر', 'type' => 'int'],
            ['key' => 'absent_unexcused', 'label' => 'غياب بدون عذر', 'type' => 'int'], ['key' => 'absent', 'label' => 'إجمالي الغياب', 'type' => 'int'],
            ['key' => 'absent_pct', 'label' => 'نسبة الغياب', 'type' => 'pct'],
        ], $rows, $t, $this->marks->meta($filters, ['notes' => ['الأرقام من كشوف الدرجات الحالية (قبل الاعتماد وبعده)؛ الأسماء في التفصيل الاسمي فقط.']]));
    }

    private function named(array $filters, User $user): ReportResult
    {
        $this->marks->requireBranch($filters, $user);
        $q = $this->marks->marks($filters, $user)->whereIn('marks.entry_status', MarksSource::ABSENT);
        [$page, $per, $offset] = $this->marks->paging($filters);
        $total = (clone $q)->count();
        $raw = $q->orderBy('mark_sheets.subject_id')->orderBy('marks.enrollment_id')->orderBy('marks.id')->offset($offset)->limit($per)
            ->get(['marks.enrollment_id', 'marks.entry_status', 'mark_sheets.subject_id', 'mark_sheets.period_key']);

        $people = $this->marks->people($raw->pluck('enrollment_id')->all());
        $subjects = $this->marks->subjectNames((int) $filters['academic_year_id']);
        $periods = $this->marks->periodTitles((int) $filters['academic_year_id']);
        $rows = $raw->map(fn ($r, $i) => [
            'serial' => $offset + $i + 1, 'student_name' => $people[$r->enrollment_id]['name'] ?? null, 'academic_number' => $people[$r->enrollment_id]['academic_number'] ?? null,
            'subject' => $subjects[$r->subject_id] ?? '-', 'period' => $periods[$r->period_key] ?? AcademicLabels::period($r->period_key), 'kind' => self::KIND[$r->entry_status] ?? '-',
        ])->all();

        return new ReportResult('admin.absence', 'تقرير الغياب (بالأسماء)', [
            ['key' => 'serial', 'label' => 'م', 'type' => 'int'], ['key' => 'student_name', 'label' => 'اسم الطالب'], ['key' => 'academic_number', 'label' => 'الرقم الأكاديمي'],
            ['key' => 'subject', 'label' => 'المقرر'], ['key' => 'period', 'label' => 'الفترة'], ['key' => 'kind', 'label' => 'نوع الغياب'],
        ], $rows, ['count' => $total], $this->marks->meta($filters), $this->marks->pagination($page, $per, $total));
    }
}
