<?php

namespace App\Services\Results\Dto;

/** Attendance facts handed to the rule engine context. Client decision M-2: absence is counted in attendance DAYS. */
final readonly class AbsenceFacts
{
    public function __construct(
        public int $unexcusedDays = 0,
        public int $excusedDays = 0,
    ) {}
}
