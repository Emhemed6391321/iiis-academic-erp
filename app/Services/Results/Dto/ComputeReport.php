<?php

namespace App\Services\Results\Dto;

/** Outcome of a compute run: stored results by enrollment and the enrollments that stayed incomplete. */
final readonly class ComputeReport
{
    /**
     * @param  array<int, string>  $computed  enrollment id => stored outcome
     * @param  Incomplete[]  $incomplete
     */
    public function __construct(
        public array $computed = [],
        public array $incomplete = [],
    ) {}

    /** @return array<int, array{enrollment_id: int, missing_subjects: int[]}> */
    public function incompleteAsArray(): array
    {
        return array_map(fn (Incomplete $i) => $i->toArray(), $this->incomplete);
    }
}
