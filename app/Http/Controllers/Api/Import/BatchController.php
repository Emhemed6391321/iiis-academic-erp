<?php

namespace App\Http\Controllers\Api\Import;

use App\Http\Controllers\Controller;
use App\Models\Import\ImportBatch;
use App\Services\Import\BatchPresenter;
use App\Services\Import\BatchRollbackService;
use App\Services\Import\ErrorReportBuilder;
use App\Services\Import\ImportAuditor;
use App\Services\Import\ImportException;
use App\Services\Import\ImportExecutor;
use App\Services\Import\ImportLockTakenException;
use App\Services\Import\ImportUploadService;
use App\Services\Import\StagingPipeline;
use App\Services\Import\ValidationCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * contracts/routes.md "batches": upload and resubmit (staging only), list, one batch with its progress, the rows with their
 * findings, the small-batch slice driver and the error report. Approval, execution and rollback belong to later stories.
 */
class BatchController extends Controller
{
    public function __construct(private readonly ImportUploadService $uploads, private readonly StagingPipeline $pipeline, private readonly ImportExecutor $executor) {}

    public function store(Request $request): JsonResponse
    {
        $batch = $this->uploads->store($request->user(), (string) $request->input('template_type', ''), $request->file('file'), $request->filled('inbox_file') ? (string) $request->input('inbox_file') : null);

        return $this->ok('تم رفع الملف وإنشاء دفعة الاستيراد. لم يُكتب شيء في سجلات الطلبة.', BatchPresenter::describe($batch), 201);
    }

    public function resubmit(Request $request, int $id): JsonResponse
    {
        $parent = $this->find($id);
        if (in_array($parent->status, ['executing', 'rolling_back'], true)) {
            throw new ImportException('BATCH_BUSY', 'الدفعة قيد التنفيذ أو التراجع؛ لا يُرفع تصحيح لها الآن.', 409);
        }
        $batch = $this->uploads->store($request->user(), $parent->template_type, $request->file('file'), $request->filled('inbox_file') ? (string) $request->input('inbox_file') : null, $parent);

        return $this->ok("تم رفع الملف المصحّح كدفعة جديدة مرتبطة بالدفعة {$parent->public_no}. الدفعة الأصلية وصفوفها لم تتغير.", BatchPresenter::describe($batch), 201);
    }

    public function index(Request $request): JsonResponse
    {
        $query = ImportBatch::query()->orderByDesc('id');
        foreach (['status', 'template_type'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, (string) $request->query($filter));
            }
        }
        $page = $query->paginate(min(100, max(1, (int) $request->query('per_page', 25))));

