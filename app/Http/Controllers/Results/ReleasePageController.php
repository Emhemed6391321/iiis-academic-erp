<?php

namespace App\Http\Controllers\Results;

use App\Exceptions\Results\ResultsException;
use App\Http\Controllers\Api\Results\ReleaseController;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Results\ResultRelease;
use App\Services\Results\ReleaseLabels;
use App\Services\Results\ReleaseListingService;
use App\Services\Results\ReleaseScopeResolver;
use App\Services\Results\ResultGate;
use App\Services\Results\ResultLabels;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * «إعلان النتائج»: the branch release page (state of one round, send for approval, announce, the general sheet once the gate
 * opens it) and the HQ central board. Same permissions and branch scope as /api/v1/releases, which the buttons call; the
 * page itself never changes a state.
 */
class ReleasePageController extends Controller
{
    public function __construct(
        private readonly ReleaseListingService $listings,
        private readonly ReleaseScopeResolver $scope,
        private readonly ResultGate $gate,
    ) {}

    public function branch(Request $request): View
    {
        $user = $request->user();
        $years = AcademicYear::orderByDesc('id')->get(['id', 'name', 'is_current']);
        $yearId = (int) ($request->query('year') ?: ($years->firstWhere('is_current', true)?->id ?? $years->first()?->id ?? 0));
        $round = in_array($request->query('round'), ReleaseScopeResolver::rounds(), true) ? $request->query('round') : 'FIRST';

        $branchId = null;
        try {
            $branchId = $this->scope->branchFor($user, $request->query('branch')); // a foreign branch is a 404
        } catch (ResultsException) {
            // a central user who has not chosen a branch yet
        }

        $summary = null;
        $sheet = null;
        if ($branchId !== null && $years->contains('id', $yearId)) {
            $summary = $this->listings->releaseSummary($branchId, $yearId, $round);
            if ($this->gate->allows($branchId, $yearId, $round, ResultGate::GENERAL_SHEET)) {
                $sheet = $this->listings->generalSheet($branchId, $yearId, $round, $user);
            }
        }
        $rows = $sheet['rows'] ?? [];

        return view('results.releases', [
            'mode' => 'branch',
            'years' => $years, 'yearId' => $yearId, 'round' => $round,
            'rounds' => collect(ReleaseScopeResolver::rounds())->mapWithKeys(fn ($r) => [$r => ResultLabels::round($r)])->all(),
            'branches' => $user->hasGlobalAccessScope() ? Branch::orderBy('name')->get(['id', 'name']) : collect(),
            'branchId' => $branchId,
            'summary' => $summary,
            'rows' => $rows,
            'totals' => ['all' => count($rows), 'passed' => count(array_filter($rows, fn ($r) => $r['stat_outcome'] === 'PASSED')), 'failed' => count(array_filter($rows, fn ($r) => $r['stat_outcome'] === 'FAILED'))],
            'approvalState' => $sheet['approval_state'] ?? null,
            'sectionNote' => $user->isSectionRestricted() ? \App\Services\Results\ResultSectionScope::ONLY_MINE_NOTE : null,
            'canRequest' => ! $user->isSectionRestricted() && $summary !== null && $summary['state'] === ResultRelease::STATE_NONE && $user->hasPermission('results.request_release'),
            'canAnnounce' => ! $user->isSectionRestricted() && $summary !== null && $summary['state'] === ResultRelease::STATE_CENTRAL_APPROVED && $user->hasPermission('results.announce'),
            'states' => collect(ResultRelease::STATES)->mapWithKeys(fn ($s) => [$s => ReleaseLabels::state($s)])->all(),
        ]);
    }

    public function board(Request $request): View
    {
        abort_unless($request->user()->hasGlobalAccessScope(), 403, 'لوحة الاعتماد المركزي من اختصاص الإدارة العامة.');
        $years = AcademicYear::orderByDesc('id')->get(['id', 'name', 'is_current']);
        $filters = [
            'year' => $request->query('year') ?: ($years->firstWhere('is_current', true)?->id ?? $years->first()?->id),
            'state' => in_array($request->query('state'), ResultRelease::STATES, true) ? $request->query('state') : null,
        ];

        return view('results.releases', [
            'mode' => 'board',
            'years' => $years, 'yearId' => (int) $filters['year'], 'stateFilter' => $filters['state'],
            'rows' => ReleaseController::boardRows($filters),
            'states' => collect(ResultRelease::STATES)->mapWithKeys(fn ($s) => [$s => ReleaseLabels::state($s)])->all(),
            'canApprove' => $request->user()->hasPermission('results.approve_release'),
        ]);
    }
}
