<?php

namespace App\Listeners\Results;

use App\Events\SheetCentralApproved;
use App\Models\Marks\Mark;
use App\Services\Results\AppealService;
use App\Services\Results\ResultComputationService;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Central approval of a sheet: try to compute the results of the enrollments on it. An enrollment that still lacks an approved
 * cell simply stays incomplete (no row), so every central approval can safely try again; computing twice is a no-op.
 *
 * Unlock cycles (appeal corrections) finished on the sheet are completed first, whatever the module switch: their results are
 * already approved and announced, and only this approval makes the corrected cell final (AppealService::onSheetCentralApproved).
 *
 * The general computation runs only while the results module is open. Neither step ever fails the approval that raised the
 * event: a problem here (for example a year with no published rule set) is logged and the explicit "compute" action reports it.
 */
final class SheetCentralApprovedListener
{
    public function __construct(private readonly ResultComputationService $results, private readonly AppealService $appeals) {}

    public function handle(SheetCentralApproved $event): void
    {
        try {
            $this->appeals->onSheetCentralApproved($event->sheetId);
        } catch (Throwable $e) {
            Log::warning('Corrected results were not recomputed after central approval of a sheet', ['sheet_id' => $event->sheetId, 'error' => $e->getMessage()]);
        }

        if (! FeatureSwitch::isOpenForEveryone('results_rollover') || ! ResultComputationService::supports($event->round)) {
            return;
        }

        try {
            $ids = Mark::withoutGlobalScopes()->where('mark_sheet_id', $event->sheetId)
                ->where('roster_state', Mark::ROSTER_ACTIVE)->orderBy('enrollment_id')->pluck('enrollment_id')->unique()->values()->all();
            if ($ids !== []) {
                $this->results->computeMany($ids, $event->round, null, $event->branchId, $event->academicYearId);
            }
        } catch (Throwable $e) {
            Log::warning('Results were not computed after central approval of a sheet', [
                'sheet_id' => $event->sheetId, 'academic_year_id' => $event->academicYearId, 'error' => $e->getMessage(),
            ]);
        }
    }
}
