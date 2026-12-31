<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateIssuedDocumentJob;
use App\Models\DocumentBatch;
use App\Models\DocumentType;
use App\Models\IssuedDocument;
use App\Models\StudentEnrollment;
use App\Services\Documents\Exceptions\DocumentActionRefused;
use App\Services\Documents\DocumentIssuanceService;
use App\Services\Documents\Exceptions\IssuanceBlocked;
use App\Services\Documents\IssueRequest;
use App\Services\Documents\StudentSectionGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Official documents API (feature 006, contracts/http-api.md). The module is closed (423) until `official_documents` is opened.
 * Phase 2 delivers the skeleton: `types` and `issue` work end to end; the other actions answer 501 until their user-story phase.
 * There is deliberately no PUT / PATCH / DELETE route: archived documents and snapshots are never edited or removed.
 */
class OfficialDocumentController extends Controller
{
    public function __construct(private readonly DocumentIssuanceService $issuance) {}

    /** The document types the current user may issue. */
    public function types(Request $request): JsonResponse
    {
        $user = $request->user();
        $types = DocumentType::query()->where('is_active', true)->orderBy('id')->get()
            ->filter(fn (DocumentType $t) => $user->hasPermission($t->issuePermission()) && ! in_array($t->code, ['SEAT_NUMBERS_LIST', 'MARK_SHEET'], true))
            ->map(fn (DocumentType $t) => [
                'code' => $t->code, 'name' => $t->name_ar, 'scope' => $t->scope, 'serial_prefix' => $t->serial_prefix,
                'requires_results_approval' => $t->requires_results_approval, 'requires_central_approval' => $t->requires_central_approval,
            ])->values();

        return response()->json(['success' => true, 'data' => $types]);
    }

    /**
     * What stops each issuable document type before any student is picked: no published template for the current year,
     * or a required signature slot without a title or name. A branch user sees their own branch; a central user may pick one.
     */
    public function readiness(Request $request): JsonResponse
    {
        $user = $request->user();
        $branchId = $user->hasGlobalAccessScope()
            ? ($request->filled('branch_id') ? (int) $request->input('branch_id') : null)
            : ($user->branch_id ? (int) $user->branch_id : null);
        $yearId = \App\Models\AcademicYear::current()?->id;

        $out = [];
        $types = DocumentType::query()->where('is_active', true)->orderBy('id')->get()
            ->filter(fn (DocumentType $t) => $user->hasPermission($t->issuePermission()) && ! in_array($t->code, ['SEAT_NUMBERS_LIST', 'MARK_SHEET'], true));
        foreach ($types as $type) {
            $problems = [];
            $template = $type->publishedTemplate($yearId ? (int) $yearId : null);
            if ($template === null) {
                $problems[] = ['slot' => null, 'label' => 'القالب', 'problem' => 'لا يوجد قالب منشور'];
            } else {
                $directory = \App\Services\AdminSettingsService::getSignatoriesFor($type->signatory_document_code, $branchId);
                foreach ((array) ($template->config['signature_slots'] ?? []) as $slot) {
                    $key = (string) ($slot['slot_key'] ?? '');
                    $row = $directory[$key] ?? null;
                    if (($missing = \App\Services\Documents\IssuanceGate::describeSlotProblem((string) $type->signatory_document_code, $slot, $row)) !== null) {
                        $problems[] = ['slot' => $key, 'label' => $missing['label'], 'document' => $missing['document'], 'problem' => $missing['problem']];
                    }
                }
            }
            $out[] = ['code' => $type->code, 'name' => $type->name_ar, 'ready' => $problems === [], 'problems' => $problems];
        }

        return response()->json(['success' => true, 'data' => ['branch_id' => $branchId, 'types' => $out]]);
    }

