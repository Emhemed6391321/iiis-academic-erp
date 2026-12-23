<?php

namespace App\Services\Results;

use App\Contracts\Results\ResultRow;
use App\Contracts\Results\ResultsReadModel;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRelease;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Models\User;
use App\Services\Academic\NoEffectiveRuleSet;
use App\Services\Academic\RuleSetResolver;

/**
 * JSON listings of one release (general sheet, pass / fail lists, success sheets). The rows come from ResultsReadModel, so
 * "passed" and "approved" are the ones derived by 005 once; this class only adds names and Arabic labels. Printing / PDF is 006.
 */
class ReleaseListingService
{
    public function __construct(private readonly ResultsReadModel $results, private readonly RuleSetResolver $rules) {}

    /** @return array{release: array<string,mixed>, approval_state: string, rows: list<array<string,mixed>>} */
    public function generalSheet(int $branchId, int $yearId, string $round, ?User $viewer = null): array
    {
        $rows = $this->rows($branchId, $yearId, $round, $viewer);

        return $this->mark($viewer, [
            'release' => $this->releaseSummary($branchId, $yearId, $round),
            'approval_state' => $rows === [] ? $this->approvalOf($branchId, $yearId, $round) : $rows[0]['approval_state'],
            'rows' => $rows,
        ]);
    }

    /** @return array{release: array<string,mixed>, passed: list<array<string,mixed>>, failed: list<array<string,mixed>>, other: list<array<string,mixed>>} */
    public function passFailLists(int $branchId, int $yearId, string $round, ?User $viewer = null): array
    {
        $rows = $this->rows($branchId, $yearId, $round, $viewer);

        return $this->mark($viewer, [
            'release' => $this->releaseSummary($branchId, $yearId, $round),
            'passed' => $this->only($rows, fn ($r) => $r['stat_outcome'] === 'PASSED'),
            'failed' => $this->only($rows, fn ($r) => $r['stat_outcome'] === 'FAILED'),
            'other' => $this->only($rows, fn ($r) => ! in_array($r['stat_outcome'], ['PASSED', 'FAILED'], true)),
        ]);
    }

    /** @return array{release: array<string,mixed>, levels: list<array<string,mixed>>} */
    public function successSheets(int $branchId, int $yearId, string $round, ?User $viewer = null): array
    {
        $passed = $this->only($this->rows($branchId, $yearId, $round, $viewer), fn ($r) => $r['stat_outcome'] === 'PASSED');
        $levels = [];
        foreach (collect($passed)->groupBy('level_order')->sortKeys() as $order => $group) {
            // owner decision 2026-11-11: by name (rows() already orders by name, then academic number)
            $sorted = $group->values();
            $levels[] = [
                'level_order' => (int) $order, 'level_name' => $group->first()['level_name'],
                'rows' => $sorted->map(fn ($r, $i) => ['serial' => $i + 1] + $r)->all(),
            ];
        }

        return $this->mark($viewer, ['release' => $this->releaseSummary($branchId, $yearId, $round), 'levels' => $levels]);
    }

    /** A user limited to sections is told the listing is theirs only. @param array<string,mixed> $payload @return array<string,mixed> */
    private function mark(?User $viewer, array $payload): array
    {
        return $viewer !== null && $viewer->isSectionRestricted() ? $payload + ['section_restricted' => true, 'section_note' => ResultSectionScope::ONLY_MINE_NOTE] : $payload;
    }

    /** @return array<string, mixed> */
    public function releaseSummary(int $branchId, int $yearId, string $round): array
    {
        $release = ResultRelease::withoutGlobalScopes()->where('branch_id', $branchId)->where('academic_year_id', $yearId)->where('round', $round)->first();

        return self::summary($release, $branchId, $yearId, $round);
    }