        return $this->ok('تم جلب دفعات الاستيراد.', [
            'items' => array_map(fn (ImportBatch $b) => BatchPresenter::describe($b), $page->items()),
            'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage(),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $batch = $this->find($id);
        $data = BatchPresenter::describe($batch);
        $data['issue_counts'] = DB::table('import_issues')->where('import_batch_id', $id)->selectRaw('code, severity, count(*) as n')->groupBy('code', 'severity')->get()
            ->map(fn ($r) => ['code' => $r->code, 'label' => ValidationCatalog::label($r->code), 'severity' => $r->severity, 'severity_label' => ValidationCatalog::severityLabel($r->severity), 'count' => (int) $r->n])->all();
        $data['parent_public_no'] = $batch->parent_batch_id ? ImportBatch::query()->whereKey($batch->parent_batch_id)->value('public_no') : null;

        return $this->ok('تم جلب الدفعة.', $data);
    }

    public function rows(Request $request, int $id): JsonResponse
    {
        $this->find($id);
        $q = DB::table('import_rows')->where('import_batch_id', $id)->orderBy('id');
        foreach (['status', 'row_type', 'match_status'] as $filter) {
            if ($request->filled($filter)) {
                $q->where($filter, (string) $request->query($filter));
            }
        }
        if ($request->filled('severity') || $request->filled('code')) {
            $q->whereExists(function ($w) use ($request) {
                $w->select(DB::raw(1))->from('import_issues')->whereColumn('import_issues.import_row_id', 'import_rows.id');
                if ($request->filled('severity')) {
                    $w->where('import_issues.severity', (string) $request->query('severity'));
                }
                if ($request->filled('code')) {
                    $w->where('import_issues.code', (string) $request->query('code'));
                }
            });
        }
        $page = $q->paginate(min(200, max(1, (int) $request->query('per_page', 50))));
        $ids = collect($page->items())->pluck('id')->all();
        $issues = $ids === [] ? collect() : DB::table('import_issues')->whereIn('import_row_id', $ids)->orderBy('id')->get()->groupBy('import_row_id');

        $items = array_map(fn ($r) => [
            'id' => $r->id, 'file_row_no' => $r->file_row_no, 'row_type' => $r->row_type, 'status' => $r->status,
            'status_label' => BatchPresenter::ROW_STATUS_LABELS[$r->status] ?? $r->status, 'match_status' => $r->match_status,
            'match_label' => BatchPresenter::MATCH_LABELS[$r->match_status] ?? $r->match_status, 'matched_student_id' => $r->matched_student_id,
            'values' => json_decode((string) $r->raw_json, true),
            'issues' => ($issues[$r->id] ?? collect())->map(fn ($i) => [
                'code' => $i->code, 'label' => ValidationCatalog::label($i->code), 'severity' => $i->severity, 'severity_label' => ValidationCatalog::severityLabel($i->severity),
                'column' => $i->column_name, 'message' => $i->message_ar,
            ])->values()->all(),
        ], $page->items());

        return $this->ok('تم جلب صفوف الدفعة.', ['items' => $items, 'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage()]);
    }

    /** One slice (<= 15 s) of the staging run for a SMALL batch; larger ones are refused with the ready command. */
    public function runSlice(int $id): JsonResponse
    {
        $batch = $this->find($id);
        if ((int) $batch->rows_total > (int) config('import.http_max_rows', 5000)) {
            throw new ImportException('TOO_LARGE_FOR_HTTP', 'الدفعة أكبر من أن تُشغَّل من المتصفح (' . $batch->rows_total . ' صف، الحد ' . config('import.http_max_rows') . '). شغّلها على الخادم بالأمر: ' . BatchPresenter::command($batch), 409, [], ['artisan_command' => BatchPresenter::command($batch)]);
        }
        if (in_array($batch->status, ['executing', 'approved', 'failed'], true) && $batch->approved_by !== null) {
            return $this->executionSlice($batch);
        }
        if (! in_array($batch->status, StagingPipeline::ACTIVE, true)) {
            return $this->ok('لا عمل متبقٍ لهذه الدفعة في مرحلة التحقق.', BatchPresenter::describe($batch) + ['slice_done' => true]);
        }
        try {
            $batch = $this->pipeline->advance($batch, 15);
        } catch (ImportLockTakenException $e) {
            throw new ImportException('LOCK_TAKEN', 'دفعة أخرى أو تشغيل آخر يعمل الآن؛ انتظر انتهاءه ثم أعد المحاولة.', 409);
        }

        return $this->ok('تم تنفيذ شريحة من التحقق.', BatchPresenter::describe($batch) + ['slice_done' => ! in_array($batch->status, StagingPipeline::ACTIVE, true)]);
    }

    /**
     * The explicit execute action for a SMALL approved batch from the browser: checks the preconditions, moves it to executing and
     * runs the first slice. Bigger batches are refused with the server command (night window, `import:run --execute`).
     */
    public function execute(int $id): JsonResponse
    {
        $batch = $this->find($id);
        if ($batch->status === 'executed') {
            return $this->ok('نُفّذت هذه الدفعة سابقاً؛ لا شيء يُعاد.', BatchPresenter::describe($batch) + ['slice_done' => true]);
        }
        if ((int) $batch->rows_total > (int) config('import.http_max_rows', 5000)) {
            $command = BatchPresenter::command($batch) . ' --execute';
            throw new ImportException('TOO_LARGE_FOR_HTTP', 'الدفعة أكبر من أن تُنفَّذ من المتصفح (' . $batch->rows_total . ' صف، الحد ' . config('import.http_max_rows') . '). نفّذها على الخادم ليلاً بالأمر: ' . $command, 409, [], ['artisan_command' => $command]);
        }
        $this->executor->start($batch);

        return $this->executionSlice($batch->refresh());
    }

    private function executionSlice(ImportBatch $batch): JsonResponse
    {
        if ($batch->status !== 'executing') {
            $this->executor->start($batch);
        }
        try {
            $batch = $this->executor->advance($batch->refresh(), 15);
        } catch (ImportLockTakenException) {
            throw new ImportException('LOCK_TAKEN', 'دفعة أخرى أو تشغيل آخر يعمل الآن؛ انتظر انتهاءه ثم أعد المحاولة.', 409);
        } catch (\Throwable $e) {
            throw new ImportException('EXECUTION_FAILED', 'توقف التنفيذ عند جزء: ' . $e->getMessage() . ' — ما سبقه سليم ويمكن الاستئناف.', 500, [], BatchPresenter::describe($batch->refresh()));
        }

        return $this->ok($batch->status === 'executed' ? 'اكتمل التنفيذ.' : 'تم تنفيذ شريحة.', BatchPresenter::describe($batch) + ['slice_done' => $batch->status !== 'executing']);
    }

    /** POST /batches/{id}/rollback: logical rollback of a SMALL batch from the browser; big ones are left to `import:rollback`. */
    public function rollback(Request $request, BatchRollbackService $rollback, int $id): JsonResponse
    {
        $batch = $this->find($id);
        if ($batch->status === 'rolled_back') {
            return $this->ok('تم التراجع عن هذه الدفعة سابقاً؛ لا شيء يتغير.', BatchPresenter::describe($batch));
        }
        if ((int) $batch->rows_total > (int) config('import.http_max_rows', 5000)) {
            $command = BatchPresenter::onServer($batch, "import:rollback {$batch->id} --reason=\"...\"");
            throw new ImportException('TOO_LARGE_FOR_HTTP', 'الدفعة أكبر من أن يُتراجع عنها من المتصفح؛ شغّل الأمر على الخادم: ' . $command, 409, [], ['artisan_command' => $command]);
        }
        $rollback->begin($batch, $request->user(), (string) $request->input('reason', ''));
        try {
            $batch = $rollback->advance($batch->refresh(), 15, (int) config('import.chunk_default', 500));
        } catch (ImportLockTakenException) {
            throw new ImportException('LOCK_TAKEN', 'دفعة أخرى أو تشغيل آخر يعمل الآن؛ انتظر انتهاءه ثم أعد المحاولة.', 409);
        } catch (\Throwable $e) {
            throw new ImportException('ROLLBACK_FAILED', 'توقف التراجع عند جزء: ' . $e->getMessage() . ' — لم يُحذف شيء ويمكن الاستئناف.', 500, [], BatchPresenter::describe($batch->refresh()));
        }

        return $this->ok($batch->status === 'rolled_back' ? 'تم التراجع عن الدفعة: أُبطلت السجلات المستوردة دون حذف.' : 'تم تنفيذ جزء من التراجع؛ أعد الطلب للمتابعة.', BatchPresenter::describe($batch));
    }

    public function issuesReport(ErrorReportBuilder $report, int $id): Response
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

    /** FR-038: the file exactly as it was uploaded. It holds personal data, so every download is audited. */
    public function original(ImportAuditor $auditor, int $id): Response
    {
        $batch = $this->find($id);
        $path = (string) $batch->original_file_path;
        if ($path === '' || ! Storage::disk('local')->exists($path)) {
            throw new ImportException('ORIGINAL_MISSING', 'الملف الأصلي لهذه الدفعة غير موجود في التخزين.', 404);
        }
        $auditor->batchEvent('IMPORT_ORIGINAL_DOWNLOADED', $batch, ['file_name' => $batch->original_file_name, 'sha256' => $batch->file_sha256]);

        return Storage::disk('local')->download($path, $batch->public_no . '.' . pathinfo($path, PATHINFO_EXTENSION), ['Cache-Control' => 'no-store']);
    }

    private function find(int $id): ImportBatch
    {
        return ImportBatch::query()->find($id) ?? throw new ImportException('NOT_FOUND', 'دفعة الاستيراد غير موجودة.', 404);
    }

    private function ok(string $message, mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data], $status);
    }
}
