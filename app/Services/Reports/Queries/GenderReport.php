<?php

namespace App\Services\Reports\Queries;

use App\Models\User;
use App\Services\Reports\AggregateSource;
use App\Services\Reports\Rate;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportResult;

/**
 * US2: pass rates by institute and gender. Per branch: one row per gender plus an "all" row that is the SUM of the gender rows
 * (SC-006: the gender rows always add up to the total); a grand total over the "all" rows. Official (APPROVED) rows only unless
 * the preliminary view is requested, and then they are marked and left out of the totals.
 */
class GenderReport implements ReportQuery
{
    private const GENDERS = ['MALE' => 'ذكور', 'FEMALE' => 'إناث', 'UNKNOWN' => 'غير مسجل'];

    public function __construct(private readonly AggregateSource $source) {}

    public function run(array $filters, User $user): ReportResult
    {
        $years = $this->source->years($filters);
        $names = $this->source->branchNames();
        $raw = $this->source->students($filters, $user, $years)
            ->selectRaw('branch_id, gender, approval_state, ' . Rate::outcomeSql())->groupBy('branch_id', 'gender', 'approval_state')->get();

        $rows = [];
        foreach ($raw->groupBy(fn ($r) => $r->branch_id . '|' . $r->approval_state) as $group) {
            $first = $group->first();
            $all = ['students' => 0, 'passed' => 0, 'failed' => 0, 'absent' => 0];
            $genderRows = [];
            foreach (array_keys(self::GENDERS) as $gender) {
                $g = $group->firstWhere('gender', $gender);
                if ($g === null) {
                    continue;
                }
                $genderRows[] = $this->row($g, $first, $names, $gender, self::GENDERS[$gender]);
                foreach (array_keys($all) as $k) {
                    $all[$k] += (int) $g->{$k};
                }
            }
            $rows = [...$rows, ...$genderRows];
            if (($filters['gender'] ?? 'ALL') === 'ALL') {
                $rows[] = $this->row((object) $all, $first, $names, 'ALL', 'الكل');
            }
        }
        usort($rows, fn ($a, $b) => [$a['branch'], $a['state'] === 'APPROVED' ? 0 : 1, $a['sort']] <=> [$b['branch'], $b['state'] === 'APPROVED' ? 0 : 1, $b['sort']]);
        $rows = array_map(function ($r) {
            unset($r['sort']);

            return $r;
        }, $rows);

        return new ReportResult('gender', 'نسب النجاح حسب الجنس', [
            ['key' => 'branch', 'label' => 'الفرع'], ['key' => 'gender_label', 'label' => 'الجنس'], ['key' => 'students', 'label' => 'الطلبة', 'type' => 'int'],
            ['key' => 'passed', 'label' => 'الناجحون', 'type' => 'int'], ['key' => 'failed', 'label' => 'الراسبون', 'type' => 'int'],
            ['key' => 'absent', 'label' => 'الغائبون', 'type' => 'int'], ['key' => 'pass_pct', 'label' => 'نسبة النجاح', 'type' => 'pct'],
        ], $rows, $this->totals($rows, $filters), $this->source->meta($filters, $user, $years, ['notes' => ['صف «الكل» هو مجموع صفوف الجنسين للفرع نفسه.', 'نسبة النجاح = الناجحون ÷ (الناجحون + الراسبون)؛ لا يدخل في المقام الغائبون (بعذر أو بدون عذر) ولا المنقولون.']]));
    }

    /** @param  array<int, string>  $names */
    private function row(object $r, object $first, array $names, string $gender, string $label): array
    {
        $pct = Rate::passRate((int) $r->passed, (int) $r->failed);

        return [
            'branch_id' => (int) $first->branch_id, 'branch' => $names[$first->branch_id] ?? '-', 'gender' => $gender, 'gender_label' => $label,
            'students' => (int) $r->students, 'passed' => (int) $r->passed, 'failed' => (int) $r->failed, 'absent' => (int) $r->absent,
            'pass_pct' => $pct, 'na' => $pct === null, 'state' => $first->approval_state, 'sort' => $gender === 'ALL' ? 9 : array_search($gender, array_keys(self::GENDERS), true),
        ];
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function totals(array $rows, array $filters): array
    {
        $countable = ($filters['gender'] ?? 'ALL') === 'ALL' ? 'ALL' : $filters['gender'];
        $t = ['students' => 0, 'passed' => 0, 'failed' => 0, 'absent' => 0];
        foreach ($rows as $r) {
            if ($r['state'] === 'APPROVED' && ($countable === 'ALL' ? $r['gender'] === 'ALL' : $r['gender'] === $countable)) {
                foreach (array_keys($t) as $k) {
                    $t[$k] += $r[$k];
                }
            }
        }
        $t['pass_pct'] = Rate::passRate($t['passed'], $t['failed']);
        $t['na'] = $t['pass_pct'] === null;

        return $t;
    }
}
