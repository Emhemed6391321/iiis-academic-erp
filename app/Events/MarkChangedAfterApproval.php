<?php

namespace App\Events;

/**
 * A mark changed after its sheet was approved (single-cell unlock cycle). Feature 005 flags the stored results as stale
 * (INTEGRATION 4.8). Synchronous; listeners are idempotent.
 */
final class MarkChangedAfterApproval
{
    public function __construct(
        public readonly int $enrollmentId,
        public readonly int $subjectId,
        public readonly int $academicYearId,
        public readonly int $branchId,
        public readonly string $round,
    ) {}
}
