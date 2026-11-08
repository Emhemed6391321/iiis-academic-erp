<?php

namespace App\Services\Marks;

use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;

/**
 * Read-only contract offered to feature 005 (contracts/internal-services.md): the raw marks of one enrollment that
 * may be computed from, i.e. only cells of sheets in an approved state ({@see MarkSheet::isApproved()}: branch_approved
 * when no central step is required, central_approved otherwise). Draft, returned, awaiting-central and re-approval
 * sheets never leak into results. The caller is responsible for authorising the request; branch scoping is not
 * applied here because results are computed centrally.
 */
class MarkReader
{
    /**
     * @param  ?string  $round  FIRST / SECOND / SPECIAL / SUPPLEMENTARY, or null for every round
     * @return array<int, array{mark_id: int, sheet_id: int, subject_id: int, period_key: string, component: string, round: string, value: ?float, status: string, max_value: ?float}>
     */
    public function approvedMarksFor(int $enrollmentId, ?string $round = null): array
    {
        $query = Mark::withoutGlobalScopes()
            ->join('mark_sheets', 'mark_sheets.id', '=', 'marks.mark_sheet_id')
            ->where('marks.enrollment_id', $enrollmentId)
            ->whereNull('marks.import_voided_at')->whereNull('mark_sheets.import_voided_at') // a rolled-back import never feeds a result (007 US11)
            ->where('marks.roster_state', Mark::ROSTER_ACTIVE)
            ->where('marks.entry_status', '!=', Mark::EMPTY)
            ->where(function ($q): void {
                $q->where('mark_sheets.status', MarkSheet::STATUS_CENTRAL_APPROVED)
                    ->orWhere(function ($q) {
                        $q->where('mark_sheets.status', MarkSheet::STATUS_BRANCH_APPROVED)->where('mark_sheets.requires_central', false);
                    });
            })
            ->orderBy('mark_sheets.subject_id')->orderBy('mark_sheets.period_key')->orderBy('marks.id')
            ->select('marks.id as mark_id', 'marks.raw_value', 'marks.entry_status', 'marks.max_value', 'mark_sheets.id as sheet_id', 'mark_sheets.subject_id',
                'mark_sheets.period_key', 'mark_sheets.component', 'mark_sheets.round');
        if ($round !== null) {
            $query->where('mark_sheets.round', $round);
        }

        return $query->get()->map(fn ($r) => [
            'mark_id' => (int) $r->mark_id,
            'sheet_id' => (int) $r->sheet_id,
            'subject_id' => (int) $r->subject_id,
            'period_key' => $r->period_key,
            'component' => $r->component,
            'round' => $r->round,
            'value' => $r->raw_value !== null ? (float) $r->raw_value : null,
            'status' => $r->entry_status,
            'max_value' => $r->max_value !== null ? (float) $r->max_value : null,
        ])->all();
    }
}
