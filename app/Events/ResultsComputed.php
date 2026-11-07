<?php

namespace App\Events;

/** Feature 005 (INTEGRATION 4.8): results of a branch/round were computed or refreshed. Synchronous; listeners are idempotent. */
final class ResultsComputed
{
    /** @param  int[]  $enrollmentIds */
    public function __construct(
        public readonly int $academicYearId,
        public readonly int $branchId,
        public readonly string $round,
        public readonly array $enrollmentIds,
    ) {}
}
