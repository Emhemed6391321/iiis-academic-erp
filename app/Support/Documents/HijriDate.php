<?php

namespace App\Support\Documents;

use Carbon\CarbonInterface;
use IntlDateFormatter;

/**
 * Hijri date for official documents (research R10), always Latin digits, format yyyy/MM/dd.
 * ext-intl (islamic-umalqura) when present; otherwise the pure-PHP tabular algorithm shifted by documents.hijri_day_offset,
 * so a one-day difference from the Umm al-Qura calendar can be corrected from configuration without code.
 */
final class HijriDate
{
    public static function format(CarbonInterface $date): string
    {
        if (class_exists(IntlDateFormatter::class)) {
            $formatter = new IntlDateFormatter('en@calendar=islamic-umalqura', IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'Africa/Tripoli', IntlDateFormatter::TRADITIONAL, 'yyyy/MM/dd');
            $text = $formatter->format($date->copy()->setTimezone('Africa/Tripoli'));
            if (is_string($text) && $text !== '') {
                return $text;
            }
        }

        return self::tabular($date, (int) config('documents.hijri_day_offset', 0));
    }

    /** Tabular (arithmetical) Islamic calendar from the Julian day number. */
    public static function tabular(CarbonInterface $date, int $dayOffset = 0): string
    {
        $day = $date->copy()->setTimezone('Africa/Tripoli')->startOfDay()->addDays($dayOffset);
        $y = (int) $day->format('Y');
        $m = (int) $day->format('n');
        $d = (int) $day->format('j');

        $a = intdiv(14 - $m, 12);
        $yy = $y + 4800 - $a;
        $mm = $m + 12 * $a - 3;
        $jd = $d + intdiv(153 * $mm + 2, 5) + 365 * $yy + intdiv($yy, 4) - intdiv($yy, 100) + intdiv($yy, 400) - 32045;

        $l = $jd - 1948440 + 10632;
        $n = intdiv($l - 1, 10631);
        $l = $l - 10631 * $n + 354;
        $j = intdiv(10985 - $l, 5316) * intdiv(50 * $l, 17719) + intdiv($l, 5670) * intdiv(43 * $l, 15238);
        $l = $l - intdiv(30 - $j, 15) * intdiv(17719 * $j, 50) - intdiv($j, 16) * intdiv(15238 * $j, 43) + 29;
        $month = intdiv(24 * $l, 709);
        $dayOfMonth = $l - intdiv(709 * $month, 24);
        $year = 30 * $n + $j - 30;

        return sprintf('%04d/%02d/%02d', $year, $month, $dayOfMonth);
    }
}
