<?php

namespace App\Domain\Rules\Support;

use InvalidArgumentException;

/**
 * Exact decimal handling for marks. Marks are stored as integers in hundredths (48.5 => 4850) and
 * percentages as integers in basis points (58.75% => 5875). No float ever reaches a pass/fail decision.
 */
final class Decimal
{
    /** Marks are integers in hundredths. */
    public const MARK_SCALE = 100;

    /** Percentages are integers in basis points (1/10000). */
    public const BP_SCALE = 10000;

    /** Digits after the decimal point in a mark: log10(MARK_SCALE). */
    public const FRACTION_DIGITS = 2;

    /** Converts an input number (int, float, or decimal string such as "48.5") to hundredths. */
    public static function fromScalar(int|float|string $value): int
    {
        if (is_int($value)) {
            return $value * self::MARK_SCALE;
        }

        $text = is_float($value) ? self::floatToText($value) : trim($value);
        $pattern = '/^(?<sign>-?)(?<int>\d+)(?:\.(?<frac>\d{1,' . self::FRACTION_DIGITS . '}))?$/';
        if (preg_match($pattern, $text, $m) !== 1) {
            throw new InvalidArgumentException("قيمة عددية غير صالحة: {$text}");
        }

        $fraction = str_pad($m['frac'] ?? '', self::FRACTION_DIGITS, '0');
        $hundredths = ((int) $m['int']) * self::MARK_SCALE + (int) $fraction;

        return $m['sign'] === '-' ? -$hundredths : $hundredths;
    }

    /** Nullable variant used for optional rule fields. */
    public static function fromNullable(int|float|string|null $value): ?int
    {
        return $value === null ? null : self::fromScalar($value);
    }

    /** Formats hundredths for display: 5180 => "51.80". */
    public static function format(int $hundredths): string
    {
        $sign = $hundredths < 0 ? '-' : '';
        $abs = abs($hundredths);

        return $sign . intdiv($abs, self::MARK_SCALE) . '.' . str_pad((string) ($abs % self::MARK_SCALE), self::FRACTION_DIGITS, '0');
    }

    private static function floatToText(float $value): string
    {
        return rtrim(rtrim(sprintf('%.' . self::FRACTION_DIGITS . 'f', $value), '0'), '.');
    }
}
