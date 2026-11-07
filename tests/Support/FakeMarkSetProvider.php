<?php

namespace Tests\Support;

use App\Contracts\Academic\MarkSet;
use App\Contracts\Academic\MarkSetProvider;

/** Test double for the 005 mark source: serves fixed mark sets and counts how often it was asked. */
final class FakeMarkSetProvider implements MarkSetProvider
{
    public int $calls = 0;

    /** @param MarkSet[] $sets */
    public function __construct(private array $sets) {}

    public function markSetsForYear(int $academicYearId, ?int $level = null): iterable
    {
        $this->calls++;
        foreach ($this->sets as $set) {
            if ($level === null || $set->level === $level) {
                yield $set;
            }
        }
    }
}
