<?php

namespace App\Listeners\Results;

use App\Events\SheetCentralApproved;
use App\Models\Marks\Mark;
use App\Services\Results\ResultComputationService;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Central approval of a sheet: try to compute the results of the enrollments on it. An enrollment that still lacks an approved
 * cell simply stays incomplete (no row), so every central approval can safely try again; computing twice is a no-op.
 *
 * It runs only while the results module is open, and it never fails the approval that raised the event: a problem here (for
 * example a year with no published rule set) is logged and the explicit "compute" action reports it to a person.
 */
final class SheetCentralApprovedListener
{
    public function __construct(private readonly ResultComputationService $results) {}

    public function handle(SheetCentralApproved $event): void
    {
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
