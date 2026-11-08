<?php

namespace App\Services\Reports\Queries;

use App\Contracts\Results\ResultRow;
use App\Contracts\Results\ResultsReadModel;
use App\Exceptions\Reports\ReportException;
use App\Models\StudyYear;
use App\Models\User;
use App\Services\Reports\ReportResult;
use App\Services\Reports\TopStudentsRanker;
use App\Services\Reports\YearReportPolicy;
use App\Services\Results\ResultGate;

/**
 * US4: the top students of ONE branch, ranked per level. First round passers of an approved slice only; N and the tie style come
 * from the report year's policy (policy.reports.top_students_count / tie_mode). A named list: the central-approval gate applies
 * (PASS_FAIL_LISTS, through ResultGate) and any export or print is audited first.
 */
class TopStudentsReport extends GatedListReport
{
    public function __construct(ResultsReadModel $results, ResultGate $gate, private readonly YearReportPolicy $policy)
    {
        parent::__construct($results, $gate);
    }

    public function run(array $filters, User $user): ReportResult
    {
        return parent::run(array_merge($filters, ['round' => 'FIRST']), $user);
    }

    protected function code(): string
    {
        return 'top-students';
    }

    protected function title(): string
    {
        return 'قائمة الأوائل';
    }

    protected function capability(): string
    {
        return ResultGate::PASS_FAIL_LISTS;
    }

    protected function keep(ResultRow $row): bool
    {
        return $row->stat_outcome === 'PASSED' && $row->approval_state === 'APPROVED' && $row->round === 'FIRST';
    }

    protected function denied(): ReportException
    {
        return ReportException::notCentrallyApproved();
    }

    protected function arrange(array $rows, int $yearId): array
    {
        $this->ranked = true;
        $n = $this->policy->topStudentsCount($yearId);
        $mode = $this->policy->tieMode($yearId);
        $order = StudyYear::query()->pluck('level_order', 'id')->all();

        $byLevel = [];
        foreach ($rows as $row) {
            $byLevel[$row->study_level_id][$row->enrollment_id] = $row;
        }
        uksort($byLevel, fn ($a, $b) => ($order[$a] ?? 0) <=> ($order[$b] ?? 0));

        $out = [];
        foreach ($byLevel as $group) {
            $input = array_map(fn (ResultRow $r) => ['id' => $r->enrollment_id, 'percentage' => $r->percentage, 'exam_total' => $r->exam_total], array_values($group));
            foreach (TopStudentsRanker::rank($input, $n, $mode) as $ranked) {
                $out[] = $group[$ranked['id']];
                $this->ranks[$ranked['id']] = $ranked['rank'];
            }
        }
        $this->notes = [YearReportPolicy::tieNote($mode, $n), "عدد الأوائل لكل مستوى: {$n} (من سياسة العام الدراسي)؛ الدور الأول والناجحون فقط."];
        if (! $this->policy->hasPolicy($yearId)) {
            $this->notes[] = 'لا توجد قواعد منشورة لهذا العام؛ استُخدم العدد الاحتياطي المضبوط في إعدادات النظام.';
        }

        return $out;
    }
}
