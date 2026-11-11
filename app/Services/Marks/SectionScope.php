<?php

namespace App\Services\Marks;

use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\StudentEnrollment;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * A user assigned to sections (شعب) works only with the students of those sections. A user with no section keeps the
 * whole branch, and a global-scope user is never restricted (User::sectionIds() returns [] for both).
 */
class SectionScope
{
    public const APPROVE_REFUSED = 'لا يمكنك اعتماد كشف فيه طلاب من خارج شعبك.';

    /** Enrollment ids of the sheet (any roster state) that belong to a section the user may not see. */
    public static function foreignEnrollmentIds(MarkSheet $sheet, User $user): array
    {
        $mine = $user->sectionIds();
        if ($mine === []) {
            return [];
        }
        $ids = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->pluck('enrollment_id')->unique()->all();

        return StudentEnrollment::withoutGlobalScopes()->whereIn('id', $ids)
            ->where(fn ($q) => $q->whereNull('department_id')->orWhereNotIn('department_id', $mine))
            ->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    public static function sheetHasForeign(MarkSheet $sheet, User $user): bool
    {
        return self::foreignEnrollmentIds($sheet, $user) !== [];
    }

    /** Keep only the enrollments the user may see (a no-op for an unrestricted user). */
    public static function onlyMine(Collection $enrollments, User $user): Collection
    {
        if (! $user->isSectionRestricted()) {
            return $enrollments;
        }

        return $enrollments->filter(fn ($e) => $user->canSeeEnrollmentSection($e->department_id !== null ? (int) $e->department_id : null))->values();
    }
}
