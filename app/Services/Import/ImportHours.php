<?php

namespace App\Services\Import;

use Carbon\CarbonInterface;

/** The night window (import.allowed_hours, Libya time) in which a big import may run; it may cross midnight (20:00-06:00). */
final class ImportHours
{
    public static function allows(?CarbonInterface $now = null): bool
    {
        $cfg = (array) config('import.allowed_hours');
        $now = ($now ?? now())->copy()->setTimezone((string) ($cfg['timezone'] ?? 'Africa/Tripoli'));
        $minutes = $now->hour * 60 + $now->minute;
        $from = self::minutes((string) ($cfg['from'] ?? '20:00'));
        $to = self::minutes((string) ($cfg['to'] ?? '06:00'));

        return $from <= $to ? ($minutes >= $from && $minutes < $to) : ($minutes >= $from || $minutes < $to);
    }

    public static function describe(): string
    {
        $cfg = (array) config('import.allowed_hours');

        return ($cfg['from'] ?? '20:00') . ' - ' . ($cfg['to'] ?? '06:00') . ' (' . ($cfg['timezone'] ?? 'Africa/Tripoli') . ')';
    }

    private static function minutes(string $hhmm): int
    {
        [$h, $m] = array_pad(explode(':', $hhmm), 2, '0');

        return (int) $h * 60 + (int) $m;
    }
}
