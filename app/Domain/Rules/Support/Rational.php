<?php

namespace App\Domain\Rules\Support;

/** Exact comparisons of fractions by cross-multiplication (no division, no float). */
final class Rational
{
    /** part/whole >= bp/BP_SCALE, exactly. */
    public static function atLeastBasisPoints(int $part, int $whole, int $basisPoints): bool
    {
        return $part * Decimal::BP_SCALE >= $basisPoints * $whole;
    }
}
