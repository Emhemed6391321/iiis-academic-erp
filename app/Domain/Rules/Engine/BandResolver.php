<?php

namespace App\Domain\Rules\Engine;

use App\Domain\Rules\Snapshot\GradeBand;
use App\Domain\Rules\Snapshot\YearPolicy;
use App\Domain\Rules\Support\Rational;

/** Picks the grade band of a total by exact cross-multiplication (no rounding of the percentage first). */
final class BandResolver
{
    public static function resolve(YearPolicy $policy, int $total, int $totalMax): ?GradeBand
    {
        $bands = $policy->gradeBands;
        if ($bands === []) {
            return null;
        }
        if ($totalMax <= 0) {
            return $bands[0];
        }

        $found = $bands[0];
        foreach ($bands as $band) {
            if (Rational::atLeastBasisPoints($total, $totalMax, $band->fromBp)) {
                $found = $band;
            }
        }

        return $found;
    }
}
