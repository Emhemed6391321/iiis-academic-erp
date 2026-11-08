<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DocumentType;
use App\Services\Documents\DocumentIssuanceService;
use App\Services\Documents\Exceptions\IssuanceBlocked;
use App\Services\Documents\IssueRequest;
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
            ->filter(fn (DocumentType $t) => $user->hasPermission($t->issuePermission()))
            ->map(fn (DocumentType $t) => [
                'code' => $t->code, 'name' => $t->name_ar, 'scope' => $t->scope, 'serial_prefix' => $t->serial_prefix,
                'requires_results_approval' => $t->requires_results_approval, 'requires_central_approval' => $t->requires_central_approval,
            ])->values();

        return response()->json(['success' => true, 'data' => $types]);
    }

    /** Validates the shared body of preflight and issue. */
    private function issueRequest(Request $request): IssueRequest
    {
        $data = $request->validate([
            'document_type' => 'required|string|exists:document_types,code',
            'student_id' => 'required|integer|exists:students,id',
            'enrollment_id' => 'nullable|integer|exists:student_enrollments,id',
            'round' => 'nullable|string|in:FIRST,SECOND,SPECIAL,SUPPLEMENTARY',
            'params' => 'nullable|array',
        ]);

        return new IssueRequest($data['document_type'], (int) $data['student_id'], isset($data['enrollment_id']) ? (int) $data['enrollment_id'] : null, $data['round'] ?? null, $data['params'] ?? []);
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

    public function show(int $id): JsonResponse
    {
        return $this->pending();
    }

    public function index(): JsonResponse
    {
        return $this->pending();
    }

    public function file(int $id): JsonResponse
    {
        return $this->pending();
    }

    public function reissue(int $id): JsonResponse
    {
        return $this->pending();
    }

    public function revoke(int $id): JsonResponse
    {
        return $this->pending();
    }

    public function approveCentral(int $id): JsonResponse
    {
        return $this->pending();
    }

    public function stale(): JsonResponse
    {
        return $this->pending();
    }

    public function batch(): JsonResponse
    {
        return $this->pending();
    }

    public function batchStatus(int $id): JsonResponse
    {
        return $this->pending();
    }

    private function pending(): JsonResponse
    {
        return response()->json(['success' => false, 'code' => 'NOT_IMPLEMENTED', 'message' => 'هذه العملية قيد التنفيذ في مرحلة لاحقة من ميزة الوثائق الرسمية.'], 501);
    }
}
