<?php

namespace App\Services\Results;

use App\Exceptions\Results\ResultsException;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * C-3: the appeal deadline from the YEAR policy (`appeals.deadline_days` + `appeals.day_counting`). Pure: the weekend and the
 * holidays are passed in. The deadline is the end (23:59:59) of the last day.
 *   ANNOUNCEMENT_IS_DAY_1  the announcement day is day 1 (calendar days)
 *   NEXT_DAY               day 1 is the day after the announcement (calendar days)
 *   WORKING_DAYS           day 1 is the next working day after the announcement; weekend and holidays are skipped
 */
class AppealDeadlineCalculator
{
    public const ANNOUNCEMENT_IS_DAY_1 = 'ANNOUNCEMENT_IS_DAY_1';
    public const NEXT_DAY = 'NEXT_DAY';
    public const WORKING_DAYS = 'WORKING_DAYS';
    public const MODES = [self::ANNOUNCEMENT_IS_DAY_1, self::NEXT_DAY, self::WORKING_DAYS];

    /**
     * @param  string[]  $weekendDays  lower-case English day names
     * @param  string[]  $holidays  Y-m-d
     */
    public function compute(CarbonInterface $announcedAt, int $days, string $mode, array $weekendDays, array $holidays): Carbon
    {
        $day = Carbon::instance($announcedAt)->startOfDay();
        $days = max($days, 0);

        $last = match ($mode) {
            self::ANNOUNCEMENT_IS_DAY_1 => $day->copy()->addDays(max($days, 1) - 1),
            self::NEXT_DAY => $day->copy()->addDays($days),
            self::WORKING_DAYS => $this->workingDay($day, $days, $weekendDays, array_flip($holidays)),
            default => throw new ResultsException('طريقة احتساب أيام التظلم في سياسة العام غير معرّفة؛ لا يمكن تحديد المهلة.', 'appeals_policy_missing'),
        };

        return $last->setTime(23, 59, 59);
    }

    /** @param  array<string,int>  $holidays */
    private function workingDay(Carbon $from, int $days, array $weekendDays, array $holidays): Carbon
    {
        $cursor = $from->copy();
        $counted = 0;
        for ($guard = 0; $counted < $days && $guard < 3660; $guard++) {
            $cursor->addDay();
            if (! in_array(strtolower($cursor->englishDayOfWeek), $weekendDays, true) && ! isset($holidays[$cursor->format('Y-m-d')])) {
                $counted++;
            }
        }

        return $cursor;
    }
}
