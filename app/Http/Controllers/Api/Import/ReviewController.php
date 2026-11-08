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
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use App\Services\Import\DiscrepancyAnalyzer;
use App\Services\Import\DiscrepancyReportBuilder;
use App\Services\Import\DiscrepancyReviewService;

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
        $this->find($id);
        $query = ImportDiscrepancy::query()->where('import_batch_id', $id)->orderBy('id');
        if ($request->filled('review_status')) {
            $query->where('review_status', (string) $request->query('review_status'));
        }
        if ($request->filled('kind')) {
            $query->where('kind', (string) $request->query('kind'));
        }
        $page = $query->paginate(min(200, max(1, (int) $request->query('per_page', 50))));
        $enrollments = DB::table('student_enrollments as e')->join('students as s', 's.id', '=', 'e.student_id')->join('academic_years as y', 'y.id', '=', 'e.academic_year_id')
            ->whereIn('e.id', collect($page->items())->pluck('student_enrollment_id')->unique())
            ->get(['e.id', 's.first_name', 's.father_name', 's.grandfather_name', 's.family_name', 'y.name as year_name'])->keyBy('id');
        $subjects = DB::table('subjects')->whereIn('id', collect($page->items())->pluck('subject_id')->filter()->unique())->pluck('default_name', 'id');
        $items = array_map(function ($d) use ($enrollments, $subjects) {
            $e = $enrollments[$d->student_enrollment_id] ?? null;

            return $d->toArray() + [
                'kind_label' => DiscrepancyAnalyzer::KIND_LABELS[$d->kind] ?? $d->kind,
                'review_label' => DiscrepancyReportBuilder::REVIEW_LABELS[$d->review_status] ?? $d->review_status,
                'student_name' => $e === null ? '' : trim("{$e->first_name} {$e->father_name} {$e->grandfather_name} {$e->family_name}"),
                'year_name' => $e?->year_name, 'subject_name' => $d->subject_id === null ? null : ($subjects[$d->subject_id] ?? null),
            ];
        }, $page->items());

        return $this->ok('تم جلب فروق النتائج.', ['items' => $items, 'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage()]);
    }

    public function discrepancyReport(DiscrepancyReportBuilder $report, int $id): Response
    {
        $batch = $this->find($id);
        if ($report->useCsv($batch)) {
            return $report->csv($batch);
        }

        return response($report->xlsx($batch), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . $report->fileName($batch, 'xlsx') . '"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function reviewDiscrepancy(Request $request, DiscrepancyReviewService $review, int $id): JsonResponse
    {
        $d = $review->review($id, $request->user(), (string) $request->input('review_status', ''), (string) $request->input('note', ''));

        return $this->ok('تم تسجيل قرار المراجعة. النتيجة الرسمية القديمة لم تتغير.', $d->toArray());
    }
}
