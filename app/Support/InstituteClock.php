<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * Operational window times are stored as the institute's wall-clock time (no offset), while the app runs in UTC.
 * Every comparison of "now" with a stored window time must go through now(); every write of an incoming value through parse().
 */
final class InstituteClock
{
    public static function timezone(): string
    {
        return (string) config('app.institute_timezone', 'Africa/Tripoli');
    }

    /** The current institute wall-clock as a naive Carbon (same representation as the stored window times). */
    public static function now(): Carbon
    {
        $tz = config('app.timezone', 'UTC');

        return Carbon::createFromFormat('Y-m-d H:i:s.u', Carbon::now(self::timezone())->format('Y-m-d H:i:s.u'), $tz);
    }

    /** Parses an incoming time; an explicit offset is converted to institute wall-clock, a bare value is taken as already wall-clock. */
    public static function parse(string $value): Carbon
    {
        $value = trim($value);
        if (preg_match('/\d{2}:\d{2}(:\d{2}(\.\d+)?)?\s*(Z|[+-]\d{2}:?\d{2})$/i', $value) === 1) {
            $value = Carbon::parse($value)->setTimezone(self::timezone())->format('Y-m-d H:i:s.u');

            return Carbon::createFromFormat('Y-m-d H:i:s.u', $value, config('app.timezone', 'UTC'));
        }

        return Carbon::parse($value, config('app.timezone', 'UTC'));
    }
}
