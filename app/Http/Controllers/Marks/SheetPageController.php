<?php

namespace App\Http\Controllers\Marks;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Marks\MarkSheet;
use App\Models\StudyYear;
use App\Services\Marks\SheetReviewPrintBuilder;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** The mark-entry screen. All data is loaded by the page from the JSON API; this only checks the sheet is visible to the user. */
class SheetPageController extends Controller
{
    public function show(Request $request, int $id): View
    {
        $sheet = MarkSheet::findOrFail($id); // BranchScope: a foreign branch's sheet is a 404
        if ($sheet->component === MarkSheet::COMPONENT_DIPLOMA_EXAM && ! $request->user()->hasPermission('marks.enter_diploma')) {
            abort(404);
        }

        $user = $request->user();

        // navigation between sheets: only what this user may reach (branch picker for a general-administration user only,
        // diploma periods only with marks.enter_diploma); the sheets themselves come from /api/v1/marks/sheets, which is scoped
        return view('marks.sheet', [
            'sheetId' => $sheet->id,
            'nav' => [
                'branches' => $user->hasGlobalAccessScope() ? Branch::withoutGlobalScopes()->orderBy('name')->get(['id', 'name'])->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->all() : [],
                'levels' => StudyYear::orderBy('level_order')->get(['id', 'name'])->map(fn ($l) => ['id' => $l->id, 'name' => $l->name])->all(),
                'periods' => SheetsListPageController::periodsFor($user),
                'rounds' => SheetReviewPrintBuilder::ROUNDS,
                'can_create' => $user->hasPermission('marks.enter') || $user->hasPermission('marks.enter_diploma'),
            ],
        ]);
    }
}
