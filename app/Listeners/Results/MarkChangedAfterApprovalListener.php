<?php

namespace App\Listeners\Results;

use App\Events\MarkChangedAfterApproval;
use App\Services\Results\ResultComputationService;

/**
 * A mark changed after its sheet was approved (004 single-cell unlock cycle): the stored results of that enrollment no longer
 * match the marks, so they are flagged STALE and audited. Idempotent: a row that is already STALE is not touched again.
 * Registered by Laravel's listener discovery (handle() type-hint), like FreezeRuleSetOnCentralApproval.
 */
final class MarkChangedAfterApprovalListener
{
    public function __construct(private readonly ResultComputationService $results) {}

    public function handle(MarkChangedAfterApproval $event): void
    {
        $this->results->markStale($event->enrollmentId, $event->round, $event->subjectId);
    }
}
