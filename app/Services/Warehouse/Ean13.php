<?php

namespace App\Services\Warehouse;

/** The barcode of the shelf labels. EAN-13 is read by every USB reader and by the phone camera; numbers starting with 20 are reserved for inside use. */
final class Ean13
{
    private const L = ['0001101', '0011001', '0010011', '0111101', '0100011', '0110001', '0101111', '0111011', '0110111', '0001011'];

    private const PARITY = ['LLLLLL', 'LLGLGG', 'LLGGLG', 'LLGGGL', 'LGLLGG', 'LGGLLG', 'LGGGLL', 'LGLGLG', 'LGLGGL', 'LGGLGL'];

    public static function forItem(int $id): string
    {
        $digits = '20' . str_pad((string) $id, 10, '0', STR_PAD_LEFT);

        return $digits . self::checkDigit($digits);
    }

    public static function valid(string $code): bool
    {
        return preg_match('/^\d{13}$/', $code) === 1 && self::checkDigit(substr($code, 0, 12)) === $code[12];
    }

    /** The 95 bars and spaces of a valid code, 1 = black. */
    public static function modules(string $code): string
    {
        $out = '101';
        for ($i = 1; $i <= 12; $i++) {
            $left = self::L[(int) $code[$i]];
            $right = strtr($left, '01', '10');
            $out .= $i > 6 ? $right : (self::PARITY[(int) $code[0]][$i - 1] === 'L' ? $left : strrev($right));
            $out .= $i === 6 ? '01010' : '';
        }

        return $out . '101';
    }

    public static function svg(string $code): string
    {
        preg_match_all('/1+/', self::modules($code), $bars, PREG_OFFSET_CAPTURE);
        $rects = implode('', array_map(fn ($bar) => sprintf('<rect x="%d" y="0" width="%d" height="50"/>', $bar[1] + 11, strlen($bar[0])), $bars[0]));

        // 11 empty modules before the bars and 7 after them: a reader needs the white margin
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 113 50" preserveAspectRatio="none" shape-rendering="crispEdges" role="img" aria-label="' . $code . '">' . $rects . '</svg>';
    }

    private static function checkDigit(string $digits): string
    {
        $sum = 0;
        foreach (str_split($digits) as $i => $digit) {
            $sum += (int) $digit * ($i % 2 ? 3 : 1);
        }

        return (string) ((10 - $sum % 10) % 10);
    }
}
