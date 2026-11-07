<?php

namespace App\Http\Controllers\Marks;

use App\Http\Controllers\Controller;
use App\Models\Marks\MarkSheet;
use App\Services\Marks\SheetReviewPrintBuilder;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** The printable review sheet page (T052). Read-only: renders the same payload the JSON endpoint returns. */
class ReviewPrintPageController extends Controller
{
    public function show(Request $request, int $id, SheetReviewPrintBuilder $prints): View
    {
        $sheet = MarkSheet::findOrFail($id); // BranchScope: a foreign branch's sheet is a 404
        if ($sheet->component === MarkSheet::COMPONENT_DIPLOMA_EXAM && ! $request->user()->hasPermission('marks.enter_diploma')) {
            abort(404);
        }

        return view('marks.review-print', ['print' => $prints->build($sheet, $request->user())]);
    }
}
