<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MetricsCacheService;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HQDashboardController extends Controller
{
    public function __construct(
        protected MetricsCacheService $metricsCache
    ) {}

    public function getSummary(Request $request): JsonResponse
    {
        $forceRefresh = $request->boolean('refresh', false);
        $user = $request->user() ?: \Illuminate\Support\Facades\Auth::user();
        $branchId = ($user && !$user->hasGlobalAccessScope()) ? $user->branch_id : null;

        $data = $this->metricsCache->getHQSummary($branchId, $forceRefresh);
        // the figures are cached per branch, not per user: the marks go only to those who may open them
        if (! $user?->hasPermission('marks.view') || ! FeatureSwitch::isOpen('marks_entry')) {
            $data['marks'] = null;
        }

        return response()->json(array_merge([
            'success' => true,
        ], $data));
    }
}
