<?php

namespace App\Services\Results;

use App\Services\Academic\RuleSetResolver;
use Throwable;

/**
 * The year policy of ONE academic year as the enrollment-change rules and the admission rules need it (suspension window,
 * exceptional year, Intisab minimum age). Reads the effective (PUBLISHED or FROZEN) rule version of that year only; a year with
 * no such version, or an unreadable snapshot, answers null so the caller can fall back or refuse explicitly.
 */
class TargetYearPolicy
{
    public function __construct(private readonly RuleSetResolver $rules) {}

    public function forYear(int $academicYearId): ?YearPolicyReader
    {
        try {
            $version = $this->rules->effectiveVersion($academicYearId);

            return $version === null ? null : new YearPolicyReader($this->rules->snapshotOf($version)->policy);
        } catch (Throwable) {
            return null;
        }
    }
}
