<?php

namespace App\Services\Audit;

/**
 * Result of AuditLedger::verify(). reason: PREV_MISMATCH | HASH_MISMATCH | SEQ_GAP | MISSING_FIELD.
 *
 * `intact` is false only for a v2 break (V2_BREAK). Legacy (v1) irregularities - such as the chain restarting
 * at a zero previous_hash after a restore - are informational and listed in `legacyBreaks` (LEGACY_BREAK).
 */
final class VerifyReport
{
    /**
     * @param  array<int, array{id:int, created_at:?string, reason:string}>  $legacyBreaks
     */
    public function __construct(
        public bool $intact = true,
        public int $legacyCount = 0,
        public int $v2Count = 0,
        public ?int $brokenId = null,
        public ?int $brokenSeq = null,
        public ?string $brokenCreatedAt = null,
        public ?string $reason = null,
        public array $legacyBreaks = [],
    ) {}

    public function total(): int
    {
        return $this->legacyCount + $this->v2Count;
    }

    /** @return int[] */
    public function legacyBreakIds(): array
    {
        return array_column($this->legacyBreaks, 'id');
    }
}
