<?php

namespace App\Events;

/**
 * Central approval of a mark sheet (INTEGRATION 4.8). Synchronous; listeners are idempotent.
 */
final class SheetCentralApproved
{
    public function __construct(
        public readonly int $sheetId,
        public readonly int $branchId,
        public readonly int $academicYearId,
        public readonly int $studyLevelId,
        public readonly int $subjectId,
        public readonly string $periodKey,
        public readonly string $round,
    ) {}
}
