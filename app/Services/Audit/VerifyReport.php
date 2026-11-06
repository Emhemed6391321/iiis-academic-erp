<?php

namespace App\Services\Audit;

/**
 * Result of AuditLedger::verify(). reason: PREV_MISMATCH | HASH_MISMATCH | SEQ_GAP | MISSING_FIELD.
 */
final class VerifyReport
{
    public function __construct(
        public bool $intact = true,
        public int $legacyCount = 0,
        public int $v2Count = 0,
        public ?int $brokenId = null,
        public ?int $brokenSeq = null,
        public ?string $brokenCreatedAt = null,
        public ?string $reason = null,
    ) {}

    public function total(): int
    {
        return $this->legacyCount + $this->v2Count;
    }
}
