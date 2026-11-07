<?php

namespace App\Events;

/**
 * Feature 005 (INTEGRATION 4.8): results of some enrollments changed after they were computed (appeal correction, unlock
 * re-approval, recompute run, correction). Consumers (documents, reports) refresh their own derived data.
 */
final class ResultsChanged
{
    public const CAUSE_APPEAL = 'APPEAL';
    public const CAUSE_UNLOCK = 'UNLOCK';
    public const CAUSE_RECOMPUTE = 'RECOMPUTE';
    public const CAUSE_CORRECTION = 'CORRECTION';
    public const CAUSES = [self::CAUSE_APPEAL, self::CAUSE_UNLOCK, self::CAUSE_RECOMPUTE, self::CAUSE_CORRECTION];

    /** @param  int[]  $enrollmentIds */
    public function __construct(
        public readonly int $academicYearId,
        public readonly int $branchId,
        public readonly ?int $studyLevelId,
        public readonly string $round,
        public readonly array $enrollmentIds,
        public readonly string $cause,
    ) {}
}
