<?php

namespace App\Http\Controllers\Marks;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\StudyYear;
use App\Models\Subject;
use App\Services\Marks\SheetReviewPrintBuilder;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** «كشوف الرصد»: the list of mark sheets and the open-a-sheet form. Rows and creation go through /api/v1/marks/sheets. */
class SheetsListPageController extends Controller
{
    public function show(Request $request): View
    {
        $user = $request->user();
        $canCreate = $user->hasPermission('marks.enter') || $user->hasPermission('marks.enter_diploma');

        return view('marks.sheets', [
            'canCreate' => $canCreate,
            'canApprove' => $user->hasPermission('marks.approve_branch'),
            'userId' => $user->id,
            'isGlobal' => $user->hasGlobalAccessScope(),
            'branches' => $user->hasGlobalAccessScope() ? Branch::withoutGlobalScopes()->orderBy('name')->get(['id', 'name']) : collect(),
            'years' => self::yearsGrouped(),
            'currentYearId' => AcademicYear::current()?->id, // current() returns the model: ->value('id') used to read the first year in the table
            'branchNames' => $user->hasGlobalAccessScope() ? Branch::withoutGlobalScopes()->pluck('name', 'id') : collect(),
            'levels' => StudyYear::orderBy('level_order')->get(['id', 'name']),
            'subjects' => Subject::active()->orderBy('study_year_id')->orderBy('default_name')->get(['id', 'default_name', 'study_year_id']),
            'canDiploma' => $user->hasPermission('marks.enter_diploma'),
            'periods' => self::periodsFor($user),
            'rounds' => SheetReviewPrintBuilder::ROUNDS,
        ]);
    }

    /** Diploma periods are offered only to a holder of marks.enter_diploma (the sheets list hides diploma sheets from the others). */
    public static function periodsFor(\App\Models\User $user): array
    {
        $periods = SheetReviewPrintBuilder::PERIODS;

        return $user->hasPermission('marks.enter_diploma') ? $periods : array_diff_key($periods, array_flip(['DIPLOMA_FINAL', 'SECOND_ROUND_DIPLOMA']));
    }

    /**
     * Years for the pickers, in the order of the other academic screens: the working year, then the years to come, then the past
     * years newest first. Each year carries its group label for an <optgroup>.
     *
     * @return \Illuminate\Support\Collection<int, AcademicYear>
     */
    public static function yearsGrouped(): \Illuminate\Support\Collection
    {
        $years = AcademicYear::query()->get(['id', 'name', 'start_date', 'is_current', 'status', 'lifecycle']);
        $group = fn (AcademicYear $y): int => $y->is_current ? 0 : (in_array('DRAFT', [strtoupper((string) $y->lifecycle), strtoupper((string) $y->status)], true) ? 1 : 2);

        return $years->sortBy([
            fn ($a, $b) => $group($a) <=> $group($b),
            fn ($a, $b) => strcmp((string) $b->start_date, (string) $a->start_date) ?: $b->id <=> $a->id,
        ])->values()->each(function (AcademicYear $y) use ($group): void {
            $y->setAttribute('group_label', ['العام الحالي', 'أعوام قادمة', 'أعوام سابقة'][$group($y)]);
        });
    }
}
