<?php

namespace App\Events;

/** Feature 005 (INTEGRATION 4.8): a rollover run finished (COMPLETED or COMPLETED_WITH_ERRORS). */
final class RolloverCompleted
{
    public function __construct(public readonly int $runId) {}
}
