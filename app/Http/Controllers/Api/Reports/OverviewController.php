<?php

namespace App\Http\Controllers\Api\Reports;

use App\Http\Controllers\Controller;
use App\Services\Reports\OverviewService;
use App\Services\Reports\ReportFilters;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /api/v1/reports/overview?year= : role-aware counts for the top of the reports screen (read-only). */
class OverviewController extends Controller
{
    public function __invoke(Request $request, OverviewService $overview): JsonResponse
    {
        $user = $request->user();
        $branch = $request->query('branch_id');
        ReportFilters::branchFor($user, ($branch === null || $branch === '') ? null : (int) $branch); // a foreign branch id is refused like every report
        $data = $request->validate(['year' => ['nullable', 'integer', 'exists:academic_years,id']], ['year.exists' => 'العام الدراسي غير موجود.']);

        return response()->json(['success' => true, 'status' => 'success', 'message' => '', 'data' => $overview->build($user, isset($data['year']) ? (int) $data['year'] : null)]);
    }
}
