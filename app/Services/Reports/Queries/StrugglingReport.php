<?php

namespace App\Services\Reports\Queries;

use App\Contracts\Results\ResultsReadModel;
use App\Exceptions\Reports\ReportException;
use App\Exceptions\Results\GateDenied;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Models\User;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportResult;
use App\Services\Reports\SectionReportScope;
use App\Services\Reports\Sources\MarksSource;
use App\Services\Results\ResultGate;

/**
 * US6: students who failed several subjects in a round - a list of named students with their failed-subject count, so it sits
 * behind the same central-approval gate as the failed list (ResultGate PASS_FAIL_LISTS) and any export is a named-list audit event.
 * Results are read through ResultsReadModel only. `min_failed` (default 2) is a display filter chosen by the user, not a rule.
 */
class StrugglingReport implements ReportQuery
{
    public const DEFAULT_MIN_FAILED = 2;

    public function __construct(private readonly ResultsReadModel $results, private readonly ResultGate $gate, private readonly MarksSource $marks) {}

    public function run(array $filters, User $user): ReportResult
    {
        $year = $filters['academic_year_id'] ?? throw ReportException::validation('academic_year_id', 'حدّد العام الدراسي.');
        $branch = $this->marks->requireBranch($filters, $user);
        $round = $filters['round'] ?? 'FIRST';
        $min = max(1, (int) ($filters['min_failed'] ?? self::DEFAULT_MIN_FAILED));
        $level = $filters['study_level_id'] ?? null;

        try {
            $this->gate->assert($branch, (int) $year, $round, ResultGate::PASS_FAIL_LISTS);
        } catch (GateDenied) {
            throw ReportException::notCentrallyApproved();
        }

        $mine = SectionReportScope::allowedEnrollments($user);
        $found = [];
        foreach ($this->results->slice((int) $year, $branch, $level === null ? null : (int) $level, $round) as $row) {
            if (($mine !== null && ! isset($mine[$row->enrollment_id])) || $row->approval_state !== 'APPROVED' || in_array($row->stat_outcome, ['TRANSFERRED', 'ABSENT', 'ABSENT_EXCUSED'], true)) {
                continue;
            }
            if (($filters['enrollment_type'] ?? null) !== null && $row->enrollment_type !== $filters['enrollment_type']) {
                continue;
            }
            $failed = 0;
            foreach ($this->results->subjectRows($row->enrollment_id, $round) as $line) {
                $failed += ($line['outcome'] ?? null) === 'FAIL' ? 1 : 0;
            }
            if ($failed >= $min) {
                $found[] = [$row, $failed];
            }
        }
        usort($found, fn ($a, $b) => [-1 * $a[1], $a[0]->enrollment_id] <=> [-1 * $b[1], $b[0]->enrollment_id]);
        $total = count($found);
        [$page, $per, $offset] = $this->marks->paging($filters);
        $slice = array_slice($found, $offset, $per);

        $enrollments = StudentEnrollment::withoutGlobalScopes()->whereIn('id', array_map(fn ($f) => $f[0]->enrollment_id, $slice))->get()->keyBy('id');
        $students = Student::withoutGlobalScopes()->whereIn('id', $enrollments->pluck('student_id'))->get()->keyBy('id');
        $levels = StudyYear::query()->pluck('name', 'id')->all();
        $rows = [];
        foreach ($slice as $i => [$r, $failed]) {
            $s = $students[$enrollments[$r->enrollment_id]->student_id ?? 0] ?? null;
            $rows[] = ['serial' => $offset + $i + 1, 'student_name' => $s?->full_name, 'academic_number' => $s?->academic_number, 'level' => $levels[$r->study_level_id] ?? '-', 'failed_subjects' => $failed, 'percentage' => $r->percentage];
        }

        return new ReportResult('admin.struggling', 'الطلبة المتعثرون', [
            ['key' => 'serial', 'label' => 'م', 'type' => 'int'], ['key' => 'student_name', 'label' => 'اسم الطالب'], ['key' => 'academic_number', 'label' => 'الرقم الأكاديمي'],
            ['key' => 'level', 'label' => 'المستوى'], ['key' => 'failed_subjects', 'label' => 'عدد المقررات الراسب فيها', 'type' => 'int'], ['key' => 'percentage', 'label' => 'النسبة المئوية', 'type' => 'pct'],
        ], $rows, ['count' => $total], $this->marks->meta(['min_failed' => $min] + $filters, ['notes' => ["الطلبة الراسبون في {$min} مقررات فأكثر؛ حدّ العرض يختاره المستخدم ولا يغيّر أي قاعدة أكاديمية."]]), $this->marks->pagination($page, $per, $total));
    }
}
