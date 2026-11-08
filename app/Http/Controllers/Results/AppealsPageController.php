<?php

namespace App\Http\Controllers\Results;

use App\Http\Controllers\Api\Results\AppealController;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Results\Appeal;
use App\Services\Results\AppealLabels;
use App\Services\Results\AppealPresenter;
use App\Services\Results\AppealService;
use App\Services\Results\ResultLabels;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * «الطعون»: the appeals of the branch (or of every branch for the central staff) with the filing form, the branch review sheet and
 * the central decision. Same permissions and branch scope as /api/v1/appeals, which the buttons call; the page never changes a status.
 */
class AppealsPageController extends Controller
{
    public function __construct(private readonly AppealController $api, private readonly AppealPresenter $presenter) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $status = in_array($request->query('status'), Appeal::STATUSES, true) ? $request->query('status') : null;
        $years = AcademicYear::orderByDesc('id')->get(['id', 'name', 'is_current']);
        $year = $request->query('year') ? (int) $request->query('year') : null;

        $rows = $this->presenter->many($this->api->listing($request, array_filter([
            'status' => $status, 'year' => $year, 'branch' => $request->query('branch'),
        ])), true);

        return view('results.appeals', [
            'rows' => $rows,
            'years' => $years, 'yearId' => $year, 'statusFilter' => $status,
            'statuses' => AppealLabels::statuses(),
            'rounds' => collect(AppealService::APPEALABLE_ROUNDS)->mapWithKeys(fn ($r) => [$r => ResultLabels::round($r)])->all(),
            'branches' => $user->hasGlobalAccessScope() ? Branch::orderBy('name')->get(['id', 'name']) : collect(),
            'branchId' => $request->query('branch') ? (int) $request->query('branch') : null,
            'canFile' => $user->hasPermission('appeals.file'),
            'canReview' => $user->hasPermission('appeals.review'),
            'canDecide' => $user->hasPermission('appeals.decide'),
        ]);
    }
}
