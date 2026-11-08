<?php

namespace App\Services\Import;

/** Outcome of one runner slice. reason: done | budget | no_handler. */
final class SliceResult
{
    public function __construct(
        public readonly int $processed = 0,
        public readonly bool $phaseDone = false,
        public readonly string $reason = 'budget',
        public readonly int $chunks = 0,
        public readonly int $chunkSize = 0,
    ) {}
}