    /** Validates the shared body of preflight and issue. */
    private function issueRequest(Request $request): IssueRequest
    {
        // A branch user's other-branch student fails the same exists rule as a missing id, so the response is no oracle.
        $studentExists = \Illuminate\Validation\Rule::exists('students', 'id');
        if (! $request->user()->hasGlobalAccessScope()) {
            $studentExists->where('branch_id', $request->user()->branch_id);
        }
        $data = $request->validate([
            'document_type' => 'required|string|exists:document_types,code',
            'student_id' => ['required', 'integer', $studentExists],
            'enrollment_id' => 'nullable|integer|exists:student_enrollments,id',
            'round' => 'nullable|string|in:FIRST,SECOND,SPECIAL,SUPPLEMENTARY',
            'term' => 'nullable|string|in:YEAR,S1',
            'params' => 'nullable|array',
        ]);

        $enrollmentId = isset($data['enrollment_id']) ? (int) $data['enrollment_id'] : null;
        if (! StudentSectionGate::canSeeStudent($request->user(), (int) $data['student_id'], null, $enrollmentId)) {
            abort(404); // a student outside the user's sections is a plain 404, like a foreign branch
        }

        return new IssueRequest($data['document_type'], (int) $data['student_id'], $enrollmentId, $data['round'] ?? null, $data['params'] ?? [], $data['term'] ?? 'YEAR');
    }

