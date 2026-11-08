<?php

namespace App\Services\Reports;

/** Percentage arithmetic of the reports: two decimals, and a zero denominator is "not applicable" (null), never a misleading 0 %. */
final class Rate
{
    public static function pct(int|float $part, int|float $whole): ?float
    {
        return $whole <= 0 ? null : round($part * 100 / $whole, 2);
    }

    /**
     * Client decision K-2 (INTEGRATION 17): pass rate = passed / (passed + failed). Absentees (excused or not), transferred
     * students and undecided results are outside the denominator. Zero denominator -> null ("not applicable").
     */
    public static function passRate(int $passed, int $failed): ?float
    {
        return self::pct($passed, $passed + $failed);
    }

    /** SQL select fragment of the outcome counters over result_aggregates (portable CASE; literals only, no user input). */
    public static function outcomeSql(): string
    {
        $sum = fn (string $outcome) => "sum(case when outcome = '{$outcome}' then students_count else 0 end)";

        return 'sum(students_count) as students, ' . $sum('PASSED') . ' as passed, ' . $sum('FAILED') . ' as failed, ' . $sum('ABSENT') . ' as absent';
    }
}
