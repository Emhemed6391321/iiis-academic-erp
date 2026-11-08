<?php

namespace App\Listeners\Results;

use App\Events\UnlockCycleCompleted;
use App\Services\Results\AppealService;

/**
 * 004 finished a single-cell unlock cycle (cell saved, sheet re-approved): feature 005 recomputes that one enrollment under the
 * same rule-set version and announces ResultsChanged (cause APPEAL when the cell was opened by an appeal, UNLOCK otherwise).
 * Registered by Laravel's listener discovery (handle() type-hint), like MarkChangedAfterApprovalListener.
 */
final class UnlockCycleCompletedListener
{
    public function __construct(private readonly AppealService $appeals) {}

    public function handle(UnlockCycleCompleted $event): void
    {
        $this->appeals->onUnlockCycleCompleted($event);
    }
}
