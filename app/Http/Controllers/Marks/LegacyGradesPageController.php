<?php

namespace App\Http\Controllers\Marks;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** The read-only legacy grades screen. The rows come from /api/v1/marks/legacy/*; this supplies the branch list (HQ) or the fixed branch. */
class LegacyGradesPageController extends Controller
{
    public function show(Request $request): View
    {
        $user = $request->user();
        $isHq = $user->hasGlobalAccessScope();

        return view('marks.legacy-grades', [
            'isHq' => $isHq,
            'branches' => $isHq ? Branch::withoutGlobalScopes()->orderBy('name')->get(['id', 'name']) : collect(),
            'branchNames' => Branch::withoutGlobalScopes()->pluck('name', 'id'),
            'levelNames' => \App\Models\StudyYear::pluck('name', 'id'),
            'ownBranch' => $isHq ? null : Branch::withoutGlobalScopes()->find($user->branch_id, ['id', 'name']),
        ]);
    }
}
