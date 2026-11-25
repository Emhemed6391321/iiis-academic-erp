<?php

namespace App\Http\Controllers\Api\Marks;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Marks\AcademicYearGradeSystem;
use App\Services\Marks\LegacyGradeReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Feature 004 / US9: read-only window onto the legacy grade tables, labelled with the system that owns each year.
 * Branch users see only their own branch (a foreign branch id is a 404, no existence leak); HQ may filter by branch.
 */
class LegacyGradesController extends Controller
{
    public function __construct(private readonly LegacyGradeReader $reader)
    {
    }

    public function years(Request $request): JsonResponse
    {
        $user = $request->user();
        $branchId = $user->hasGlobalAccessScope() ? null : (int) ($user->branch_id ?? -1);

        return response()->json(['success' => true, 'status' => 'ok', 'data' => $this->reader->years($branchId, $user->sectionIds())]);
    }

    public function grades(Request $request): JsonResponse
    {
        $v = $request->validate([
            'year' => ['required', 'integer', 'min:1'],
            'branch' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:500'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $yearId = (int) $v['year'];
        if (! $this->reader->yearExists($yearId)) {
            return $this->notFound();
        }

        $user = $request->user();
        $requested = isset($v['branch']) ? (int) $v['branch'] : null;
        if ($user->hasGlobalAccessScope()) {
            if ($requested !== null && ! Branch::withoutGlobalScopes()->whereKey($requested)->exists()) {
                return $this->notFound();
            }
            $branchId = $requested;
        } else {
            $own = (int) ($user->branch_id ?? -1);
            if ($requested !== null && $requested !== $own) {
                return $this->notFound();
            }
            $branchId = $own;
        }

        $page = (int) ($v['page'] ?? 1);
        $perPage = (int) ($v['per_page'] ?? 200);
        $result = $this->reader->grades($yearId, $branchId, $page, $perPage, $user->sectionIds(), $v['q'] ?? null);
        $system = $this->reader->systemOf($yearId);

        return response()->json([
            'success' => true, 'status' => 'ok',
            'system' => $system, 'system_label' => LegacyGradeReader::SYSTEM_LABELS[$system],
            'read_only' => $system === AcademicYearGradeSystem::LEGACY,
            'data' => $result['rows'],
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $result['total']],
        ]);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['success' => false, 'status' => 'error', 'code' => 'not_found', 'message' => 'غير موجود.'], 404);
    }
}
