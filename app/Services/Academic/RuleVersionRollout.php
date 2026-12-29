<?php

namespace App\Services\Academic;

use App\Domain\Rules\Snapshot\RuleSetSnapshot;
use App\Models\BranchNotice;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRelease;
use App\Models\Results\SubjectResult;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Models\User;
use App\Services\Marks\SheetFactory;
use App\Services\Marks\SheetStateMachine;
use App\Services\Results\RoundAssignmentService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One rule-set version is in force per year (owner decision 2026-12-29). When a version is published, every mark sheet of the
 * year follows it: the cells take its limits, an approved sheet with a mark the new rules refuse goes back to the branch, and
 * computed results wait for a recompute. No mark is changed or deleted. A branch whose results were finally approved keeps the
 * version it was judged by.
 */
final class RuleVersionRollout
{
    private const APPROVED = [MarkSheet::STATUS_BRANCH_APPROVED, MarkSheet::STATUS_CENTRAL_APPROVED];

    public function __construct(
        private readonly RuleSetResolver $rules,
        private readonly RoundAssignmentService $rounds,
        private readonly SheetStateMachine $machine,
    ) {}

    /**
     * Moves the year's sheets and results to the version (inside the caller's transaction). Without an actor nothing is written
     * and the same counts tell what publishing would do.
     *
     * @return array{sheets: int, cells: int, conflicts: int, returned: int, results: int, final_branches: int}
     */
    public function run(RuleSetSnapshot $snapshot, ?User $actor): array
    {
        $yearId = $snapshot->academicYearId;
        $final = ResultRelease::finalBranchIds($yearId);
        $levels = StudyYear::query()->pluck('level_order', 'id');
        $sheets = MarkSheet::withoutGlobalScopes()->where('academic_year_id', $yearId)->where('source', MarkSheet::SOURCE_ENTRY)
            ->whereNull('import_voided_at')->whereNotIn('branch_id', $final)->orderBy('id')->get();

        $cells = 0;
        $conflicts = []; // sheet id => marks the new rules refuse
        $returns = [];   // approved sheets that have to be corrected
        foreach ($sheets->groupBy(fn (MarkSheet $s) => implode('|', [$s->study_level_id, $s->subject_id, $s->period_key, $s->round, $s->component])) as $group) {
            $level = (int) $levels[$group->first()->study_level_id];
            foreach ($group->chunk(200) as $part) {
                $cells += $this->moveCells($snapshot, $level, $part->keyBy('id'), $actor !== null, $conflicts, $returns);
                if ($actor !== null) {
                    MarkSheet::withoutGlobalScopes()->whereIn('id', $part->pluck('id')->all())->update(['rule_set_version_id' => $snapshot->versionId, 'updated_at' => now()]);
                    // an approved sheet that stays approved keeps the approval it went through
                    $open = $part->reject(fn (MarkSheet $s) => in_array($s->status, self::APPROVED, true) && ! isset($returns[$s->id]));
                    MarkSheet::withoutGlobalScopes()->whereIn('id', $open->pluck('id')->all())
                        ->update(['requires_central' => $this->rules->requiresCentral($snapshot, $part->first()->period_key, $part->first()->round, $level)]);
                }
            }
        }

        if ($actor !== null) {
            $this->sendBack($snapshot->versionNo, $sheets, $conflicts, $returns, $actor);
        }

        return [
            'sheets' => $sheets->count(), 'cells' => $cells, 'conflicts' => array_sum($conflicts), 'returned' => count($returns),
            'results' => $this->staleResults($yearId, $actor !== null), 'final_branches' => count($final),
        ];
    }

    /** Computed results that are not finally approved no longer stand; they keep their last values until the branch computes again. */
    public function staleResults(int $yearId, bool $write = true): int
    {
        $final = ResultRelease::finalBranchIds($yearId);
        $results = EnrollmentResult::withoutGlobalScopes()->where('academic_year_id', $yearId)->whereNotIn('branch_id', $final)
            ->where('source', EnrollmentResult::SOURCE_COMPUTED)->where('state', EnrollmentResult::STATE_COMPUTED);
        if (! $write) {
            return $results->count();
        }
        SubjectResult::withoutGlobalScopes()->whereNotIn('branch_id', $final)
            ->whereIn('enrollment_id', StudentEnrollment::withoutGlobalScopes()->where('academic_year_id', $yearId)->select('id'))
            ->where('source', SubjectResult::SOURCE_COMPUTED)->where('state', SubjectResult::STATE_COMPUTED)
            ->update(['state' => SubjectResult::STATE_STALE, 'updated_at' => now()]);

        return $results->update(['state' => EnrollmentResult::STATE_STALE, 'updated_at' => now()]);
    }

    /**
     * Sheets of the year that hold a mark above its limit, or a mark of a student whose enrollment type has no rule. The branch
     * scope of the signed-in user applies.
     *
     * @return Collection<int, MarkSheet> each with marks_count
     */
    public function sheetsToCorrect(int $yearId): Collection
    {
        return MarkSheet::query()->where('academic_year_id', $yearId)->where('source', MarkSheet::SOURCE_ENTRY)->whereNull('import_voided_at')
            ->whereHas('marks', fn ($q) => $q->withoutGlobalScopes()->refusedByLimit())
            ->withCount(['marks' => fn ($q) => $q->withoutGlobalScopes()->refusedByLimit()])
            ->with(['branch', 'level', 'subject'])
            ->orderBy('branch_id')->orderBy('study_level_id')->orderBy('subject_id')->orderBy('id')->get();
    }

