<?php

namespace App\Services\Results;

use Illuminate\Support\Facades\DB;

/**
 * The non-working days used by the WORKING_DAYS appeal counting: the weekend of the central setting `weekend_days` (the same
 * setting the academic calendar page uses; Friday and Saturday when none was saved) and the official holidays of the year's calendar.
 */
class WorkingCalendar
{
    private const DEFAULT_WEEKEND = ['friday', 'saturday'];

    /** @return string[] lower-case English day names */
    public function weekendDays(): array
    {
        $raw = DB::table('system_central_settings')->where('setting_key', 'weekend_days')->value('setting_value');
        $days = $raw ? json_decode((string) $raw, true) : null;

        return is_array($days) && $days !== [] ? array_map('strtolower', array_values($days)) : self::DEFAULT_WEEKEND;
    }

    /** @return string[] Y-m-d dates of official holidays of the year from $from on (bounded window) */
    public function holidays(int $yearId, string $from, int $windowDays = 400): array
    {
        $start = strtotime($from);
        $end = $start + $windowDays * 86400;
        $dates = [];
        foreach (DB::table('academic_calendar_events')->where('academic_year_id', $yearId)->where('is_holiday', true)->get() as $event) {
            $s = strtotime((string) $event->event_date);
            $e = ! empty($event->end_date) ? strtotime((string) $event->end_date) : $s;
            for ($d = max($s, $start); $d <= min($e, $end); $d += 86400) {
                $dates[date('Y-m-d', $d)] = true;
            }
        }

        return array_keys($dates);
    }
}
