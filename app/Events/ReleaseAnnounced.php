<?php

namespace App\Events;

/** Feature 005 (INTEGRATION 4.8): a branch's results of one round were announced (the appeal window starts). */
final class ReleaseAnnounced
{
    public function __construct(
        public readonly int $releaseId,
        public readonly int $academicYearId,
        public readonly int $branchId,
        public readonly string $round,
    ) {}
}
