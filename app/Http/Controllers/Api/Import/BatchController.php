<?php

namespace App\Http\Controllers\Api\Import;

use App\Http\Controllers\Controller;
use App\Models\Import\ImportBatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * contracts/routes.md "batches". Foundation (Phase 2) serves the read side only (list and one batch); the upload,
 * validate, approve, run, reject and rollback endpoints are added by the story phases, each with its own permission.
 */
class BatchController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $page = ImportBatch::query()->orderByDesc('id')->paginate(min(100, max(1, (int) $request->query('per_page', 25))));

        return response()->json([
            'success' => true, 'status' => 'success', 'message' => 'تم جلب دفعات الاستيراد.',
            'data' => ['items' => $page->items(), 'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage()],
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $batch = ImportBatch::query()->find($id);
        if ($batch === null) {
            return response()->json(['success' => false, 'status' => 'error', 'code' => 'NOT_FOUND', 'message' => 'دفعة الاستيراد غير موجودة.'], 404);
        }

        return response()->json(['success' => true, 'status' => 'success', 'message' => 'تم جلب الدفعة.', 'data' => $batch]);
    }
}