    /** Sheets still bound to a version other than the one in force (opened before 2.45.0); finally approved branches are left out. */
    public function sheetsOnOtherVersions(int $yearId, int $versionId): int
    {
        return MarkSheet::query()->where('academic_year_id', $yearId)->where('source', MarkSheet::SOURCE_ENTRY)->whereNull('import_voided_at')
            ->whereNotIn('branch_id', ResultRelease::finalBranchIds($yearId))->where('rule_set_version_id', '!=', $versionId)->count();
    }

    /**
     * The cells of sheets that share level, subject, period, round and component.
     *
     * @param  Collection<int, MarkSheet>  $sheets  keyed by id
     * @param  array<int, int>  $conflicts
     * @param  array<int, true>  $returns
     * @return int cells whose limits differ
     */
    private function moveCells(RuleSetSnapshot $snapshot, int $level, Collection $sheets, bool $write, array &$conflicts, array &$returns): int
    {
        $sheet = $sheets->first();
        $rows = DB::table('marks as m')->join('student_enrollments as e', 'e.id', '=', 'm.enrollment_id')->join('students as s', 's.id', '=', 'e.student_id')
            ->whereIn('m.mark_sheet_id', $sheets->keys()->all())->whereNull('m.import_voided_at')->orderBy('m.id')
            ->get(['m.id', 'm.mark_sheet_id', 'm.enrollment_id', 'm.raw_value', 'm.entry_status', 'm.max_value', 'm.min_value', 'm.is_required', 'm.roster_state', 'e.enrollment_type', 's.computer_exempt']);
        $excused = $sheet->round === 'SECOND' ? $this->rounds->excusedResitSubjects($rows->pluck('enrollment_id')->all()) : [];

        $limits = [];
        $updates = [];
        foreach ($rows as $row) {
            $uncapped = $sheet->round === 'SPECIAL' || in_array((int) $sheet->subject_id, $excused[$row->enrollment_id] ?? [], true);
            $key = $row->enrollment_type . '|' . (int) $row->computer_exempt . '|' . (int) $uncapped;
            $new = $limits[$key] ??= $this->rules->cellLimits($snapshot, $level, (int) $sheet->subject_id, (string) $row->enrollment_type,
                SheetFactory::limitComponent($sheet->component), $sheet->period_key, (bool) $row->computer_exempt, $uncapped);

            if (self::money($row->max_value) !== $new['max_value'] || self::money($row->min_value) !== $new['min_value'] || (bool) $row->is_required !== $new['is_required']) {
                $updates[$key]['set'] = $new;
                $updates[$key]['ids'][] = $row->id;
            }
            if ($row->roster_state !== Mark::ROSTER_ACTIVE) {
                continue;
            }
            $entered = $row->entry_status !== Mark::EMPTY;
            $refused = $entered && ($new['max_value'] === null || ($row->raw_value !== null && (float) $row->raw_value > (float) $new['max_value']));
            if ($refused) {
                $conflicts[$row->mark_sheet_id] = ($conflicts[$row->mark_sheet_id] ?? 0) + 1;
            }
            $nowMissing = ! $entered && $new['is_required'] && ! $row->is_required;
            if (($refused || $nowMissing) && in_array($sheets[$row->mark_sheet_id]->status, self::APPROVED, true)) {
                $returns[$row->mark_sheet_id] = true;
            }
        }

        foreach ($write ? $updates : [] as $update) {
            foreach (array_chunk($update['ids'], 500) as $ids) {
                // the new cell version tells an editor with the sheet open that the limits moved
                Mark::withoutGlobalScopes()->whereIn('id', $ids)->update($update['set'] + ['version' => DB::raw('version + 1'), 'updated_at' => now()]);
            }
        }

        return array_sum(array_map(fn (array $u) => count($u['ids']), $updates));
    }

    /**
     * @param  Collection<int, MarkSheet>  $sheets
     * @param  array<int, int>  $conflicts
     * @param  array<int, true>  $returns
     */
    private function sendBack(int $versionNo, Collection $sheets, array $conflicts, array $returns, User $actor): void
    {
        $branches = [];
        foreach ($sheets as $sheet) {
            $marks = $conflicts[$sheet->id] ?? 0;
            $back = isset($returns[$sheet->id]);
            if ($marks === 0 && ! $back) {
                continue;
            }
            if ($back) {
                $this->machine->returnForRules($sheet, $actor, $marks > 0
                    ? "تغيّرت قواعد الدرجات (الإصدار {$versionNo}). في الكشف درجات لا تناسب القاعدة الجديدة، عددها {$marks}. صحّحها ثم أعد الاعتماد."
                    : "تغيّرت قواعد الدرجات (الإصدار {$versionNo}). صارت في الكشف خانات مطلوبة لم تُرصد. أكملها ثم أعد الاعتماد.");
            }
            $branches[$sheet->branch_id]['marks'] = ($branches[$sheet->branch_id]['marks'] ?? 0) + $marks;
            $branches[$sheet->branch_id]['sheets'] = ($branches[$sheet->branch_id]['sheets'] ?? 0) + 1;
            $branches[$sheet->branch_id]['returned'] = ($branches[$sheet->branch_id]['returned'] ?? 0) + (int) $back;
        }
        foreach ($branches as $branchId => $n) {
            BranchNotice::notify((int) $branchId, 'تغيّرت قواعد الدرجات',
                "كشوف تحتاج مراجعة: {$n['sheets']}، ودرجات لا تناسب القاعدة الجديدة: {$n['marks']}، وكشوف أُعيدت بعد اعتمادها: {$n['returned']}. صحّحها من شاشة الرصد ثم اعتمد الكشوف.");
        }
    }

    private static function money(mixed $value): ?string
    {
        return $value === null ? null : number_format((float) $value, 2, '.', '');
    }
}
