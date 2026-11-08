<?php

namespace App\Services\Reports\Queries;

use App\Contracts\Results\ResultsReadModel;
use App\Exceptions\Reports\ReportException;
use App\Models\Branch;
use App\Models\AcademicYear;
use App\Models\User;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportResult;
use App\Services\Reports\Sources\MarksSource;
use Illuminate\Support\Facades\DB;

/**
 * FR-009 (central only): after the promotion, does year N+1 hold as many promoted enrollments as year N decided to promote?
 * Per branch: students who passed (centrally approved, read through ResultsReadModel; graduates excluded) in year N vs the live enrollments of the next year that point
 * back at one of them (previous_enrollment_id). Every difference is listed, never absorbed. Read-only.
 */
class PostPromotionReconciliation implements ReportQuery
{
    public function __construct(private readonly MarksSource $marks, private readonly ResultsReadModel $results) {}

    public function run(array $filters, User $user): ReportResult
    {
        abort_unless($user->hasGlobalAccessScope(), 403, 'مطابقة ما بعد الترحيل للإدارة المركزية فقط.');
        $yearId = $filters['academic_year_id'] ?? throw ReportException::validation('academic_year_id', 'حدّد العام الدراسي.');
        $year = AcademicYear::query()->findOrFail($yearId);
        $next = AcademicYear::query()->where('start_date', '>', $year->start_date)->orderBy('start_date')->first();
        if ($next === null) {
            throw ReportException::validation('academic_year_id', 'لا يوجد عام دراسي لاحق لمطابقة الترحيل معه.');
        }

        $lastLevel = (int) DB::table('study_years')->max('level_order');
        $levelOrder = DB::table('study_years')->pluck('level_order', 'id')->all();
        $branchIds = Branch::query()->when(($filters['branch_id'] ?? null) !== null, fn ($q) => $q->whereKey((int) $filters['branch_id']))->pluck('id')->all();

        $promoted = [];
        $carried = [];
        foreach ($branchIds as $branchId) {
            $ids = [];
            foreach (['FIRST', 'SECOND', 'SPECIAL', 'SUPPLEMENTARY'] as $round) {
                foreach ($this->results->slice($year->id, $branchId, null, $round) as $row) { // results are read ONLY through the contract
                    if ($row->approval_state === 'APPROVED' && $row->stat_outcome === 'PASSED' && ($levelOrder[$row->study_level_id] ?? 0) < $lastLevel) {
                        $ids[$row->enrollment_id] = true; // a student who passed in two rounds counts once; graduates have no next enrollment
                    }
                }
            }
            if ($ids === []) {
                continue;
            }
            $promoted[$branchId] = count($ids);
            $carried[$branchId] = 0;
            foreach (array_chunk(array_keys($ids), 500) as $chunk) {
                $carried[$branchId] += DB::table('student_enrollments')->where('academic_year_id', $next->id)->whereIn('previous_enrollment_id', $chunk)
                    ->whereNull('voided_at')->whereRaw("coalesce(import_voided_at, '') = ''")->distinct()->count('previous_enrollment_id');
            }
        }

        $names = $this->marks->branchNames();
        $rows = [];
        foreach (array_unique([...array_keys($promoted), ...array_keys($carried)]) as $branchId) {
            $a = (int) ($promoted[$branchId] ?? 0);
            $b = (int) ($carried[$branchId] ?? 0);
            $rows[] = ['branch' => $names[$branchId] ?? '-', 'promoted' => $a, 'enrolled_next' => $b, 'difference' => $a - $b, 'status' => $a === $b ? 'مطابق' : 'يحتاج مراجعة'];
        }
        usort($rows, fn ($x, $y) => $x['branch'] <=> $y['branch']);

        return new ReportResult('reconciliation.post-promotion', 'مطابقة ما بعد الترحيل', [
            ['key' => 'branch', 'label' => 'الفرع'], ['key' => 'promoted', 'label' => 'الناجحون المنقولون في ' . $year->name, 'type' => 'int'],
            ['key' => 'enrolled_next', 'label' => 'المقيدون في ' . $next->name, 'type' => 'int'], ['key' => 'difference', 'label' => 'الفرق', 'type' => 'int'],
            ['key' => 'status', 'label' => 'الحالة'],
        ], $rows, [
            'promoted' => array_sum(array_column($rows, 'promoted')), 'enrolled_next' => array_sum(array_column($rows, 'enrolled_next')),
            'difference' => array_sum(array_column($rows, 'difference')),
        ], $this->marks->meta($filters, ['notes' => ["تُقارن نتائج {$year->name} المعتمدة مركزياً بقيود {$next->name} المرتبطة بها؛ كل فرق يظهر ولا يُهمل."]]));
    }
}