    public function issue(Request $request): JsonResponse
    {
        $issue = $this->issueRequest($request);

        try {
            $document = $this->issuance->issue($issue, $request->user());
        } catch (IssuanceBlocked $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'gate' => $e->errorCode, 'code' => $e->errorCode], 422);
        } catch (\RuntimeException $e) {
            if (str_starts_with($e->getMessage(), 'تعذّر إصدار رقم تسلسلي')) {
                return response()->json(['success' => false, 'code' => 'SERIAL_BUSY', 'message' => $e->getMessage()], 409);
            }
            throw $e;
        }

        return response()->json(['success' => true, 'message' => 'تم إصدار الوثيقة.', 'data' => [
            'id' => $document->id, 'serial_label' => $document->serial_label, 'status' => $document->status,
            'download_url' => url('/api/v1/documents/' . $document->id . '/file'),
        ]], 201);
    }

    /** Dry run of the gate: the reasons the document cannot be issued, with no serial consumed and nothing written. */
    public function preflight(Request $request): JsonResponse
    {
        try {
            $this->issuance->preflight($this->issueRequest($request), $request->user());
        } catch (IssuanceBlocked $e) {
            return response()->json(['success' => true, 'data' => [
                'allowed' => false,
                'reasons' => [['gate' => $e->errorCode, 'message' => $e->getMessage()]],
                'missing_signatories' => isset($e->context['slot_key']) ? [$e->context['slot_key']] : [],
            ]]);
        }

        return response()->json(['success' => true, 'data' => ['allowed' => true, 'reasons' => [], 'missing_signatories' => []]]);
    }

    /** The columns an archive viewer sees: never the file path, the file hash or the HMAC. */
    private function present(IssuedDocument $d, bool $withEvents = false): array
    {
        $row = [
            'id' => $d->id, 'serial_label' => $d->serial_label, 'document_type' => $d->type?->code, 'document_type_name' => $d->type?->name_ar,
            'status' => $d->status, 'branch_id' => $d->branch_id, 'student_id' => $d->student_id, 'student_name' => $d->student?->full_name, 'academic_number' => $d->student?->academic_number,
            'enrollment_id' => $d->enrollment_id, 'academic_year_id' => $d->academic_year_id, 'round' => $d->round, 'term' => $d->term ?? 'YEAR', 'result_label' => $d->result_label,
            'supersedes_id' => $d->supersedes_id, 'issued_by' => $d->issued_by, 'issued_at' => \App\Support\InstituteClock::show($d->issued_at, 'Y-m-d H:i:s'),
            'approved_central_at' => $d->approved_central_at?->format('Y-m-d H:i:s'), 'revoked_at' => $d->revoked_at?->format('Y-m-d H:i:s'),
            'revoke_reason' => $d->revoke_reason, 'source_changed_at' => $d->source_changed_at?->format('Y-m-d H:i:s'), 'print_count' => $d->print_count,
            'download_url' => url('/api/v1/documents/' . $d->id . '/file'),
        ];
        if ($withEvents) {
            $row['reissued_as'] = IssuedDocument::withoutGlobalScopes()->where('supersedes_id', $d->id)->value('id');
            $row['events'] = $d->events()->orderBy('id')->get(['event', 'actor_id', 'reason', 'meta', 'created_at'])->map(fn ($e) => [
                'event' => $e->event, 'actor_id' => $e->actor_id, 'reason' => $e->reason, 'meta' => $e->meta, 'created_at' => $e->created_at?->format('Y-m-d H:i:s'),
            ])->all();
        }

        return $row;
    }

    /** The branch scope turns a foreign branch's document into a plain 404. */
    private function find(int $id): IssuedDocument
    {
        $document = IssuedDocument::query()->with(['type', 'student'])->findOrFail($id);
        if (! StudentSectionGate::canSeeDocument(request()->user(), $document)) {
            abort(404);
        }

        return $document;
    }

    private function refused(DocumentActionRefused $e): JsonResponse
    {
        return response()->json(['success' => false, 'code' => $e->errorCode, 'message' => $e->getMessage()], $e->status);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->present($this->find($id), true)]);
    }

    public function index(Request $request): JsonResponse
    {
        $query = IssuedDocument::query()->with(['type', 'student'])
            ->whereNotIn('status', [IssuedDocument::STATUS_ISSUING])
            ->when($request->filled('type'), fn ($q) => $q->whereIn('document_type_id', DocumentType::where('code', $request->input('type'))->select('id')))
            ->when($request->filled('year'), fn ($q) => $q->where('academic_year_id', (int) $request->input('year')))
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', (int) $request->input('branch_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', (string) $request->input('status')))
            ->when($request->filled('serial'), fn ($q) => $q->where('serial_label', 'like', '%' . addcslashes((string) $request->input('serial'), '%_\\') . '%'))
            ->when($request->filled('student_id'), fn ($q) => $q->where('student_id', (int) $request->input('student_id')))
            ->when($request->filled('student'), function ($q) use ($request) {
                $q->whereIn('student_id', \App\Models\Student::withoutGlobalScopes()->whereNameMatches(trim((string) $request->input('student')))->select('id'));
            })
            // one search box: the serial, the student's name or the academic number
            ->when($request->filled('q'), function ($q) use ($request) {
                $term = trim((string) $request->input('q'));
                $like = '%' . addcslashes($term, '%_\\') . '%';
                $q->where(fn ($w) => $w->where('serial_label', 'like', $like)
                    ->orWhereIn('student_id', \App\Models\Student::withoutGlobalScopes()->whereNameMatches($term)->select('id'))
                    ->orWhereIn('student_id', \App\Models\Student::withoutGlobalScopes()->where('academic_number', $term)->select('id')));
            })
            ->orderByDesc('id');
        StudentSectionGate::restrictDocuments($query, $request->user());

        $page = $query->paginate(min(100, max(1, (int) $request->input('per_page', 25))));

        return response()->json([
            'success' => true,
            'data' => $page->getCollection()->map(fn (IssuedDocument $d) => $this->present($d))->values(),
            'meta' => ['total' => $page->total(), 'per_page' => $page->perPage(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ]);
    }

    /** Reprint: streams the archived file itself (same bytes, same serial) after the integrity check; audited. */
    public function file(Request $request, int $id)
    {
        $document = $this->find($id);

        try {
            $stream = $this->issuance->reprint($document, $request->user(), $request->filled('reason') ? mb_substr((string) $request->input('reason'), 0, 255) : null);
        } catch (DocumentActionRefused $e) {
            return $this->refused($e);
        }

        $ext = pathinfo((string) $document->file_path, PATHINFO_EXTENSION);
        $mime = $ext === 'pdf' ? 'application/pdf' : 'text/html; charset=UTF-8';

        return response()->stream(function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="' . $document->serial_label . '.' . $ext . '"',
            'Content-Length' => (string) $document->file_size,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function reissue(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:5|max:500']);
        $document = $this->find($id);

        try {
            $new = $this->issuance->reissue($document, trim($data['reason']), $request->user());
        } catch (DocumentActionRefused $e) {
            return $this->refused($e);
        } catch (IssuanceBlocked $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'gate' => $e->errorCode, 'code' => $e->errorCode], 422);
        } catch (\RuntimeException $e) {
            if (str_starts_with($e->getMessage(), 'تعذّر إصدار رقم تسلسلي')) {
                return response()->json(['success' => false, 'code' => 'SERIAL_BUSY', 'message' => $e->getMessage()], 409);
            }
            throw $e;
        }

        return response()->json(['success' => true, 'message' => 'أُعيد إصدار الوثيقة برقم جديد.', 'data' => [
            'id' => $new->id, 'serial_label' => $new->serial_label, 'status' => $new->status, 'supersedes_id' => $document->id,
            'download_url' => url('/api/v1/documents/' . $new->id . '/file'),
        ]], 201);
    }

    public function revoke(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500', function ($attr, $value, $fail) {
            if (mb_strlen(trim((string) $value)) < 10) {
                $fail('سبب الإلغاء يجب ألا يقل عن 10 أحرف.');
            }
        }]]);
        $document = $this->find($id);

        try {
            $d = $this->issuance->revoke($document, trim($data['reason']), $request->user());
        } catch (DocumentActionRefused $e) {
            return $this->refused($e);
        }

        return response()->json(['success' => true, 'message' => 'أُلغيت الوثيقة.', 'data' => ['id' => $d->id, 'status' => $d->status]]);
    }

    public function approveCentral(Request $request, int $id): JsonResponse
    {
        $document = $this->find($id);

        try {
            $d = $this->issuance->approveCentral($document, $request->user());
        } catch (DocumentActionRefused $e) {
            return $this->refused($e);
        }

        return response()->json(['success' => true, 'message' => 'اعتُمدت الوثيقة مركزياً.', 'data' => ['id' => $d->id, 'status' => $d->status]]);
    }

    /** VALID documents whose source results changed after issuing: candidates for reissue. */
    public function stale(Request $request): JsonResponse
    {
        $query = IssuedDocument::query()->with(['type', 'student'])->where('status', IssuedDocument::STATUS_VALID)
            ->whereNotNull('source_changed_at')->orderByDesc('source_changed_at')->orderByDesc('id');
        $page = StudentSectionGate::restrictDocuments($query, $request->user())
            ->paginate(min(200, max(1, (int) $request->input('per_page', 50))));

        return response()->json([
            'success' => true,
            'data' => $page->getCollection()->map(fn (IssuedDocument $d) => $this->present($d))->values(),
            'meta' => ['total' => $page->total(), 'per_page' => $page->perPage(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ]);
    }

    /**
     * Queues a batch (up to documents.batch_max students of one type). 202 with the batch id; the screen then calls batchRun until the
     * batch is done (the scheduled `documents:process-batch` does the same where a scheduler runs), so no queue worker is needed. The scope / results / signatory gates run per student when the batch is processed.
     */
    public function batch(Request $request): JsonResponse
    {
        $max = (int) config('documents.batch_max', 200);
        $data = $request->validate([
            'document_type' => 'required|string|exists:document_types,code',
            'student_ids' => "required|array|min:1|max:{$max}",
            'student_ids.*' => 'required|integer|distinct',
            'round' => 'nullable|string|in:FIRST,SECOND,SPECIAL,SUPPLEMENTARY',
            'term' => 'nullable|string|in:YEAR,S1',
            'params' => 'nullable|array',
        ]);
        $type = DocumentType::query()->where('code', $data['document_type'])->firstOrFail();
        if (! $request->user()->hasPermission($type->issuePermission())) {
            return response()->json(['success' => false, 'code' => 'SCOPE_FORBIDDEN', 'message' => 'لا تملك صلاحية إصدار هذا النوع من الوثائق.'], 403);
        }

        $ids = array_values(array_map('intval', $data['student_ids']));
        $batch = DocumentBatch::create([
            'document_type_id' => $type->id, 'requested_by' => $request->user()->id, 'status' => DocumentBatch::STATUS_PENDING,
            'total' => count($ids), 'done' => 0, 'results' => [], 'failures' => [],
            'request' => ['student_ids' => $ids, 'round' => $data['round'] ?? null, 'term' => $data['term'] ?? 'YEAR', 'params' => $data['params'] ?? []],
        ]);

        return response()->json(['success' => true, 'message' => 'أُضيفت الدفعة.', 'data' => ['batch_id' => $batch->id]], 202);
    }

    /**
     * Students for the batch screen: active enrollments of one year and level (the branch scope limits a branch user to the own branch;
     * a central user may narrow by branch_id). At most 500 rows are returned with the real total, so the screen can say "showing N of M".
     */
    public function batchCandidates(Request $request): JsonResponse
    {
        $data = $request->validate([
            'year' => 'required|integer|exists:academic_years,id',
            'level' => 'required|integer|exists:study_years,id',
            'branch_id' => 'nullable|integer',
        ]);
        $query = StudentEnrollment::query()->active()->with('student')
            ->where('academic_year_id', (int) $data['year'])->where('study_year_id', (int) $data['level'])
            ->when(! empty($data['branch_id']) && $request->user()->hasGlobalAccessScope(), fn ($q) => $q->where('branch_id', (int) $data['branch_id']))
            ->when($request->user()->isSectionRestricted(), fn ($q) => $q->whereIn('department_id', $request->user()->sectionIds()));
        $total = (clone $query)->count();
        $rows = $query->orderBy('id')->limit(500)->get()->filter(fn (StudentEnrollment $e) => $e->student !== null)
            ->map(fn (StudentEnrollment $e) => ['student_id' => $e->student_id, 'full_name' => $e->student->full_name, 'academic_number' => $e->student->academic_number])->values();

        return response()->json(['success' => true, 'data' => $rows, 'meta' => ['total' => $total, 'shown' => $rows->count()]]);
    }

    /** Progress of a batch: only its requester (or a super admin) sees it; anyone else gets a plain 404. */
    public function batchStatus(Request $request, int $id): JsonResponse
    {
        return $this->batchPayload($this->ownBatch($request, $id));
    }

    /**
     * Issues the next documents.batch_chunk students of a batch and answers its progress. The screen calls it until DONE, so a batch
     * completes with no scheduler and no queue worker. Same visibility as batchStatus; a batch another call is working on is left alone.
     */
    public function batchRun(Request $request, int $id): JsonResponse
    {
        $batch = $this->ownBatch($request, $id);
        if ($batch->status !== DocumentBatch::STATUS_DONE) {
            GenerateIssuedDocumentJob::dispatchSync($batch->id, max(1, (int) config('documents.batch_chunk', 5)));
            $batch->refresh();
        }

        return $this->batchPayload($batch);
    }

    private function ownBatch(Request $request, int $id): DocumentBatch
    {
        $batch = DocumentBatch::query()->findOrFail($id);
        if ((int) $batch->requested_by !== (int) $request->user()->id && ! $request->user()->isSuperAdmin()) {
            abort(404);
        }

        return $batch;
    }

    private function batchPayload(DocumentBatch $batch): JsonResponse
    {
        return response()->json(['success' => true, 'data' => [
            'id' => $batch->id, 'status' => $batch->status, 'total' => $batch->total, 'done' => $batch->done,
            'failed' => array_values((array) $batch->failures),
            'documents' => array_map(fn (array $r) => $r + ['download_url' => url('/api/v1/documents/' . $r['document_id'] . '/file')], array_values((array) $batch->results)),
            'finished_at' => $batch->finished_at?->format('Y-m-d H:i:s'),
        ]]);
    }
}
