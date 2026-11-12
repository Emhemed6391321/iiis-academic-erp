<?php

namespace App\Services\Reports\Sources;

use App\Exceptions\Reports\ReportException;
use App\Models\Branch;
use App\Models\OperationalWindow;
use App\Models\Student;
use App\Models\User;
use App\Support\AcademicLabels;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The single READ-ONLY adapter over feature 004's `mark_sheets` / `marks` for the administrative reports (no MarkWriter, no
 * writes). The voided test is written as coalesce(...) so SQLite cannot pick the low-selectivity import_voided_at index (it did for the
 * results read model: 270 ms per student). Rows voided by an import rollback are excluded on both tables; excluded roster rows never count. A branch user is
 * ALWAYS limited to the own branch here whatever the filters say (Constitution III). Background-style queries go through the query
 * builder, so the branch scope is applied explicitly and tested, not assumed.
 */
class MarksSource
{
    public const ABSENT = ['ABSENT_EXCUSED', 'ABSENT_UNEXCUSED'];

    /** marks joined to their sheet, scoped and filtered. */
    public function marks(array $filters, User $user, bool $requireYear = true): Builder
    {
        $year = $filters['academic_year_id'] ?? null;
        if ($requireYear && $year === null) {
            throw ReportException::validation('academic_year_id', 'حدّد العام الدراسي.');
        }
        $q = DB::table('marks')->join('mark_sheets', 'mark_sheets.id', '=', 'marks.mark_sheet_id')
            ->whereRaw("coalesce(marks.import_voided_at, '') = ''")->whereRaw("coalesce(mark_sheets.import_voided_at, '') = ''")
            ->where('marks.roster_state', 'ACTIVE');

        $sections = $user->sectionIds();
        if ($sections !== []) { // a section-restricted user sees only the students of the own sections (a student with no section is hidden)
            $q->whereIn('marks.enrollment_id', DB::table('student_enrollments')->whereIn('department_id', $sections)->select('id'));
        }

        return $this->scope($q, $filters, $user, 'mark_sheets');
    }

    /** mark_sheets alone, scoped and filtered. */
    public function sheets(array $filters, User $user): Builder
    {
        if (($filters['academic_year_id'] ?? null) === null) {
            throw ReportException::validation('academic_year_id', 'حدّد العام الدراسي.');
        }

        return $this->scope(DB::table('mark_sheets')->whereRaw("coalesce(mark_sheets.import_voided_at, '') = ''"), $filters, $user, 'mark_sheets');
    }

    private function scope(Builder $q, array $filters, User $user, string $sheet): Builder
    {
        if (($filters['academic_year_id'] ?? null) !== null) {
            $q->where("{$sheet}.academic_year_id", (int) $filters['academic_year_id']);
        }
        if (! $user->hasGlobalAccessScope()) {
            $q->where("{$sheet}.branch_id", (int) ($user->branch_id ?? -1)); // never trust the filter alone
        } elseif (($filters['branch_id'] ?? null) !== null) {
            $q->where("{$sheet}.branch_id", (int) $filters['branch_id']);
        }
        foreach (['study_level_id', 'subject_id', 'period_key'] as $key) {
            if (($filters[$key] ?? null) !== null) {
                $q->where("{$sheet}.{$key}", $filters[$key]);
            }
        }
        if (($filters['round'] ?? null) !== null) {
            $q->where("{$sheet}.round", $filters['round']);
        }

        return $q;
    }

    /** A branch is mandatory where student names or per-student work is produced. */
    public function requireBranch(array $filters, User $user): int
    {
        $branch = $user->hasGlobalAccessScope() ? ($filters['branch_id'] ?? null) : $user->branch_id;
        if ($branch === null) {
            throw ReportException::validation('branch_id', 'حدّد الفرع.');
        }

        return (int) $branch;
    }

    /**
     * @param  int[]  $enrollmentIds
     * @return array<int, array{name: ?string, academic_number: ?string, seat_number: ?string}>
     */
    public function people(array $enrollmentIds): array
    {
        if ($enrollmentIds === []) {
            return [];
        }
        $enrollments = DB::table('student_enrollments')->whereIn('id', array_unique($enrollmentIds))->get(['id', 'student_id', 'seat_number'])->keyBy('id');
        $students = Student::withoutGlobalScopes()->whereIn('id', $enrollments->pluck('student_id'))->get()->keyBy('id');
        $out = [];
        foreach ($enrollments as $id => $e) {
            $s = $students[$e->student_id] ?? null;
            $out[$id] = ['name' => $s?->full_name, 'academic_number' => $s?->academic_number, 'seat_number' => $e->seat_number];
        }

        return $out;
    }

    /** @return array<int, string> */
    public function branchNames(): array
    {
        return Branch::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array<int, string> subject id => name (the year's registered name when there is one) */
    public function subjectNames(int $yearId): array
    {
        $names = DB::table('subjects')->pluck('default_name', 'id')->all();
        foreach (DB::table('subject_year_names')->where('academic_year_id', $yearId)->pluck('name', 'subject_id') as $id => $name) {
            $names[$id] = $name;
        }

        return $names;
    }

    /** @return array<string, string> period_key => Arabic name of the assessment period (the shared label, never the raw key) */
    public function periodTitles(int $yearId): array
    {
        $out = [];
        foreach (OperationalWindow::query()->where('academic_year_id', $yearId)->whereNotNull('period_key')->pluck('period_key') as $key) {
            $out[$key] = AcademicLabels::period($key);
        }

        return $out;
    }

    /** meta shared by the live (non-aggregate) administrative reports */
    public function meta(array $filters, array $extra = []): array
    {
        return $extra + [
            'filters' => array_filter($filters, fn ($v, $k) => $v !== null && $v !== false && ! in_array($k, ['page', 'per_page'], true), ARRAY_FILTER_USE_BOTH),
            'generated_at' => now()->toIso8601String(), 'data_as_of' => now()->toIso8601String(), 'includes_preliminary' => false, 'is_partial' => false, 'notes' => [],
        ];
    }

    /** @return array{0: int, 1: int, 2: int} page, per page, offset */
    public function paging(array $filters): array
    {
        $per = max(1, (int) ($filters['per_page'] ?? config('reports.list_page_max', 200)));
        $page = max(1, (int) ($filters['page'] ?? 1));

        return [$page, $per, ($page - 1) * $per];
    }

    /** @return array<string, int> */
    public function pagination(int $page, int $per, int $total): array
    {
        return ['page' => $page, 'per_page' => $per, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $per))];
    }
}
