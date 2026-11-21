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
            'years' => AcademicYear::orderByDesc('id')->get(['id', 'name']),
            'currentYearId' => AcademicYear::current()->value('id'),
            'branchNames' => $user->hasGlobalAccessScope() ? Branch::withoutGlobalScopes()->pluck('name', 'id') : collect(),
            'levels' => StudyYear::orderBy('level_order')->get(['id', 'name']),
            'subjects' => Subject::active()->orderBy('study_year_id')->orderBy('default_name')->get(['id', 'default_name', 'study_year_id']),
            'periods' => SheetReviewPrintBuilder::PERIODS,
            'rounds' => SheetReviewPrintBuilder::ROUNDS,
        ]);
    }
}
