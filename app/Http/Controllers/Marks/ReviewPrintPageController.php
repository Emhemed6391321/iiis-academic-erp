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

    /** Every sheet of one level and period, one after another; same scoping as the list (BranchScope, diploma permission, own sections). */
    public function level(Request $request, SheetReviewPrintBuilder $prints): View
    {
        $user = $request->user();
        $request->validate(['year' => ['required', 'integer'], 'level' => ['required', 'integer'], 'period' => ['required', 'string', 'max:30'], 'branch' => ['nullable', 'integer']]);
        $query = MarkSheet::query()->where('academic_year_id', (int) $request->input('year'))->where('study_level_id', (int) $request->input('level'))
            ->where('period_key', $request->input('period'))->where('round', $request->input('round', 'FIRST'));
        if ($request->filled('branch')) {
            if (! $user->hasGlobalAccessScope() && (int) $request->input('branch') !== (int) $user->branch_id) {
                abort(404);
            }
            $query->where('branch_id', (int) $request->input('branch'));
        }
        if (! $user->hasPermission('marks.enter_diploma')) {
            $query->where('component', '!=', MarkSheet::COMPONENT_DIPLOMA_EXAM);
        }
        $prints = $query->orderBy('subject_id')->orderBy('id')->get()->map(fn (MarkSheet $s) => $prints->build($s, $user))->all();

        return view('marks.print.level', ['prints' => $prints]);
    }
}
