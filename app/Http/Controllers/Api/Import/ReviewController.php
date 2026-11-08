<?php

namespace App\Http\Controllers\Api\Import;

use App\Http\Controllers\Controller;
use App\Models\Import\ImportBatch;
use App\Models\Import\ImportDiscrepancy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** contracts/routes.md "discrepancies". Foundation serves the read side; the review action (never changes the official result) and the xlsx report come with the discrepancy story. */
class ReviewController extends Controller
{
    public function discrepancies(Request $request, int $id): JsonResponse
    {
        if (! ImportBatch::query()->whereKey($id)->exists()) {
            return response()->json(['success' => false, 'status' => 'error', 'code' => 'NOT_FOUND', 'message' => 'دفعة الاستيراد غير موجودة.'], 404);
        }
        $query = ImportDiscrepancy::query()->where('import_batch_id', $id)->orderBy('id');
        if ($request->filled('review_status')) {
            $query->where('review_status', (string) $request->query('review_status'));
        }
        $page = $query->paginate(min(200, max(1, (int) $request->query('per_page', 50))));

        return response()->json([
            'success' => true, 'status' => 'success', 'message' => 'تم جلب فروق النتائج.',
            'data' => ['items' => $page->items(), 'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage()],
        ]);
    }
}
