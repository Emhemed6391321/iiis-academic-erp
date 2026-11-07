<?php

namespace App\Events;

use DateTimeImmutable;

/**
 * Central approval of results (INTEGRATION 4.8). Defined by feature 003 (it freezes the effective rule-set version);
 * dispatched by feature 005. Synchronous; listeners are idempotent.
 */
final class CentralResultsApproved
{
    public function __construct(
        public readonly int $academicYearId,
        public readonly string $approvalRef,
        public readonly ?int $approvedBy,
        public readonly DateTimeImmutable $approvedAt,
        public readonly ?int $studyYearId = null,
        public readonly ?int $branchId = null,
        public readonly ?string $round = null,
        public readonly ?int $releaseId = null,
    ) {}
}
