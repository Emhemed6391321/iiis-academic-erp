<?php

namespace App\Http\Controllers\Marks;

use App\Http\Controllers\Controller;
use App\Models\Marks\MarkSheet;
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

        return view('marks.sheet', ['sheetId' => $sheet->id]);
    }
}
