<?php

namespace App\Services\Teachers;

use App\Exceptions\Teachers\TeachersException;
use App\Models\AcademicYear;
use App\Services\Results\WorkingCalendar;
use Illuminate\Support\Carbon;

/** Teaching days: the week of the central calendar settings without its weekend, and without the year's official holidays. */
class TeachingCalendar
{
    private const NUMBERS = ['sunday' => 0, 'monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6];

    public function __construct(private readonly WorkingCalendar $calendar) {}

    /** @return array<int, string> weekday number (0 = Sunday) => Arabic name, weekend left out */
    public function weekdays(): array
    {
        $weekend = array_map(fn ($d) => self::NUMBERS[$d] ?? -1, $this->calendar->weekendDays());

        return array_filter(config('teachers.weekdays'), fn ($n) => ! in_array($n, $weekend, true), ARRAY_FILTER_USE_KEY);
    }

    /** @return string[] Y-m-d teaching days from $from to $to, both included */
    public function workingDates(AcademicYear $year, string $from, string $to): array
    {
        $weekdays = $this->weekdays();
        $holidays = array_flip($this->calendar->holidays((int) $year->id, $from, (int) Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1));
        $out = [];
        for ($d = Carbon::parse($from)->startOfDay(), $end = Carbon::parse($to)->startOfDay(); $d->lte($end); $d->addDay()) {
            if (isset($weekdays[$d->dayOfWeek]) && ! isset($holidays[$d->toDateString()])) {
                $out[] = $d->toDateString();
            }
        }

        return $out;
    }

    /** Attendance and substitutions are recorded for a teaching day of the year that has already come. */
    public function assertRecordable(AcademicYear $year, string $date): void
    {
        if ($date > now()->toDateString()) {
            throw TeachersException::refuse('لا يُسجل الحضور لتاريخ لم يأتِ بعد.', 'future_date');
        }
        if ($date < $year->start_date->toDateString() || $date > $year->end_date->toDateString()) {
            throw TeachersException::refuse('التاريخ خارج العام الدراسي.', 'outside_year');
        }
        if ($this->workingDates($year, $date, $date) === []) {
            throw TeachersException::refuse('هذا اليوم عطلة.', 'holiday');
        }
    }
}
