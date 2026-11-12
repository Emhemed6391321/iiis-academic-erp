<?php

namespace App\Services\Reports;

use App\Exceptions\Reports\ReportException;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Reports for a user who is assigned to sections (شعب). Per-student reports show only the students of those sections;
 * aggregate reports describe the whole branch and are refused. Unrestricted and global-scope users are never touched.
 */
final class SectionReportScope
{
    public const NOTE = 'تعرض طلاب شعبك فقط.';

    public const REFUSED = 'هذا التقرير للفرع كله، وهو غير متاح لمن أُسندت إليه شعب.';

    /** @param array<string, mixed> $definition */
    public static function isPerStudent(array $definition): bool
    {
        return ($definition['named_list'] ?? false) !== false || ($definition['per_student'] ?? false) === true;
    }

    /** True when this report may run for the user (always true for an unrestricted user). @param array<string, mixed> $definition */
    public static function allows(array $definition, array $filters, User $user): bool
    {
        if (! $user->isSectionRestricted()) {
            return true;
        }
        $named = $definition['named_list'] ?? false;
        if ($named === 'with_names') {
            return (bool) ($filters['with_names'] ?? false);
        }

        return self::isPerStudent($definition);
    }

    /** @param array<string, mixed> $definition */
    public static function assertAllowed(array $definition, array $filters, User $user): void
    {
        if (! self::allows($definition, $filters, $user)) {
            throw new ReportException(self::REFUSED, 'SECTION_RESTRICTED', 403);
        }
    }

    /** @return ?array<int, true> enrollment id set of the user's sections; null when the user is unrestricted */
    public static function allowedEnrollments(User $user): ?array
    {
        $ids = $user->sectionIds();
        if ($ids === []) {
            return null;
        }

        return DB::table('student_enrollments')->whereIn('department_id', $ids)->pluck('id')->mapWithKeys(fn ($i) => [(int) $i => true])->all();
    }
}
