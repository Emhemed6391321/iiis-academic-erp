<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\ReportRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Feature 008 (contracts/http-api.md): GET /api/v1/reports/catalog and one GET per report. Every route sits behind
 * `module.closed:reports_statistics` and the report's own permission; this controller only validates the shared filters (which
 * also fixes the branch scope), asks the registry to run the report and wraps the unified result in the standard envelope.
 * Reports never write academic data.
 */
class ReportController extends Controller
{
    public function __construct(private readonly ReportRegistry $registry) {}

    public function catalog(Request $request): JsonResponse
    {
        return $this->ok('', ['reports' => $this->registry->catalogFor($request->user())]);
    }

    public function show(Request $request, string $code): JsonResponse
    {
        $user = $request->user();
        $filters = ReportFilters::fromRequest($request, $user);

        return $this->ok('', $this->registry->run($code, $filters, $user)->toArray());
    }

    private function ok(string $message, mixed $data = null): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data]);
    }
}
