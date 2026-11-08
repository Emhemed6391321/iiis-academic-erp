<?php

namespace App\Services\Reports\Queries;

use App\Exceptions\Reports\ReportException;
use App\Models\User;
use App\Services\Reports\AggregateSource;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportResult;
use App\Services\Reports\YearReportPolicy;

/**
 * US4: distribution of the grade bands per institute for ONE year. The bands (keys and Arabic labels) are the year policy's,
 * never a literal here. Only students who sat and got a decision (passed or failed) are distributed: absentees, transferred and
 * undecided results have no band (consistent with the K-2 pass rate). Each institute's percentages add to exactly 100.00:
 * the two-decimal rounding residue goes to the largest remainders (ties to the higher band), so the sum never drifts.
 */
class GradeBandReport implements ReportQuery
{
    public function __construct(private readonly AggregateSource $source, private readonly YearReportPolicy $policy) {}

    public function run(array $filters, User $user): ReportResult
    {
        $years = $this->source->years($filters);
        if (count($years) !== 1) {
            throw ReportException::validation('academic_year_id', 'حدّد عاماً دراسياً واحداً لتوزيع التقديرات.');
        }
        $yearId = $years[0];
        $bands = $this->policy->gradeBands($yearId);
        $labels = array_column($bands, 'label', 'key');
        $order = array_flip(array_column($bands, 'key'));

        $raw = $this->source->students($filters, $user, $years)->whereIn('outcome', ['PASSED', 'FAILED'])
            ->selectRaw('branch_id, approval_state, band_code, sum(students_count) as students')->groupBy('branch_id', 'approval_state', 'band_code')->get();

        $names = $this->source->branchNames();
        $groups = [];
        $overall = [];
        foreach ($raw as $r) {
            $key = $r->band_code === 'NONE' || $r->band_code === null ? 'NONE' : $r->band_code;
            $groups[$r->branch_id . '|' . $r->approval_state][$key] = ($groups[$r->branch_id . '|' . $r->approval_state][$key] ?? 0) + (int) $r->students;
            if ($r->approval_state === 'APPROVED') {
                $overall[$key] = ($overall[$key] ?? 0) + (int) $r->students;
            }
        }

        $rows = [];
        foreach ($groups as $groupKey => $counts) {
            [$branchId, $state] = explode('|', $groupKey);
            foreach ($this->distribute($counts, $order) as $band => [$count, $pct]) {
                $rows[] = [
                    'branch_id' => (int) $branchId, 'branch' => $names[(int) $branchId] ?? '-', 'band' => $band, 'band_label' => $labels[$band] ?? 'غير مصنف',
                    'students' => $count, 'pct' => $pct, 'na' => $pct === null, 'state' => $state,
                ];
            }
        }
        usort($rows, fn ($a, $b) => [$a['branch'], $a['state'] === 'APPROVED' ? 0 : 1, $order[$a['band']] ?? 999] <=> [$b['branch'], $b['state'] === 'APPROVED' ? 0 : 1, $order[$b['band']] ?? 999]);

        $overallRows = [];
        foreach ($this->distribute($overall, $order) as $band => [$count, $pct]) {
            $overallRows[] = ['band' => $band, 'band_label' => $labels[$band] ?? 'غير مصنف', 'students' => $count, 'pct' => $pct];
        }
        $total = array_sum($overall);

        return new ReportResult('grade-bands', 'توزيع التقديرات', [
            ['key' => 'branch', 'label' => 'الفرع'], ['key' => 'band_label', 'label' => 'التقدير'],
            ['key' => 'students', 'label' => 'عدد الطلبة', 'type' => 'int'], ['key' => 'pct', 'label' => 'النسبة', 'type' => 'pct'],
        ], $rows, ['students' => $total, 'pct' => $total > 0 ? 100.0 : null, 'na' => $total === 0], $this->source->meta($filters, $user, $years, [
            'overall' => $overallRows,
            'notes' => ['توزع التقديرات على من نال قراراً بالنجاح أو الرسوب فقط؛ الغائبون والمنقولون ومن ينتظر دوراً لاحقاً خارج التوزيع.', 'مجموع نسب كل معهد 100.00 تماماً (يُوزَّع كسر التقريب على أكبر البواقي).']
                + ($this->policy->hasPolicy($yearId) ? [] : [2 => 'لا توجد قواعد منشورة لهذا العام؛ تظهر التقديرات بلا تسميات.']),
        ]));
    }

    /**
     * @param  array<string, int>  $counts  band => students
     * @param  array<string, int>  $order  band => position (policy order)
     * @return array<string, array{0: int, 1: ?float}> band => [students, percentage] (bands without students are omitted)
     */
    private function distribute(array $counts, array $order): array
    {
        $counts = array_filter($counts, fn ($c) => $c > 0);
        $total = array_sum($counts);
        if ($total === 0) {
            return [];
        }
        uksort($counts, fn ($a, $b) => ($order[$a] ?? 999) <=> ($order[$b] ?? 999));

        $basis = [];
        $given = 0;
        foreach ($counts as $band => $c) {
            $exact = $c * 10000 / $total; // hundredths of a percent
            $basis[$band] = ['floor' => (int) floor($exact), 'fraction' => $exact - floor($exact), 'order' => $order[$band] ?? 999];
            $given += $basis[$band]['floor'];
        }
        $left = 10000 - $given;
        $ranking = $basis;
        uasort($ranking, fn ($a, $b) => [-1 * round($a['fraction'], 9), -1 * $a['order']] <=> [-1 * round($b['fraction'], 9), -1 * $b['order']]);
        foreach (array_keys($ranking) as $band) {
            if ($left <= 0) {
                break;
            }
            $basis[$band]['floor']++;
            $left--;
        }

        $out = [];
        foreach ($counts as $band => $c) {
            $out[$band] = [$c, $basis[$band]['floor'] / 100];
        }

        return $out;
    }
}
