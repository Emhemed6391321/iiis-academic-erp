<?php

namespace App\Http\Controllers\Api\Import;

use App\Http\Controllers\Controller;
use App\Models\Import\ImportBatch;
use App\Models\Import\ImportDiscrepancy;
use App\Services\Import\BatchApprovalService;
use App\Services\Import\BatchPresenter;
use App\Services\Import\ImportException;
use App\Services\Import\MatchReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** contracts/routes.md "discrepancies". Foundation serves the read side; the review action (never changes the official result) and the xlsx report come with the discrepancy story. */
class ReviewController extends Controller
{
    public function __construct(private readonly MatchReviewService $matches, private readonly BatchApprovalService $approval) {}

    public function matchesList(Request $request, int $id): JsonResponse
    {
        $data = $this->matches->pending($this->find($id), $request->boolean('all'), min(500, max(1, (int) $request->query('limit', 100))));

        return $this->ok('تم جلب المطابقات المعلّقة.', $data);
    }

    public function resolve(Request $request, int $id, int $row): JsonResponse
    {
        $batch = $this->find($id);
        $this->matches->resolve($batch, $row, $request->user(), $request->only(['decision', 'student_id', 'fields']));

        return $this->ok('تم تسجيل قرار المطابقة. لم يتغير شيء في سجلات الطلبة الحية.', ['pending_matches' => $this->approval->pendingMatches($batch->refresh())]);
    }

    public function summary(int $id): JsonResponse
    {
        return $this->ok('تم جلب ملخص المراجعة.', $this->approval->summary($this->find($id)));
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $batch = $this->approval->approve($this->find($id), $request->user(), $request->only(['ack_warnings', 'note', 'result_modes']));

        return $this->ok('تم اعتماد الدفعة. لم تُكتب أي بيانات حية بعد؛ التنفيذ إجراء صريح منفصل.', BatchPresenter::describe($batch));
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $batch = $this->approval->reject($this->find($id), $request->user(), (string) $request->input('reason', ''));

        return $this->ok('تم رفض الدفعة وبقيت محفوظة للأرشيف.', BatchPresenter::describe($batch));
    }

    private function find(int $id): ImportBatch
    {
        return ImportBatch::query()->find($id) ?? throw new ImportException('NOT_FOUND', 'دفعة الاستيراد غير موجودة.', 404);
    }

    private function ok(string $message, mixed $data): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data]);
    }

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
