<?php

namespace App\Listeners;

use App\Events\BranchResultsFinalized;
use App\Events\CentralResultsApproved;
use App\Events\ResultsChanged;
use App\Services\Reports\AggregateRebuilder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Feature 008 (INTEGRATION 4.8): keeps the derived report aggregates in step with 005 / 007.
 *   BranchResultsFinalized      -> the branch's slices (PRELIMINARY)
 *   CentralResultsApproved      -> APPROVED (branch / round / level optional: absent = every slice of the year)
 *   ResultsChanged              -> rebuild
 *   HistoricalImportExecuted    -> years x branches, every level and round that has results (imported years have no 005 events)
 * Each target slice is marked STALE first; then ONE in-process rebuild is tried (config reports.inline_rebuild). A failure is
 * swallowed: the slice stays FAILED/STALE and the scheduled `reports:rebuild-aggregates --stale` repairs it, so approving
 * results never fails because of a report and nothing depends on a queue worker. Synchronous and idempotent.
 * Registered in AppServiceProvider (explicit methods; the 007 event is wired by class name so this works before 007 is merged).
 */
class RefreshAggregatesOnApproval
{
    public function __construct(private readonly AggregateRebuilder $rebuilder) {}

    public function onBranchFinalized(BranchResultsFinalized $event): void
    {
        $this->refresh([$event->academicYearId], [$event->branchId], [$event->round], $event->studyLevelIds === [] ? null : $event->studyLevelIds);
    }

    public function onCentralApproved(CentralResultsApproved $event): void
    {
        $this->refresh([$event->academicYearId], $event->branchId === null ? null : [$event->branchId], $event->round === null ? null : [$event->round], $event->studyYearId === null ? null : [$event->studyYearId]);
    }

    public function onResultsChanged(ResultsChanged $event): void
    {
        $this->refresh([$event->academicYearId], [$event->branchId], [$event->round], $event->studyLevelId === null ? null : [$event->studyLevelId]);
    }

    /** @param  object  $event  App\Events\HistoricalImportExecuted (007): batchId, academicYearIds[], branchIds[] */
    public function onHistoricalImport(object $event): void
    {
        $years = array_values(array_map('intval', (array) ($event->academicYearIds ?? [])));
        $branches = array_values(array_map('intval', (array) ($event->branchIds ?? [])));
        $this->refresh($years === [] ? null : $years, $branches === [] ? null : $branches, null, null);
    }

    /**
     * @param  ?int[]  $years
     * @param  ?int[]  $branches
     * @param  ?string[]  $rounds
     * @param  ?int[]  $levels
     */
    private function refresh(?array $years, ?array $branches, ?array $rounds, ?array $levels): void
    {
        try {
            $targets = $this->rebuilder->discover($years, $branches, $rounds, $levels);
            foreach ($targets as [$y, $b, $l, $r]) {
                $this->rebuilder->markStale($y, $b, $l, $r);
            }
            if (config('reports.inline_rebuild', true)) {
                foreach ($targets as [$y, $b, $l, $r]) {
                    $this->rebuilder->rebuildOne($y, $b, $l, $r); // never throws
                }
            }
        } catch (Throwable $e) {
            Log::warning('reports: تعذّر تحديث المجاميع بعد حدث النتائج: ' . $e->getMessage());
        }
    }
}
