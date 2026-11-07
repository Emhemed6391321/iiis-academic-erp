<?php

namespace App\Http\Controllers\Marks;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Services\Marks\SheetReviewPrintBuilder;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** The unlock-request inbox screen (T068). The rows come from the JSON API; this supplies the filter lists and the user's rights. */
class UnlockInboxPageController extends Controller
{
    public function show(Request $request): View
    {
        $user = $request->user();

        return view('marks.unlock-requests', [
            'branches' => $user->hasGlobalAccessScope() ? Branch::withoutGlobalScopes()->orderBy('name')->get(['id', 'name']) : collect(),
            'canDecide' => $user->hasPermission('marks.unlock_decide') && $user->hasGlobalAccessScope(),
            'periods' => SheetReviewPrintBuilder::PERIODS,
            'rounds' => SheetReviewPrintBuilder::ROUNDS,
        ]);
    }
}
