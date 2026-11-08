<?php

namespace App\Services\Reports\Queries;

use App\Models\AcademicYear;
use App\Models\User;
use App\Services\Reports\AggregateSource;
use App\Services\Reports\Rate;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportResult;

/**
 * US1: pass / fail comparison between branches (`branches`) and between academic years (`years`), from the centrally approved
 * aggregates. PRELIMINARY rows (central users with reports.view_preliminary, on request) are listed apart, marked, and kept out of
 * the official totals. `pass_pct` = passed / (passed + failed + absent); a zero denominator is `null` with `na: true`.
 */
class ComparisonReport implements ReportQuery
{
    public function __construct(private readonly AggregateSource $source, private readonly string $variant = 'branches') {}

    public function run(array $filters, User $user): ReportResult
    {
        return $this->variant === 'years' ? $this->years($filters, $user) : $this->branches($filters, $user);
    }

    private function branches(array $filters, User $user): ReportResult
    {
        $years = $this->source->years($filters);
        $names = $this->source->branchNames();
        $raw = $this->source->students($filters, $user, $years)
            ->selectRaw('branch_id, approval_state, ' . Rate::outcomeSql())->groupBy('branch_id', 'approval_state')->get();

        $rows = $raw->map(fn ($r) => $this->row($r, ['branch_id' => (int) $r->branch_id, 'branch' => $names[$r->branch_id] ?? '-']))
            ->sortBy(fn ($r) => [$r['branch'], $r['state'] === 'APPROVED' ? 0 : 1])->values()->all();

        return new ReportResult('comparison.branches', 'مقارنة النجاح والرسوب بين الفروع', [
            ['key' => 'branch', 'label' => 'الفرع'], ['key' => 'students', 'label' => 'الطلبة', 'type' => 'int'],
            ['key' => 'passed', 'label' => 'الناجحون', 'type' => 'int'], ['key' => 'failed', 'label' => 'الراسبون', 'type' => 'int'],
            ['key' => 'absent', 'label' => 'الغائبون', 'type' => 'int'], ['key' => 'pass_pct', 'label' => 'نسبة النجاح', 'type' => 'pct'],
        ], $rows, $this->totals($rows), $this->source->meta($filters, $user, $years, ['notes' => $this->notes()]));
    }

    private function years(array $filters, User $user): ReportResult
    {
        $years = $this->source->years($filters, false);
        $labels = AcademicYear::query()->whereIn('id', $years)->orderBy('start_date')->pluck('name', 'id')->all();
        $order = array_flip(array_keys($labels));
        $raw = $this->source->students($filters, $user, $years)
            ->selectRaw('academic_year_id, approval_state, ' . Rate::outcomeSql())->groupBy('academic_year_id', 'approval_state')->get();

        $rows = $raw->map(fn ($r) => $this->row($r, ['academic_year_id' => (int) $r->academic_year_id, 'year' => $labels[$r->academic_year_id] ?? '-']))
            ->sortBy(fn ($r) => [$order[$r['academic_year_id']] ?? 0, $r['state'] === 'APPROVED' ? 0 : 1])->values()->all();

        $previous = null; // difference against the previous year that has an OFFICIAL rate
        foreach ($rows as &$r) {
            $r['diff_vs_previous'] = null;
            if ($r['state'] === 'APPROVED') {
                $r['diff_vs_previous'] = ($previous !== null && $r['pass_pct'] !== null) ? round($r['pass_pct'] - $previous, 2) : null;
                $previous = $r['pass_pct'] ?? $previous;
            }
        }
        unset($r);

        return new ReportResult('comparison.years', 'مقارنة النجاح والرسوب بين الأعوام', [
            ['key' => 'year', 'label' => 'العام الدراسي'], ['key' => 'students', 'label' => 'الطلبة', 'type' => 'int'],
            ['key' => 'passed', 'label' => 'الناجحون', 'type' => 'int'], ['key' => 'failed', 'label' => 'الراسبون', 'type' => 'int'],
            ['key' => 'absent', 'label' => 'الغائبون', 'type' => 'int'], ['key' => 'pass_pct', 'label' => 'نسبة النجاح', 'type' => 'pct'],
            ['key' => 'diff_vs_previous', 'label' => 'الفرق عن العام السابق', 'type' => 'pct'],
        ], $rows, $this->totals($rows), $this->source->meta($filters, $user, $years, ['notes' => $this->notes()]));
    }

    /** @param  array<string, mixed>  $extra */
    private function row(object $r, array $extra): array
    {
        $pct = Rate::passRate((int) $r->passed, (int) $r->failed, (int) $r->absent);

        return $extra + [
            'students' => (int) $r->students, 'passed' => (int) $r->passed, 'failed' => (int) $r->failed, 'absent' => (int) $r->absent,
            'pass_pct' => $pct, 'na' => $pct === null, 'state' => $r->approval_state,
        ];
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function totals(array $rows): array
    {
        $official = array_filter($rows, fn ($r) => $r['state'] === 'APPROVED');
        $t = ['students' => 0, 'passed' => 0, 'failed' => 0, 'absent' => 0];
        foreach ($official as $r) {
            foreach (array_keys($t) as $k) {
                $t[$k] += $r[$k];
            }
        }
        $t['pass_pct'] = Rate::passRate($t['passed'], $t['failed'], $t['absent']);
        $t['na'] = $t['pass_pct'] === null;

        return $t;
    }

    /** @return list<string> */
    private function notes(): array
    {
        return ['نسبة النجاح = الناجحون ÷ (الناجحون + الراسبون + الغائبون)؛ لا تدخل في المقام حالات الغياب بعذر والمنقولون ومن ينتظر دوراً لاحقاً.'];
    }
}
