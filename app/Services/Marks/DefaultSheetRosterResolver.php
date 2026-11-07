<?php

namespace App\Services\Marks;

use App\Contracts\Marks\SheetRosterResolver;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Support\Marks\MarkSheetKey;
use Illuminate\Support\Collection;

/**
 * FIRST round roster: the active enrollments (ENROLLED and not voided) of the branch, year and level.
 * Decision M-8: a subject that belongs to one section (subjects.department_id set) is listed for the students of that
 * section only (student_enrollments.department_id); a subject without a section keeps the whole level. Roster sync and
 * sheet creation both go through here, so they agree.
 */
class DefaultSheetRosterResolver implements SheetRosterResolver
{
    public function enrollmentsFor(MarkSheetKey $key): Collection
    {
        $sectionId = Subject::query()->whereKey($key->subjectId)->value('department_id');

        return StudentEnrollment::query()
            ->active()
            ->when($sectionId !== null, fn ($q) => $q->where('department_id', $sectionId))
            ->where('branch_id', $key->branchId)
            ->where('academic_year_id', $key->academicYearId)
            ->where('study_year_id', $key->studyLevelId)
            ->with(['student' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'computer_exempt')])
            ->orderBy('id')
            ->get();
    }
}
