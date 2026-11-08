<?php

namespace App\Services\Results;

use App\Exceptions\Results\ResultsException;
use App\Models\Branch;
use App\Models\Results\EnrollmentResult;
use App\Models\StudentEnrollment;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Reads WHICH release a request is about: (branch, year, round) from the query / body, or from `enrollment_id`.
 * A branch user is always their own branch; naming another branch is a 404 (never reveals that it exists); a central user
 * must name the branch. Used by the gate middleware and the release endpoints so both agree.
 */
class ReleaseScopeResolver
{
    /** @return array{branch: int, year: int, round: string} */
    public function resolve(Request $request): array
    {
        $round = (string) $request->input('round', EnrollmentResult::ROUND_FIRST);
        if (! in_array($round, self::rounds(), true)) {
            throw new ResultsException('الدور المطلوب غير صالح.', 'validation', 422, ['round' => ['الدور المطلوب غير صالح.']]);
        }

        if ($request->filled('enrollment_id')) {
            $enrollment = StudentEnrollment::findOrFail((int) $request->input('enrollment_id')); // BranchScope: a foreign branch is a 404

            return ['branch' => (int) $enrollment->branch_id, 'year' => (int) $enrollment->academic_year_id, 'round' => $round];
        }

        $year = (int) $request->input('year');
        if ($year <= 0 || ! \App\Models\AcademicYear::withoutGlobalScopes()->whereKey($year)->exists()) {
            throw new ResultsException('العام الدراسي مطلوب.', 'validation', 422, ['year' => ['العام الدراسي مطلوب.']]);
        }

        return ['branch' => $this->branchFor($request->user(), $request->input('branch')), 'year' => $year, 'round' => $round];
    }

    public function branchFor(User $user, mixed $requested): int
    {
        if ($requested !== null && $requested !== '') {
            $branch = Branch::query()->find((int) $requested);
            if ($branch === null || (! $user->hasGlobalAccessScope() && (int) $user->branch_id !== (int) $branch->id)) {
                abort(404, 'الفرع غير موجود.');
            }

            return (int) $branch->id;
        }
        if (! $user->hasGlobalAccessScope() && $user->branch_id !== null) {
            return (int) $user->branch_id;
        }

        throw new ResultsException('حدّد الفرع.', 'validation', 422, ['branch' => ['حدّد الفرع.']]);
    }

    /** @return string[] the rounds a release exists for (the consolidated FINAL row is never announced on its own) */
    public static function rounds(): array
    {
        return array_values(array_diff(EnrollmentResult::ROUNDS, [EnrollmentResult::ROUND_FINAL]));
    }
}
