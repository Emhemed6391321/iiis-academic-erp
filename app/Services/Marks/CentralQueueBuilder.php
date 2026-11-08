<?php

namespace App\Services\Marks;

use App\Models\Branch;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\StudyYear;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The central approval queue (US4): ENTRY sheets that the branch approved and whose period requires central approval
 * (requires_central is frozen on the sheet from RuleSetResolver::requiresCentral at creation). Imported history never
 * appears (INTEGRATION 4.7). Branch scope is lifted explicitly here, and only for HQ users: the caller must have
 * passed the marks.approve_central permission and {@see self::canSee()}.
 */
class CentralQueueBuilder
{
    public static function canSee(User $user): bool
    {
        return $user->hasGlobalAccessScope();
    }

    /** @return array<int, array<string, mixed>> */
    public function build(User $user, Request $request): array
    {
        $query = MarkSheet::withoutGlobalScopes()
            ->where('source', MarkSheet::SOURCE_ENTRY)
            ->where('requires_central', true)
            ->where('status', MarkSheet::STATUS_BRANCH_APPROVED)
            ->orderBy('branch_approved_at')->orderBy('id');

        foreach (['branch_id' => 'branch_id', 'level' => 'study_level_id', 'period' => 'period_key', 'year' => 'academic_year_id'] as $param => $column) {
            if ($request->filled($param)) {
                $query->where($column, $request->input($param));
            }
        }
        if (! $user->hasPermission('marks.enter_diploma')) {
            $query->where('component', '!=', MarkSheet::COMPONENT_DIPLOMA_EXAM);
        }

        $sheets = $query->limit(500)->get();
        $branches = Branch::withoutGlobalScopes()->whereIn('id', $sheets->pluck('branch_id'))->pluck('name', 'id');
        $levels = StudyYear::whereIn('id', $sheets->pluck('study_level_id'))->pluck('name', 'id');
        $subjects = Subject::whereIn('id', $sheets->pluck('subject_id'))->get()->keyBy('id');
        $approvers = User::withoutGlobalScopes()->whereIn('id', $sheets->pluck('branch_approved_by')->filter())->pluck('name', 'id');
        $counts = Mark::withoutGlobalScopes()->importVisible()->whereIn('mark_sheet_id', $sheets->pluck('id'))->where('roster_state', Mark::ROSTER_ACTIVE)
            ->selectRaw('mark_sheet_id, count(*) as c')->groupBy('mark_sheet_id')->pluck('c', 'mark_sheet_id');

        return $sheets->map(fn (MarkSheet $s): array => [
            'id' => $s->id,
            'branch_id' => $s->branch_id,
            'branch_name' => $branches[$s->branch_id] ?? null,
            'study_level_id' => $s->study_level_id,
            'level_name' => $levels[$s->study_level_id] ?? null,
            'subject_id' => $s->subject_id,
            'subject_name' => $subjects[$s->subject_id]?->nameIn($s->academic_year_id),
            'period_key' => $s->period_key,
            'round' => $s->round,
            'component' => $s->component,
            'status' => $s->status,
            'reapproval' => (bool) $s->reapproval,
            'students_count' => (int) ($counts[$s->id] ?? 0),
            'branch_approved_at' => $s->branch_approved_at ? Carbon::parse($s->branch_approved_at)->toDateTimeString() : null,
            'branch_approved_by_name' => $approvers[$s->branch_approved_by] ?? null,
            'version' => (int) $s->version,
        ])->values()->all();
    }
}
