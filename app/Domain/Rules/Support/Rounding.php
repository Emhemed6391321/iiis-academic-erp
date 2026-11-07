<?php

namespace App\Domain\Rules\Support;

use InvalidArgumentException;

/** Integer rounding helpers. Modes: HALF_UP, NEAREST (same as HALF_UP for non-negative values), UP, DOWN, NONE. */
final class Rounding
{
    public const MODES = ['HALF_UP', 'NEAREST', 'UP', 'DOWN', 'NONE'];

    /** Integer division of $numerator by $denominator (> 0) with the given mode. NONE is not a division mode. */
    public static function divide(int $numerator, int $denominator, string $mode): int
    {
        if ($denominator <= 0) {
            throw new InvalidArgumentException('المقام يجب أن يكون موجباً.');
        }
        if ($numerator < 0) {
            return -self::divide(-$numerator, $denominator, $mode);
        }
        if ($mode === 'NONE' || ! in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException("نمط تقريب غير صالح للقسمة: {$mode}");
        }

        $quotient = intdiv($numerator, $denominator);
        $remainder = $numerator % $denominator;
        if ($remainder === 0) {
            return $quotient;
        }

        return match ($mode) {
            'DOWN' => $quotient,
            'UP' => $quotient + 1,
            default => $remainder >= $denominator - $remainder ? $quotient + 1 : $quotient,
        };
    }

    /** Rounds hundredths to whole marks. NONE keeps the value exactly. */
    public static function toWholeMarks(int $hundredths, string $mode): int
    {
        if ($mode === 'NONE') {
            return $hundredths;
        }

        return self::divide($hundredths, Decimal::MARK_SCALE, $mode) * Decimal::MARK_SCALE;
    }

    /** Percentage in basis points of $part over $whole (both hundredths), HALF_UP. */
    public static function basisPoints(int $part, int $whole): int
    {
        return self::divide($part * Decimal::BP_SCALE, $whole, 'HALF_UP');
    }
}
