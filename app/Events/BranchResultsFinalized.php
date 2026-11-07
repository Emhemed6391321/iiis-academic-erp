<?php

namespace App\Events;

/** Feature 005 (INTEGRATION 4.8): the branch marked its results ready (release BRANCH_READY); reports show them as PRELIMINARY. */
final class BranchResultsFinalized
{
    /** @param  int[]  $studyLevelIds */
    public function __construct(
        public readonly int $academicYearId,
        public readonly int $branchId,
        public readonly string $round,
        public readonly int $releaseId,
        public readonly array $studyLevelIds,
    ) {}
}
