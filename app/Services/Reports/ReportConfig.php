<?php

namespace App\Services\Reports;

use App\Models\ReportSetting;

/**
 * Operational limits of the reports: the global row of `report_settings` when it exists, else config/reports.php.
 * (The top-N and the tie style are NOT here: they are year policy, see YearReportPolicy.)
 */
final class ReportConfig
{
    public static function int(string $key): int
    {
        $stored = ReportSetting::query()->where('key', $key)->whereNull('academic_year_id')->value('value');

        return (int) ($stored ?? config('reports.' . $key));
    }

    public static function exportRowCap(): int
    {
        return max(1, self::int('export_row_cap'));
    }

    public static function outlierThreshold(): int
    {
        return max(1, self::int('outlier_threshold'));
    }

    public static function periodicDueDays(): int
    {
        return max(1, self::int('periodic_due_days'));
    }
}
