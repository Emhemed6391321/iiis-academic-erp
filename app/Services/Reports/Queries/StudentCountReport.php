<?php

namespace App\Services\Reports\Queries;

use App\Models\StudyYear;
use App\Models\User;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportResult;
use App\Services\Reports\Sources\MarksSource;
use Illuminate\Support\Facades\DB;

/**
 * US6: student counts per branch (central) and level for a year, by gender. Counts live enrollments of the ledger (voided and
 * import-voided rows excluded; discontinued and transferred enrollments are not counted as students of the year).
 */
class StudentCountReport implements ReportQuery
{
    public const NOT_COUNTED = ['DISCONTINUED', 'TRANSFERRED'];

    public function __construct(private readonly MarksSource $marks) {}

    public function run(array $filters, User $user): ReportResult
    {
        $year = $filters['academic_year_id'] ?? throw \App\Exceptions\Reports\ReportException::validation('academic_year_id', 'حدّد العام الدراسي.');
        $byBranch = $user->hasGlobalAccessScope() && ($filters['branch_id'] ?? null) === null;

        $q = DB::table('student_enrollments')->join('students', 'students.id', '=', 'student_enrollments.student_id')
            ->where('student_enrollments.academic_year_id', (int) $year)->whereNull('student_enrollments.voided_at')->whereRaw("coalesce(student_enrollments.import_voided_at, '') = ''")
            ->whereNotIn('student_enrollments.annual_status', self::NOT_COUNTED);
        if (! $user->hasGlobalAccessScope()) {
            $q->where('student_enrollments.branch_id', (int) ($user->branch_id ?? -1));
        } elseif (($filters['branch_id'] ?? null) !== null) {
            $q->where('student_enrollments.branch_id', (int) $filters['branch_id']);
        }
        if (($filters['study_level_id'] ?? null) !== null) {
            $q->where('student_enrollments.study_year_id', (int) $filters['study_level_id']);
        }
        if (($filters['enrollment_type'] ?? null) !== null) {
            $q->where('student_enrollments.enrollment_type', $filters['enrollment_type']);
        }
        $raw = $q->selectRaw('student_enrollments.study_year_id as level_id, ' . ($byBranch ? 'student_enrollments.branch_id as branch_id, ' : '')
            . "sum(case when students.gender = 'MALE' then 1 else 0 end) as males, sum(case when students.gender = 'FEMALE' then 1 else 0 end) as females, count(*) as total")
            ->groupBy('student_enrollments.study_year_id')->when($byBranch, fn ($g) => $g->groupBy('student_enrollments.branch_id'))->get();

        $levels = StudyYear::query()->get()->keyBy('id');
        $branches = $this->marks->branchNames();
        $rows = $raw->map(fn ($r) => ($byBranch ? ['branch' => $branches[$r->branch_id] ?? '-'] : []) + [
            'level' => $levels[$r->level_id]->name ?? '-', 'level_order' => (int) ($levels[$r->level_id]->level_order ?? 0),
            'males' => (int) $r->males, 'females' => (int) $r->females, 'unknown' => (int) $r->total - (int) $r->males - (int) $r->females, 'total' => (int) $r->total,
        ])->sortBy(fn ($r) => [$r['branch'] ?? '', $r['level_order']])->values()->all();
        $rows = array_map(function ($r) {
            unset($r['level_order']);

            return $r;
        }, $rows);

        $sum = fn (string $k) => array_sum(array_column($rows, $k));

        return new ReportResult('admin.student-counts', 'أعداد الطلبة', [
            ...($byBranch ? [['key' => 'branch', 'label' => 'الفرع']] : []), ['key' => 'level', 'label' => 'المستوى'],
            ['key' => 'males', 'label' => 'ذكور', 'type' => 'int'], ['key' => 'females', 'label' => 'إناث', 'type' => 'int'],
            ['key' => 'unknown', 'label' => 'غير مسجل', 'type' => 'int'], ['key' => 'total', 'label' => 'المجموع', 'type' => 'int'],
        ], $rows, ['males' => $sum('males'), 'females' => $sum('females'), 'unknown' => $sum('unknown'), 'total' => $sum('total')],
            $this->marks->meta($filters, ['notes' => ['تُحصى قيود العام الحالية؛ لا يدخل المنقولون ومنقطعو الدراسة.']]));
    }
}
