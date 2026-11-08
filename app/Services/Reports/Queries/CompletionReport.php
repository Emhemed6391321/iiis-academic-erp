<?php

namespace App\Services\Reports\Queries;

use App\Models\User;
use App\Support\AcademicLabels;
use App\Services\Reports\Rate;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportResult;
use App\Services\Reports\Sources\MarksSource;

/**
 * US6: how complete the mark entry is, per branch (central) and assessment period (operational_windows.period_key) and subject:
 * sheets created, still being entered, approved by the branch, approved centrally. Counts only; no student data.
 */
class CompletionReport implements ReportQuery
{
    public function __construct(private readonly MarksSource $marks) {}

    public function run(array $filters, User $user): ReportResult
    {
        $byBranch = $user->hasGlobalAccessScope() && ($filters['branch_id'] ?? null) === null;
        $raw = $this->marks->sheets($filters, $user)
            ->selectRaw(($byBranch ? 'mark_sheets.branch_id as branch_id, ' : '') . 'mark_sheets.period_key as period_key, mark_sheets.subject_id as subject_id, '
                . "count(*) as sheets, sum(case when mark_sheets.status in ('draft','returned') then 1 else 0 end) as open_sheets, "
                . "sum(case when mark_sheets.status = 'branch_approved' then 1 else 0 end) as branch_approved, "
                . "sum(case when mark_sheets.status = 'central_approved' then 1 else 0 end) as central_approved")
            ->groupBy('mark_sheets.period_key', 'mark_sheets.subject_id')->when($byBranch, fn ($g) => $g->groupBy('mark_sheets.branch_id'))->get();

        $year = (int) $filters['academic_year_id'];
        $subjects = $this->marks->subjectNames($year);
        $periods = $this->marks->periodTitles($year);
        $branches = $this->marks->branchNames();

        $rows = $raw->map(function ($r) use ($subjects, $periods, $branches, $byBranch) {
            $done = (int) $r->branch_approved + (int) $r->central_approved;

            return ($byBranch ? ['branch' => $branches[$r->branch_id] ?? '-'] : []) + [
                'period' => $periods[$r->period_key] ?? AcademicLabels::period($r->period_key), 'subject' => $subjects[$r->subject_id] ?? '-', 'sheets' => (int) $r->sheets,
                'open' => (int) $r->open_sheets, 'branch_approved' => (int) $r->branch_approved, 'central_approved' => (int) $r->central_approved,
                'completion_pct' => Rate::pct($done, (int) $r->sheets), 'na' => (int) $r->sheets === 0,
            ];
        })->sortBy(fn ($r) => [$r['branch'] ?? '', $r['period'], $r['subject']])->values()->all();

        $sum = fn (string $k) => array_sum(array_column($rows, $k));
        $t = ['sheets' => $sum('sheets'), 'open' => $sum('open'), 'branch_approved' => $sum('branch_approved'), 'central_approved' => $sum('central_approved')];
        $t['completion_pct'] = Rate::pct($t['branch_approved'] + $t['central_approved'], $t['sheets']);

        return new ReportResult('admin.completion', 'اكتمال رصد الدرجات', [
            ...($byBranch ? [['key' => 'branch', 'label' => 'الفرع']] : []), ['key' => 'period', 'label' => 'الفترة'], ['key' => 'subject', 'label' => 'المقرر'],
            ['key' => 'sheets', 'label' => 'الكشوف', 'type' => 'int'], ['key' => 'open', 'label' => 'قيد الرصد', 'type' => 'int'],
            ['key' => 'branch_approved', 'label' => 'معتمد من الفرع', 'type' => 'int'], ['key' => 'central_approved', 'label' => 'معتمد مركزياً', 'type' => 'int'],
            ['key' => 'completion_pct', 'label' => 'نسبة الاكتمال', 'type' => 'pct'],
        ], $rows, $t, $this->marks->meta($filters, ['notes' => ['نسبة الاكتمال = الكشوف المعتمدة من الفرع أو مركزياً ÷ كل الكشوف.']]));
    }
}
