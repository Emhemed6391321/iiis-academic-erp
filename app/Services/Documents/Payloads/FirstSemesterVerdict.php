<?php

namespace App\Services\Documents\Payloads;

/** Pure pass check of one subject for the first semester alone. All values are hundredths. */
final class FirstSemesterVerdict
{
    /** The semester share of the pass mark: min_mark x (semester max / subject max), compared without rounding. */
    public static function passes(int $total, int $subjectMax, int $subjectMin, int $semesterMax): bool
    {
        if ($subjectMax <= 0) {
            return false;
        }

        return $total * $subjectMax >= $subjectMin * $semesterMax;
    }

    /** The share as hundredths for printing (rounded up so a printed threshold never reads lower than the real one). */
    public static function threshold(int $subjectMax, int $subjectMin, int $semesterMax): int
    {
        return $subjectMax <= 0 ? 0 : (int) ceil($subjectMin * $semesterMax / $subjectMax);
    }
}
