<?php

namespace App\Services\Reports\Queries;

use App\Models\Subject;
use App\Models\User;
use App\Services\Reports\AggregateSource;
use App\Services\Reports\Rate;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportResult;
use Illuminate\Support\Facades\DB;

/**
 * US3: pass rate per subject, per branch and overall (`subjects`), and the central cross-branch subject comparison
 * (`comparison`, same numbers without the branch drill-down). Only subjects actually sat are counted (a blind student's exempt
 * subject, a subject outside an Intisab student's list have no line). Pass rate = passed / (passed + failed) (client decision K-2): absentees, excused or not, are outside the
 * denominator and are never failures; a subject whose every entrant was excused (or nobody sat) is "not applicable", never 0 %.
 */
class SubjectReport implements ReportQuery
{
    public function __construct(private readonly AggregateSource $source, private readonly string $variant = 'subjects') {}

    public function run(array $filters, User $user): ReportResult
    {
        $years = $this->source->years($filters);
        $byBranch = $this->variant === 'subjects' && ($filters['group_by'] ?? null) === 'branch';
        $select = 'subject_id, approval_state, ' . ($byBranch ? 'branch_id, ' : '')
            . 'sum(entered_count) as entered, sum(passed_count) as passed, sum(failed_count) as failed, sum(absent_count) as absent, '
            . 'sum(absent_excused_count) as excused, sum(sum_mark_pct) as pct_sum';
        $q = $this->source->subjects($filters, $user, $years);
        if (($filters['subject_id'] ?? null) !== null) {
            $q->where('subject_id', (int) $filters['subject_id']);
        }
        $raw = $q->selectRaw($select)->groupBy('subject_id', 'approval_state')->when($byBranch, fn ($g) => $g->groupBy('branch_id'))->get();

        $yearId = $filters['academic_year_id'] ?? max($years);
        $subjects = Subject::query()->whereIn('id', $raw->pluck('subject_id')->unique())->get()->keyBy('id');
        $branchNames = $byBranch ? $this->source->branchNames() : [];
        $nameMap = $this->yearNames((int) $yearId, $subjects->keys()->all());

        $rows = $raw->map(function ($r) use ($subjects, $nameMap, $byBranch, $branchNames) {
            $row = $this->row($r, $r->subject_id, $nameMap[$r->subject_id] ?? $subjects[$r->subject_id]->default_name);
            if ($byBranch) {
                $row['branch_id'] = (int) $r->branch_id;
                $row['branch'] = $branchNames[$r->branch_id] ?? '-';
            }

            return $row;
        })->sortBy(fn ($r) => [$r['subject'], $r['branch'] ?? '', $r['state'] === 'APPROVED' ? 0 : 1])->values()->all();

        $columns = [['key' => 'subject', 'label' => 'المقرر']];
        if ($byBranch) {
            $columns[] = ['key' => 'branch', 'label' => 'الفرع'];
        }
        $columns = [...$columns,
            ['key' => 'entered', 'label' => 'الداخلون', 'type' => 'int'], ['key' => 'passed', 'label' => 'الناجحون', 'type' => 'int'],
            ['key' => 'failed', 'label' => 'الراسبون', 'type' => 'int'], ['key' => 'absent', 'label' => 'الغائبون', 'type' => 'int'],
            ['key' => 'absent_excused', 'label' => 'غياب بعذر', 'type' => 'int'], ['key' => 'pass_pct', 'label' => 'نسبة النجاح', 'type' => 'pct'],
            ['key' => 'avg_pct', 'label' => 'متوسط الدرجات %', 'type' => 'pct'],
        ];

        return new ReportResult(
            $this->variant === 'comparison' ? 'comparison.subjects' : 'subjects',
            $this->variant === 'comparison' ? 'مقارنة النجاح بين المقررات' : 'نسب النجاح في المقررات',
            $columns, $rows, $this->totals($rows),
            $this->source->meta($filters, $user, $years, ['notes' => ['نسبة النجاح = الناجحون ÷ (الناجحون + الراسبون)؛ الغائبون (بعذر أو بدون عذر) خارج المقام وليسوا رسوباً.']]),
        );
    }

    private function row(object $r, int $subjectId, string $name): array
    {
        $entered = (int) $r->entered;
        $excused = (int) $r->excused;
        $decided = (int) $r->passed + (int) $r->failed;
        $pct = Rate::passRate((int) $r->passed, (int) $r->failed);

        return [
            'subject_id' => $subjectId, 'subject' => $name, 'entered' => $entered, 'passed' => (int) $r->passed, 'failed' => (int) $r->failed,
            'absent' => (int) $r->absent, 'absent_excused' => $excused, 'pass_pct' => $pct, 'na' => $pct === null,
            'avg_pct' => $decided > 0 ? round((float) $r->pct_sum / $decided, 2) : null, 'state' => $r->approval_state,
        ];
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function totals(array $rows): array
    {
        $t = ['entered' => 0, 'passed' => 0, 'failed' => 0, 'absent' => 0, 'absent_excused' => 0];
        foreach ($rows as $r) {
            if ($r['state'] === 'APPROVED') {
                foreach (array_keys($t) as $k) {
                    $t[$k] += $r[$k];
                }
            }
        }
        $t['pass_pct'] = Rate::passRate($t['passed'], $t['failed']);
        $t['na'] = $t['pass_pct'] === null;

        return $t;
    }

    /**
     * @param  int[]  $subjectIds
     * @return array<int, string> the subject names registered for the report year (feature 003), the default name otherwise
     */
    private function yearNames(int $yearId, array $subjectIds): array
    {
        if ($subjectIds === []) {
            return [];
        }

        return DB::table('subject_year_names')->where('academic_year_id', $yearId)->whereIn('subject_id', $subjectIds)->pluck('name', 'subject_id')->all();
    }
}
