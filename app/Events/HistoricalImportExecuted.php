<?php

namespace App\Events;

/**
 * Feature 007 (INTEGRATION 4.8): a historical import batch finished executing (or was rolled back). Listeners (008) rebuild the
 * aggregates of the affected years and institutes; they must be idempotent.
 */
final class HistoricalImportExecuted
{
    /**
     * @param  int[]  $academicYearIds
     * @param  int[]  $branchIds
     */
    public function __construct(public readonly int $batchId, public readonly array $academicYearIds, public readonly array $branchIds) {}
}
