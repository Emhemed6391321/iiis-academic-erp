<?php

namespace App\Events;

/** A single-cell unlock request went through approve, re-entry and re-approval (INTEGRATION 4.8). Synchronous. */
final class UnlockCycleCompleted
{
    public function __construct(
        public readonly int $unlockRequestId,
        public readonly int $markId,
        public readonly int $enrollmentId,
    ) {}
}
