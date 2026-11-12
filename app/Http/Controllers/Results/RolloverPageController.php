<?php

namespace App\Http\Controllers\Results;

use App\Exceptions\Results\ResultsException;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Results\RolloverItem;
use App\Models\Results\RolloverRun;
use App\Services\Results\ReleaseScopeResolver;
use App\Services\Rollover\ReconciliationReporter;
use App\Services\Rollover\RolloverExecutor;
use App\Services\Rollover\RolloverLabels;
use App\Services\Rollover\RolloverPlanner;
use App\Services\Rollover\RolloverRunService;
use App\Services\Rollover\YearCloseService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * «الترحيل السنوي»: the console of one branch's rollover (dry run, blocked list with reasons, progress, reconciliation, revert), the
 * HQ overdue board and the year close box. Same permissions and branch scope as /api/v1/rollover, which the buttons call; the page
 * itself never changes anything.
 */
class RolloverPageController extends Controller
{
    public function __construct(
        private readonly ReleaseScopeResolver $scope,
        private readonly RolloverPlanner $planner,
        private readonly RolloverExecutor $executor,
        private readonly RolloverRunService $runs,
        private readonly YearCloseService $years,
        private readonly \App\Services\Rollover\IntisabRenewalService $renewals,
        private readonly \App\Http\Controllers\Api\Rollover\RolloverController $api,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $years = AcademicYear::orderByDesc('id')->get(['id', 'name', 'is_current', 'lifecycle']);
        $from = (int) $request->query('from_year');
        $to = (int) $request->query('to_year');
        $valid = $years->contains('id', $from) && $years->contains('id', $to) && $from !== $to;

        $branchId = null;
        try {
            $branchId = $this->scope->branchFor($user, $request->query('branch')); // a foreign branch is a 404
        } catch (ResultsException) {
            // a central user who has not chosen a branch yet
        }

        $run = null;
        $plan = null;
        $blockedMessage = null;
        $rows = [];
        $progress = null;
        $report = null;
        // Client decision 2026-11-10: the rollover is general administration only; other holders of this page get the renewals list alone.
        if ($user->hasPermission('rollover.plan') && ! $user->isSectionRestricted() && $valid && $branchId !== null) {
            $run = RolloverRun::query()->where(['branch_id' => $branchId, 'from_year_id' => $from, 'to_year_id' => $to])->first();
            try {
                if ($run !== null && ! in_array($run->status, [RolloverRun::STATUS_PLANNED, RolloverRun::STATUS_CANCELLED, RolloverRun::STATUS_REVERTED], true)) {
                    $plan = $run->plan_summary;
                    $rows = $this->itemRows($run);
                } else {
                    $preview = $this->planner->preview($branchId, $from, $to);
                    $plan = $preview['summary'];
                    $request->merge(['branch' => $branchId, 'from_year' => $from, 'to_year' => $to]);
                    $rows = $this->api->preview($request)->getData(true)['data']['rows'];
                }
            } catch (ResultsException $e) {
                $blockedMessage = $e->getMessage();
            }
            if ($run !== null) {
                $progress = $this->executor->progress($run);
                $report = $run->reconciliation;
            }
        }

        $hq = $user->hasGlobalAccessScope() && $user->hasPermission('rollover.plan');
        $status = $hq && $from > 0 && $years->contains('id', $from) && $user->hasPermission('year.close') ? $this->years->status($years->firstWhere('id', $from)) : null;

        return view('results.rollover', [
            'years' => $years, 'from' => $from, 'to' => $to, 'branchId' => $branchId,
            'branches' => $hq ? Branch::orderBy('name')->get(['id', 'name']) : collect(),
            'run' => $run, 'plan' => $plan, 'rows' => $rows, 'progress' => $progress, 'report' => $report, 'blockedMessage' => $blockedMessage,
            'labels' => ReconciliationReporter::LABELS, 'outcomes' => RolloverLabels::outcomes(),
            'canRun' => ! $user->isSectionRestricted() && $user->hasPermission('rollover.run'), 'canPlan' => ! $user->isSectionRestricted() && $user->hasPermission('rollover.plan'),
            'renewals' => \App\Services\Results\ResultSectionScope::filterRenewals($this->renewals->pending(), $user), 'canConfirmRenewal' => $user->hasPermission('enrollment_changes.request|enrollment_changes.decide'),
            'canRevert' => ! $user->isSectionRestricted() && $user->hasPermission('rollover.override'), 'canMovementException' => $hq && $user->hasPermission('rollover.override'), 'canClose' => $hq && $user->hasPermission('year.close'),
            'overdue' => $hq ? $this->runs->overdue()->map(fn (RolloverRun $r) => [
                'branch' => Branch::withoutGlobalScopes()->whereKey($r->branch_id)->value('name'), 'status' => RolloverLabels::runStatus($r->status),
                'deadline' => $r->deadline_at?->format('Y-m-d'), 'days' => (int) $r->deadline_at->diffInDays(now()),
            ])->all() : [],
            'closeStatus' => $status === null ? null : [
                'closed' => $status['closed'], 'unfinished_ids' => $status['unfinished_branch_ids'], 'unfinished' => Branch::query()->whereIn('id', $status['unfinished_branch_ids'])->orderBy('name')->pluck('name')->all(),
                'last' => $status['last_event'],
            ],
        ]);
    }

    /** @return array<int, array<string, mixed>> items in error first, then the blocked ones, then the rest (at most 300; the full list is the API's, paginated) */
    private function itemRows(RolloverRun $run): array
    {
        $items = RolloverItem::query()->where('run_id', $run->id)
            ->orderByRaw("case when status = 'ERROR' then 0 when outcome = 'BLOCKED' then 1 when status = 'PENDING' then 2 else 3 end")->orderBy('id')->limit(300)->get();

        return $this->api->itemRows($items);
    }
}
