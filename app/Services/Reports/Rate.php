<?php

namespace App\Services\Reports;

/** Percentage arithmetic of the reports: two decimals, and a zero denominator is "not applicable" (null), never a misleading 0 %. */
final class Rate
{
    public static function pct(int|float $part, int|float $whole): ?float
    {
        return $whole <= 0 ? null : round($part * 100 / $whole, 2);
    }

    /** Passed / (passed + failed + absent): excused absences, transfers and undecided results are not in the denominator. */
    public static function passRate(int $passed, int $failed, int $absent): ?float
    {
        return self::pct($passed, $passed + $failed + $absent);
    }

    /** SQL select fragment of the outcome counters over result_aggregates (portable CASE; literals only, no user input). */
    public static function outcomeSql(): string
    {
        $sum = fn (string $outcome) => "sum(case when outcome = '{$outcome}' then students_count else 0 end)";

        return 'sum(students_count) as students, ' . $sum('PASSED') . ' as passed, ' . $sum('FAILED') . ' as failed, ' . $sum('ABSENT') . ' as absent';
    }
}
