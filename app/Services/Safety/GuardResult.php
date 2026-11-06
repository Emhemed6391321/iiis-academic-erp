<?php

namespace App\Services\Safety;

/**
 * Outcome of a DeletionGuard check. Filled in by the DeletionGuard service (US2).
 */
final class GuardResult
{
    /**
     * @param  array<int, array{label:string, count:int, table?:string}>  $blockers
     * @param  array<string, mixed>|null  $alternative
     */
    public function __construct(
        public readonly string $entity,
        public readonly int|string $id,
        public readonly bool $allowed,
        public readonly array $blockers = [],
        public readonly ?array $alternative = null,
    ) {}
}
