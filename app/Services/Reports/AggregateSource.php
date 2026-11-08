<?php

namespace App\Services\Reports;

use App\Exceptions\Reports\ReportException;
use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The single reader of the aggregate tables for the statistics reports: applies the year / level / round / gender / type
 * filters, the approval rule (official = APPROVED only; PRELIMINARY only when asked for and permitted) and the branch scope.
 * A branch user is ALWAYS limited to the own branch here, whatever the filters say (Constitution III, defence in depth).
 */
class AggregateSource
{
    /** @return list<string> */
    public function states(array $filters): array
    {
        return ($filters['include_preliminary'] ?? false) ? ['APPROVED', 'PRELIMINARY'] : ['APPROVED'];
    }

    /** @return int[] the academic years a request covers (one year, a range by start date, or every year when open ended) */
    public function years(array $filters, bool $required = true): array
    {
        if (($filters['academic_year_id'] ?? null) !== null) {
            return [(int) $filters['academic_year_id']];
        }
        if (($filters['year_from'] ?? null) === null && ($filters['year_to'] ?? null) === null) {
            if ($required) {
                throw ReportException::validation('academic_year_id', 'حدّد العام الدراسي.');
            }

            return AcademicYear::query()->orderBy('start_date')->pluck('id')->map(fn ($v) => (int) $v)->all();
        }
        $from = $filters['year_from'] === null ? null : AcademicYear::query()->whereKey($filters['year_from'])->value('start_date');
        $to = $filters['year_to'] === null ? null : AcademicYear::query()->whereKey($filters['year_to'])->value('start_date');

        return AcademicYear::query()->orderBy('start_date')
            ->when($from !== null, fn ($q) => $q->where('start_date', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('start_date', '<=', $to))
            ->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    /** Student-level aggregates (students_count > 0 only) with every shared filter applied. */
    public function students(array $filters, User $user, array $years): Builder
    {
        return $this->scoped(DB::table('result_aggregates')->where('students_count', '>', 0), $filters, $user, $years, true);
    }

    /** Subject-level aggregates (entered_count > 0 only). */
    public function subjects(array $filters, User $user, array $years): Builder
    {
        return $this->scoped(DB::table('subject_result_aggregates')->where('entered_count', '>', 0), $filters, $user, $years, true);
    }

    private function scoped(Builder $q, array $filters, User $user, array $years, bool $gender): Builder
    {
        $q->whereIn('academic_year_id', $years)->whereIn('approval_state', $this->states($filters));
        if (! $user->hasGlobalAccessScope()) {
            $q->where('branch_id', (int) ($user->branch_id ?? -1)); // never trust the filter alone
        } elseif (($filters['branch_id'] ?? null) !== null) {
            $q->where('branch_id', (int) $filters['branch_id']);
        }
        if (($filters['study_level_id'] ?? null) !== null) {
            $q->where('study_level_id', (int) $filters['study_level_id']);
        }
        if (($filters['round'] ?? null) !== null) {
            $q->where('round', $filters['round']);
        }
        if (($filters['enrollment_type'] ?? null) !== null) {
            $q->where('enrollment_type', $filters['enrollment_type']);
        }
        if ($gender && in_array($filters['gender'] ?? 'ALL', ['MALE', 'FEMALE'], true)) {
            $q->where('gender', $filters['gender']);
        }

        return $q;
    }

    /** @return array<int, string> branch id => name */
    public function branchNames(): array
    {
        return Branch::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * The common `meta` of an aggregate report: filters, timestamps, the approval note (which branches have no centrally approved
     * result for the selection yet), the partial-data flag.
     *
     * @return array<string, mixed>
     */
    public function meta(array $filters, User $user, array $years, array $extra = []): array
    {
        $branchScope = $user->hasGlobalAccessScope() ? ($filters['branch_id'] ?? null) : (int) ($user->branch_id ?? -1);

        $slices = DB::table('aggregate_slices')->whereIn('academic_year_id', $years)
            ->when($branchScope !== null, fn ($q) => $q->where('branch_id', $branchScope))
            ->when(($filters['study_level_id'] ?? null) !== null, fn ($q) => $q->where('study_level_id', $filters['study_level_id']))
            ->when(($filters['round'] ?? null) !== null, fn ($q) => $q->where('round', $filters['round']))
            ->get(['branch_id', 'approval_state', 'is_partial', 'built_at', 'status']);

        $approvedBranches = $slices->where('approval_state', 'APPROVED')->pluck('branch_id')->unique();
        $candidates = DB::table('student_enrollments')->whereIn('academic_year_id', $years)->whereNull('voided_at')
            ->whereRaw("coalesce(import_voided_at, '') = ''") // voided by an import rollback (written so SQLite keeps the year / branch index)
            ->when($branchScope !== null, fn ($q) => $q->where('branch_id', $branchScope))->distinct()->pluck('branch_id');
        $unapproved = $candidates->diff($approvedBranches)->values();
        $names = $this->branchNames();
        $official = $slices->whereIn('approval_state', $this->states($filters));
        $asOf = $official->pluck('built_at')->filter()->max();

        return $extra + [
            'filters' => array_filter($filters, fn ($v, $k) => $v !== null && ! in_array($k, ['page', 'per_page'], true), ARRAY_FILTER_USE_BOTH),
            'generated_at' => now()->toIso8601String(),
            'data_as_of' => $asOf === null ? null : \Illuminate\Support\Carbon::parse($asOf)->toIso8601String(),
            'approval' => [
                'approved_branches' => $approvedBranches->count(),
                'unapproved_branches' => $unapproved->count(),
                'unapproved_names' => $unapproved->map(fn ($id) => $names[$id] ?? (string) $id)->sort()->values()->all(),
            ],
            'includes_preliminary' => (bool) ($filters['include_preliminary'] ?? false),
            'is_partial' => $official->contains(fn ($s) => (bool) $s->is_partial),
            'stale_slices' => $official->whereIn('status', ['STALE', 'FAILED'])->count(),
            'notes' => [],
        ];
    }

    /** Sum of generations of the slices in scope: any rebuild changes it, which invalidates the cache without a manual delete (R6). */
    public function generation(array $years): string
    {
        $r = DB::table('aggregate_slices')->whereIn('academic_year_id', $years)->selectRaw('count(*) as c, coalesce(sum(generation), 0) as g')->first();

        return $r->c . '.' . $r->g;
    }
}
