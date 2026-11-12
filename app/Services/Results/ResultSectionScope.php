<?php

namespace App\Services\Results;

use App\Models\StudentEnrollment;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Eloquent\Builder;

/**
 * Results screens for a user assigned to sections (owner decision 2026-11-12): per-student data is limited to the user's
 * sections (a student with no section is hidden), and branch-wide actions are refused. An unrestricted or global-scope user is untouched.
 * The section rule itself lives in User::sectionIds() / canSeeEnrollmentSection(); this class only applies it to results queries.
 */
class ResultSectionScope
{
    public const BRANCH_WIDE_REFUSED = 'هذا الإجراء لمن يرى الفرع كله.';

    public const ONLY_MINE_NOTE = 'تعرض طلاب شعبك فقط.';

    /** Limit a query on a column holding an enrollment id to the user's sections. No-op when unrestricted. */
    public static function limit(Builder|QueryBuilder|Relation $query, ?User $user, string $enrollmentColumn): void
    {
        if ($user === null || ! $user->isSectionRestricted()) {
            return;
        }
        $query->whereIn($enrollmentColumn, StudentEnrollment::withoutGlobalScopes()->whereIn('department_id', $user->sectionIds())->select('id'));
    }

    /** @param  int[]  $ids @return int[] the enrollment ids the user may see */
    public static function visibleIds(?User $user, array $ids): array
    {
        if ($user === null || ! $user->isSectionRestricted() || $ids === []) {
            return $ids;
        }

        return StudentEnrollment::withoutGlobalScopes()->whereIn('id', $ids)->whereIn('department_id', $user->sectionIds())
            ->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    /** A single student's record that the user may not see does not exist for them (404). */
    public static function assertVisible(?User $user, ?int $enrollmentId): void
    {
        if ($user === null || ! $user->isSectionRestricted() || $enrollmentId === null) {
            return;
        }
        $department = StudentEnrollment::withoutGlobalScopes()->whereKey($enrollmentId)->value('department_id');
        if (! $user->canSeeEnrollmentSection($department === null ? null : (int) $department)) {
            abort(404, 'السجل غير موجود.');
        }
    }

    public static function assertModelVisible(?User $user, Model $model, string $column = 'enrollment_id'): void
    {
        self::assertVisible($user, $model->{$column} === null ? null : (int) $model->{$column});
    }

    /** An action on the whole branch would touch students the user cannot see. */
    public static function refuseBranchWide(?User $user): void
    {
        if ($user !== null && $user->isSectionRestricted()) {
            abort(403, self::BRANCH_WIDE_REFUSED);
        }
    }

    /**
     * The pending Intisab renewals of a restricted user: only their sections' students.
     *
     * @param  array<string, mixed>  $pending  IntisabRenewalService::pending()
     * @return array<string, mixed>
     */
    public static function filterRenewals(array $pending, ?User $user): array
    {
        if ($user === null || ! $user->isSectionRestricted()) {
            return $pending;
        }
        $keep = array_flip(self::visibleIds($user, array_map(fn ($r) => (int) $r['enrollment_id'], $pending['rows'])));
        $pending['rows'] = array_values(array_filter($pending['rows'], fn ($r) => isset($keep[(int) $r['enrollment_id']])));

        return $pending;
    }
}