    /** @return array<string, mixed> */
    public static function summary(?ResultRelease $release, int $branchId, int $yearId, string $round): array
    {
        $state = $release?->state ?? ResultRelease::STATE_NONE;
        // after a reopen the old announcement data is history, not current
        $announced = $state === ResultRelease::STATE_ANNOUNCED;
        $decision = $release?->administrative_decision_id === null || $state === ResultRelease::STATE_NONE ? null
            : \App\Models\AdministrativeDecision::query()->whereKey($release->administrative_decision_id)->value('decision_number');

        return [
            'id' => $release?->id, 'branch_id' => $branchId, 'academic_year_id' => $yearId, 'round' => $round,
            'round_label' => ResultLabels::round($round),
            'state' => $state, 'state_label' => ReleaseLabels::state($state),
            'branch_ready_at' => $release?->branch_ready_at?->toIso8601String(),
            'central_approved_at' => $release?->central_approved_at?->toIso8601String(),
            'decision_number' => $decision,
            'announced_at' => $announced ? $release?->announced_at?->toIso8601String() : null,
            'appeal_deadline_at' => $announced ? $release?->appeal_deadline_at?->format('Y-m-d H:i:s') : null,
            'appeal_days' => $announced ? $release?->appeal_days_snapshot : null, 'appeal_max_subjects' => $announced ? $release?->appeal_max_subjects_snapshot : null,
            'reopened_at' => $release?->reopened_at?->toIso8601String(),
            'reopen_count' => (int) ($release?->reopen_count ?? 0),
            'previous_decision_number' => $release?->previous_decision_number,
        ];
    }

    /** @return list<array<string,mixed>> */
    private function rows(int $branchId, int $yearId, string $round, ?User $viewer = null): array
    {
        $slice = iterator_to_array($this->results->slice($yearId, $branchId, null, $round), false);
        if ($viewer !== null && $viewer->isSectionRestricted() && $slice !== []) {
            $mine = array_flip(ResultSectionScope::visibleIds($viewer, array_map(fn (ResultRow $r) => $r->enrollment_id, $slice)));
            $slice = array_values(array_filter($slice, fn (ResultRow $r) => isset($mine[$r->enrollment_id])));
        }
        if ($slice === []) {
            return [];
        }
        $ids = array_map(fn (ResultRow $r) => $r->enrollment_id, $slice);
        $outcomes = EnrollmentResult::withoutGlobalScopes()->whereIn('enrollment_id', $ids)->where('round', $round)->pluck('outcome', 'enrollment_id');
        $enrollments = StudentEnrollment::withoutGlobalScopes()->whereIn('id', $ids)->get()->keyBy('id');
        $students = Student::withoutGlobalScopes()->whereIn('id', $enrollments->pluck('student_id'))->get()->keyBy('id');
        $levels = StudyYear::all()->keyBy('id');
        $bands = $this->bandLabels($yearId);

        $out = [];
        foreach ($slice as $r) {
            $student = $students[$enrollments[$r->enrollment_id]->student_id] ?? null;
            $level = $levels[$r->study_level_id] ?? null;
            $out[] = [
                'enrollment_id' => $r->enrollment_id,
                'student_name' => $student?->full_name, 'academic_number' => $student?->academic_number,
                'level_order' => (int) ($level?->level_order ?? 0), 'level_name' => $level?->name,
                'enrollment_type' => $r->enrollment_type, 'enrollment_type_label' => ResultLabels::enrollmentType($r->enrollment_type),
                'outcome' => $outcomes[$r->enrollment_id] ?? null, 'outcome_label' => ResultLabels::outcome($outcomes[$r->enrollment_id] ?? null),
                'stat_outcome' => $r->stat_outcome,
                'percentage' => $r->percentage, 'grade_band' => $r->band_code, 'grade_band_label' => $bands[$r->band_code] ?? null,
                'approval_state' => $r->approval_state,
            ];
        }
        // by level, then by name; the academic number keeps students with the same name in a fixed order
        usort($out, fn ($a, $b) => $a['level_order'] <=> $b['level_order'] ?: \App\Services\Marks\SeatNumberGenerator::compareNames($a['student_name'], $b['student_name']) ?: strcmp((string) $a['academic_number'], (string) $b['academic_number']));

        return $out;
    }

    private function approvalOf(int $branchId, int $yearId, string $round): string
    {
        $state = ResultRelease::withoutGlobalScopes()->where('branch_id', $branchId)->where('academic_year_id', $yearId)->where('round', $round)->value('state');

        return in_array($state, [ResultRelease::STATE_CENTRAL_APPROVED, ResultRelease::STATE_ANNOUNCED], true) ? 'APPROVED' : 'PRELIMINARY';
    }

    /** @return array<string, string> */
    private function bandLabels(int $yearId): array
    {
        try {
            return collect($this->rules->effectiveFor($yearId)->policy->gradeBands)->mapWithKeys(fn ($b) => [$b->key => $b->label])->all();
        } catch (NoEffectiveRuleSet) {
            return [];
        }
    }

    /**
     * @param  list<array<string,mixed>>  $rows
     * @return list<array<string,mixed>>
     */
    private function only(array $rows, callable $keep): array
    {
        return array_values(array_filter($rows, $keep));
    }
}
