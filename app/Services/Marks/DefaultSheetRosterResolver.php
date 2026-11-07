<?php

namespace App\Services\Marks;

use App\Contracts\Marks\SheetRosterResolver;
use App\Models\StudentEnrollment;
use App\Support\Marks\MarkSheetKey;
use Illuminate\Support\Collection;

/**
 * FIRST round roster: the active enrollments (ENROLLED and not voided) of the branch, year and level.
 * Subject sections (departments) are not used to narrow the roster: whether a subject belongs to one section only is an
 * open question for the studies office (the catalogue does not make it mandatory).
 */
class DefaultSheetRosterResolver implements SheetRosterResolver
{
    public function enrollmentsFor(MarkSheetKey $key): Collection
    {
        return StudentEnrollment::query()
            ->active()
            ->where('branch_id', $key->branchId)
            ->where('academic_year_id', $key->academicYearId)
            ->where('study_year_id', $key->studyLevelId)
            ->with(['student' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'computer_exempt')])
            ->orderBy('id')
            ->get();
    }
}
