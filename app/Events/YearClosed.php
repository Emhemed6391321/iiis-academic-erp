<?php

namespace App\Events;

/** Feature 005 (INTEGRATION 4.8): an academic year was closed through the year-close flow. */
final class YearClosed
{
    public function __construct(public readonly int $academicYearId) {}
}
