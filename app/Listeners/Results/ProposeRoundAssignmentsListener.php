<?php

namespace App\Listeners\Results;

use App\Events\ResultsComputed;
use App\Models\Results\EnrollmentResult;
use App\Services\Results\RoundAssignmentService;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Results of a branch were computed: refresh the round proposals from the stored results (a new FIRST result proposes the second
 * round or special exam, a changed one cancels what is no longer needed, a failed SECOND / SPECIAL result may propose the
 * supplementary round when the year enables it). Idempotent; runs only while the results module is open and never fails the
 * computation that raised the event.
 */
final class ProposeRoundAssignmentsListener
{
    public function __construct(private readonly RoundAssignmentService $rounds) {}

    public function handle(ResultsComputed $event): void
    {
        if (! FeatureSwitch::isOpenForEveryone('results_rollover') || ! in_array($event->round, [EnrollmentResult::ROUND_FIRST, EnrollmentResult::ROUND_SECOND, EnrollmentResult::ROUND_SPECIAL], true)) {
            return;
        }

        try {
            $this->rounds->propose($event->branchId, $event->academicYearId);
        } catch (Throwable $e) {
            Log::warning('Round assignments were not refreshed after a computation', [
                'branch_id' => $event->branchId, 'academic_year_id' => $event->academicYearId, 'round' => $event->round, 'error' => $e->getMessage(),
            ]);
        }
    }
}
