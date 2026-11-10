<?php

namespace App\Services\Academic;

use App\Models\AcademicYear;

/** One shared check: a closed academic year accepts no change to its rules, periods or subject names. */
final class ClosedYearGuard
{
    public const CODE = 'YEAR_CLOSED';

    public const MESSAGE = 'هذا العام الدراسي مغلق؛ لا يمكن تعديل لوائحه أو فتراته أو أسماء مقرراته.';

    public static function isClosed(int $yearId): bool
    {
        return AcademicYear::whereKey($yearId)->where('is_locked', true)->exists();
    }
}
