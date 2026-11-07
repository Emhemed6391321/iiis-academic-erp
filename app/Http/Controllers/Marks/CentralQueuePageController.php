<?php

namespace App\Http\Controllers\Marks;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\StudyYear;
use App\Services\Marks\CentralQueueBuilder;
use App\Services\Marks\SheetReviewPrintBuilder;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** The central approval queue screen (T059). HQ only; the rows come from the JSON API, this supplies the filter lists. */
class CentralQueuePageController extends Controller
{
    public function show(Request $request): View
    {
        abort_unless(CentralQueueBuilder::canSee($request->user()), 403, 'الاعتماد المركزي متاح للإدارة العامة فقط.');

        return view('marks.central-queue', [
            'branches' => Branch::withoutGlobalScopes()->orderBy('name')->get(['id', 'name']),
            'levels' => StudyYear::orderBy('level_order')->get(['id', 'name']),
            'periods' => collect(SheetReviewPrintBuilder::PERIODS)->only(['S2_COURSEWORK', 'S2_EXAM', 'DIPLOMA_FINAL', 'SECOND_ROUND', 'SECOND_ROUND_DIPLOMA'])->all(),
        ]);
    }
}
