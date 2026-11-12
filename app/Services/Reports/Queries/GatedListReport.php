<?php

namespace App\Services\Reports\Queries;

use App\Contracts\Results\ResultRow;
use App\Contracts\Results\ResultsReadModel;
use App\Exceptions\Reports\ReportException;
use App\Exceptions\Results\GateDenied;
use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Models\User;
use App\Services\Reports\ReportLabels;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportResult;
use App\Services\Reports\SectionReportScope;
use App\Services\Results\ResultGate;
use App\Services\Results\ResultLabels;

/**
 * Named (per student) lists of ONE (branch, year, round). The gate is 005's ResultGate and nothing else: this class never looks at
 * release rows to decide what may be shown (SC-003); the rows come from ResultsReadModel only. A list shows the name and the
 * academic / seat number, never the national id, address or phone (FR-023). Live and paginated (<= config reports.list_page_max).
 */
abstract class GatedListReport implements ReportQuery
{
    public function __construct(protected readonly ResultsReadModel $results, protected readonly ResultGate $gate) {}

    abstract protected function code(): string;

    abstract protected function title(): string;

    /** The ResultGate capability that opens this list. */
    abstract protected function capability(): string;

    abstract protected function keep(ResultRow $row): bool;

    abstract protected function denied(): ReportException;

    /** @var array<int, int> enrollment id => rank (set by arrange() for ranked lists) */
    protected array $ranks = [];

    protected bool $ranked = false;

    /** @var list<string> */
    protected array $notes = [];

    /** Hook: reorder / trim the kept rows (ranked lists). @param list<ResultRow> $rows @return list<ResultRow> */
    protected function arrange(array $rows, int $yearId): array
    {
        return $rows;
    }

    public function run(array $filters, User $user): ReportResult
    {
        $year = $filters['academic_year_id'] ?? throw ReportException::validation('academic_year_id', 'حدّد العام الدراسي.');
        $branch = $filters['branch_id'] ?? throw ReportException::validation('branch_id', 'حدّد الفرع.');
        $round = $filters['round'] ?? 'FIRST';
        $level = $filters['study_level_id'] ?? null;

        try {
            $this->gate->assert((int) $branch, (int) $year, $round, $this->capability());
        } catch (GateDenied) {
            throw $this->denied();
        }

        $this->ranks = [];
        $this->ranked = false;
        $this->notes = [];
        $levels = StudyYear::query()->get()->keyBy('id');
        $mine = SectionReportScope::allowedEnrollments($user);
        $rows = [];
        foreach ($this->results->slice((int) $year, (int) $branch, $level === null ? null : (int) $level, $round) as $row) {
            if (($mine === null || isset($mine[$row->enrollment_id])) && $this->keep($row) && (($filters['enrollment_type'] ?? null) === null || $row->enrollment_type === $filters['enrollment_type'])) {
                $rows[] = $row;
            }
        }
        usort($rows, fn (ResultRow $a, ResultRow $b) => [(int) ($levels[$a->study_level_id]->level_order ?? 0), -1 * (float) ($a->percentage ?? 0), $a->enrollment_id]
            <=> [(int) ($levels[$b->study_level_id]->level_order ?? 0), -1 * (float) ($b->percentage ?? 0), $b->enrollment_id]);

        $rows = $this->arrange($rows, (int) $year);
        $total = count($rows);
        $perPage = max(1, (int) ($filters['per_page'] ?? config('reports.list_page_max', 200)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $slice = array_slice($rows, ($page - 1) * $perPage, $perPage);

        $enrollments = StudentEnrollment::withoutGlobalScopes()->whereIn('id', array_map(fn ($r) => $r->enrollment_id, $slice))
            ->whereRaw("coalesce(import_voided_at, '') = ''")->get()->keyBy('id'); // the rows are already free of voided ones; this is belt and braces
        $students = Student::withoutGlobalScopes()->whereIn('id', $enrollments->pluck('student_id'))->get()->keyBy('id');

        $out = [];
        foreach ($slice as $i => $r) {
            $enrollment = $enrollments[$r->enrollment_id] ?? null;
            $student = $enrollment === null ? null : ($students[$enrollment->student_id] ?? null);
            $out[] = (! $this->ranked ? [] : ['rank' => $this->ranks[$r->enrollment_id] ?? null]) + [
                'serial' => ($page - 1) * $perPage + $i + 1,
                'student_name' => $student?->full_name, 'academic_number' => $student?->academic_number, 'seat_number' => $enrollment?->seat_number,
                'level' => $levels[$r->study_level_id]->name ?? null, 'enrollment_type' => ResultLabels::enrollmentType($r->enrollment_type),
                'percentage' => $r->percentage, 'outcome' => ReportLabels::outcome($r->stat_outcome), 'stat_outcome' => $r->stat_outcome,
                'approval_state' => $r->approval_state, 'approval' => ReportLabels::approval($r->approval_state),
            ];
        }

        return new ReportResult($this->code(), $this->title(), [
            ...(! $this->ranked ? [] : [['key' => 'rank', 'label' => 'الرتبة', 'type' => 'int']]),
            ['key' => 'serial', 'label' => 'م', 'type' => 'int'], ['key' => 'student_name', 'label' => 'اسم الطالب'], ['key' => 'academic_number', 'label' => 'الرقم الأكاديمي'],
            ['key' => 'seat_number', 'label' => 'رقم الجلوس'], ['key' => 'level', 'label' => 'المستوى'], ['key' => 'enrollment_type', 'label' => 'صفة القيد'],
            ['key' => 'percentage', 'label' => 'النسبة المئوية', 'type' => 'pct'], ['key' => 'outcome', 'label' => 'النتيجة'],
        ], $out, ['count' => $total], [
            'filters' => array_filter(['academic_year_id' => $year, 'branch_id' => $branch, 'round' => $round, 'study_level_id' => $level], fn ($v) => $v !== null),
            'generated_at' => now()->toIso8601String(), 'data_as_of' => null, 'includes_preliminary' => false, 'is_partial' => false,
            'context' => [
                'academic_year' => AcademicYear::query()->whereKey($year)->value('name'), 'branch' => Branch::query()->whereKey($branch)->value('name'),
                'round' => $round, 'round_label' => ResultLabels::round($round), 'level' => $level === null ? null : ($levels[$level]->name ?? null),
            ],
            'notes' => $this->notes,
        ], ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $perPage))]);
    }
}
