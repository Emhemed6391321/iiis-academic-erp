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

    /**
     * `subjects` (letter of 8 Nov, failure list for all students or one student): every student who failed or missed at least one
     * subject, with the subject names; `student` narrows it to one student by academic number or part of the name.
     */
    public function __construct(private readonly ResultsReadModel $results, private readonly ResultGate $gate, private readonly MarksSource $marks, private readonly string $variant = 'struggling') {}

    public function run(array $filters, User $user): ReportResult
    {
        $year = $filters['academic_year_id'] ?? throw ReportException::validation('academic_year_id', 'حدّد العام الدراسي.');
        $branch = $this->marks->requireBranch($filters, $user);
        $round = $filters['round'] ?? 'FIRST';
        $bySubject = $this->variant === 'subjects';
        $min = $bySubject ? 1 : max(1, (int) ($filters['min_failed'] ?? self::DEFAULT_MIN_FAILED));
        $level = $filters['study_level_id'] ?? null;
        $resit = $bySubject ? ['FAIL', 'ABSENT'] : ['FAIL'];
        $only = null; // enrollment ids of the searched student
        if ($bySubject && ($filters['student'] ?? null) !== null) {
            $needle = (string) $filters['student'];
            $ids = Student::query()->where(fn ($q) => $q->where('academic_number', $needle)->orWhere(fn ($n) => $n->whereNameMatches($needle)))->limit(200)->pluck('id');
            $only = array_flip(StudentEnrollment::query()->where('academic_year_id', (int) $year)->whereIn('student_id', $ids)->pluck('id')->all());
        }

        try {
            $this->gate->assert($branch, (int) $year, $round, ResultGate::PASS_FAIL_LISTS);
        } catch (GateDenied) {
            throw ReportException::notCentrallyApproved();
        }

        $mine = SectionReportScope::allowedEnrollments($user);
        // the failure list names absentees too; the struggling report counts sat subjects only
        $skip = $bySubject ? ['TRANSFERRED'] : ['TRANSFERRED', 'ABSENT', 'ABSENT_EXCUSED'];
        $found = [];
        foreach ($this->results->slice((int) $year, $branch, $level === null ? null : (int) $level, $round) as $row) {
            if (($only !== null && ! isset($only[$row->enrollment_id])) || ($mine !== null && ! isset($mine[$row->enrollment_id])) || $row->approval_state !== 'APPROVED' || in_array($row->stat_outcome, $skip, true)) {
                continue;
            }
            if (($filters['enrollment_type'] ?? null) !== null && $row->enrollment_type !== $filters['enrollment_type']) {
                continue;
            }
            $lines = [];
            foreach ($this->results->subjectRows($row->enrollment_id, $round) as $line) {
                if (in_array($line['outcome'] ?? null, $resit, true)) {
                    $lines[] = [(int) $line['subject_id'], $line['outcome']];
                }
            }
            if (count($lines) >= $min) {
                $found[] = [$row, count($lines), $lines];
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
        $names = [];
        if ($bySubject) {
            $subjectIds = array_unique(array_merge([], ...array_map(fn ($f) => array_column($f[2], 0), $slice)));
            foreach (\App\Models\Subject::withoutGlobalScopes()->whereIn('id', $subjectIds)->get() as $subject) {
                $names[$subject->id] = $subject->nameIn((int) $year);
            }
        }
        foreach ($slice as $i => [$r, $failed, $lines]) {
            $enrollment = $enrollments[$r->enrollment_id] ?? null;
            $s = $students[$enrollment->student_id ?? 0] ?? null;
            $rows[] = ['serial' => $offset + $i + 1, 'student_name' => $s?->full_name, 'academic_number' => $s?->academic_number]
                + ($bySubject ? ['seat_number' => $enrollment?->seat_number] : [])
                + ['level' => $levels[$r->study_level_id] ?? '-', 'failed_subjects' => $failed]
                + ($bySubject ? ['subjects' => implode('، ', array_map(fn ($l) => ($names[$l[0]] ?? '-') . ($l[1] === 'ABSENT' ? ' (غياب)' : ''), $lines))] : [])
                + ['percentage' => $r->percentage];
        }

        if ($bySubject) {
            return new ReportResult('lists.failed-subjects', 'كشف الرسوب في المقررات', [
                ['key' => 'serial', 'label' => 'م', 'type' => 'int'], ['key' => 'student_name', 'label' => 'اسم الطالب'], ['key' => 'academic_number', 'label' => 'الرقم الأكاديمي'],
                ['key' => 'seat_number', 'label' => 'رقم الجلوس'], ['key' => 'level', 'label' => 'المستوى'], ['key' => 'failed_subjects', 'label' => 'العدد', 'type' => 'int'],
                ['key' => 'subjects', 'label' => 'المقررات الراسب فيها'], ['key' => 'percentage', 'label' => 'النسبة المئوية', 'type' => 'pct'],
            ], $rows, ['count' => $total], $this->marks->meta($filters, ['notes' => ['كل طالب رسب أو غاب في مقرر واحد على الأقل في الدور المختار، مع أسماء المقررات.']]), $this->marks->pagination($page, $per, $total));
        }

        return new ReportResult('admin.struggling', 'الطلبة المتعثرون', [
            ['key' => 'serial', 'label' => 'م', 'type' => 'int'], ['key' => 'student_name', 'label' => 'اسم الطالب'], ['key' => 'academic_number', 'label' => 'الرقم الأكاديمي'],
            ['key' => 'level', 'label' => 'المستوى'], ['key' => 'failed_subjects', 'label' => 'عدد المقررات الراسب فيها', 'type' => 'int'], ['key' => 'percentage', 'label' => 'النسبة المئوية', 'type' => 'pct'],
        ], $rows, ['count' => $total], $this->marks->meta(['min_failed' => $min] + $filters, ['notes' => ["الطلبة الراسبون في {$min} مقررات فأكثر؛ حدّ العرض يختاره المستخدم ولا يغيّر أي قاعدة أكاديمية."]]), $this->marks->pagination($page, $per, $total));
    }
}
