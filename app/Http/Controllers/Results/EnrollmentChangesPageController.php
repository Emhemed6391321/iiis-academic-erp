<?php

namespace App\Http\Controllers\Results;

use App\Http\Controllers\Api\Results\EnrollmentChangeController;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Results\EnrollmentChangeRequest as Change;
use App\Services\AdministrativeRequestService;
use App\Services\Enrollment\EnrollmentChangeLabels;
use App\Services\Enrollment\EnrollmentChangeService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * «طلبات تغيير القيد»: exceptional year, suspension, resume, withdrawal and the next-year type change, with the automatic
 * proposals. Same permissions and branch scope as /api/v1/enrollment-changes, which the buttons call; the page never changes a status.
 */
class EnrollmentChangesPageController extends Controller
{
    public function __construct(private readonly EnrollmentChangeController $api, private readonly EnrollmentChangeService $changes) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $status = in_array($request->query('status'), Change::STATUSES, true) ? $request->query('status') : null;
        $type = in_array($request->query('type'), Change::TYPES, true) ? $request->query('type') : null;

        $rows = $this->changes->present($this->api->listing($request, array_filter([
            'status' => $status, 'type' => $type, 'branch' => $request->query('branch'),
        ])));
        $registry = EnrollmentChangeService::REQUEST_TYPE;
        $rows = array_map(fn (array $r) => $r + [
            'can_decide' => $r['status'] === Change::STATUS_PENDING_HQ && $user->hasGlobalAccessScope() && AdministrativeRequestService::canDecideType($registry[$r['type']], $user),
            'can_apply' => $r['status'] === Change::STATUS_APPROVED && ($r['type'] === Change::TYPE_SUSPENSION
                ? $user->hasPermission(EnrollmentChangeService::SUSPEND_PERMISSION)
                : $user->hasPermission('enrollment_changes.apply_suspension') || $user->hasPermission('enrollment_changes.request') || $user->hasPermission('enrollment_changes.decide')),
            'can_cancel' => in_array($r['status'], [Change::STATUS_SUGGESTED, Change::STATUS_PENDING_HQ], true)
                && ($user->hasPermission('enrollment_changes.request') || $user->hasPermission('enrollment_changes.decide')),
        ], $rows);

        return view('results.enrollment-changes', [
            'rows' => $rows,
            'years' => AcademicYear::orderByDesc('id')->get(['id', 'name']),
            'types' => EnrollmentChangeLabels::types(), 'statuses' => EnrollmentChangeLabels::statuses(),
            'typeFilter' => $type, 'statusFilter' => $status,
            'branches' => $user->hasGlobalAccessScope() ? Branch::orderBy('name')->get(['id', 'name']) : collect(),
            'branchId' => $request->query('branch') ? (int) $request->query('branch') : null,
            'canRequest' => $user->hasPermission('enrollment_changes.request'),
            'enrollmentTypes' => ['REGULAR' => EnrollmentChangeLabels::enrollmentType('REGULAR'), 'INTISAB' => EnrollmentChangeLabels::enrollmentType('INTISAB')],
        ]);
    }
}
