<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RegistrationDraft;
use App\Services\Registration\RegistrationDraftService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Registration drafts (contracts section B). Branch-scoped by the model: another branch's draft is a 404.
 */
class RegistrationDraftController extends Controller
{
    public function __construct(private RegistrationDraftService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $user = Auth::user();
        $status = in_array($request->query('status'), [RegistrationDraft::STATUS_DRAFT, RegistrationDraft::STATUS_CONVERTED, RegistrationDraft::STATUS_DISCARDED], true)
            ? $request->query('status') : RegistrationDraft::STATUS_DRAFT;

        $query = RegistrationDraft::where('status', $status)->withCount('files')->orderByDesc('updated_at');
        if ($request->boolean('mine') || ! $this->seesAll($user)) {
            $query->where('created_by', $user->id);
        }

        return response()->json([
            'success' => true,
            'drafts' => $query->limit(100)->get()->map(fn (RegistrationDraft $d) => $this->summary($d))->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = Auth::user();
        $data = $request->validate([
            'payload' => 'required|array',
            'current_step' => 'required|integer|min:1|max:5',
            'branch_id' => 'nullable|integer|exists:branches,id',
        ]);

        $branchId = $user->hasGlobalAccessScope() ? ($data['branch_id'] ?? null) : $user->branch_id;
        if (! $branchId) {
            return response()->json(['success' => false, 'message' => 'يجب تحديد الفرع لحفظ المسودة.', 'errors' => ['branch_id' => ['يجب تحديد الفرع.']]], 422);
        }

        $payload = $this->service->cleanPayload($data['payload']);
        if (strlen(json_encode($payload, JSON_UNESCAPED_UNICODE)) > RegistrationDraftService::MAX_PAYLOAD_BYTES) {
            return response()->json(['success' => false, 'message' => 'بيانات المسودة أكبر من الحد المسموح.'], 422);
        }

        $identity = $this->service->identityKey($payload);
        $draft = RegistrationDraft::create([
            'branch_id' => $branchId,
            'created_by' => $user->id,
            'status' => RegistrationDraft::STATUS_DRAFT,
            'current_step' => $data['current_step'],
            'title' => $this->service->titleFor($payload),
            'payload' => $payload,
            'identity_key' => $identity,
            'last_saved_at' => now(),
        ]);

        return response()->json([
            'success' => true, 'draft' => $this->full($draft->fresh()), 'warnings' => $this->service->warningsFor($identity, $draft->id),
        ], 201);
    }

    public function show(RegistrationDraft $draft): JsonResponse
    {
        $this->authorizeDraft($draft);

        return response()->json([
            'success' => true,
            'draft' => $this->full($draft),
            'files' => $draft->files()->get()->map(fn ($f) => $this->service->filePayload($f))->values(),
        ]);
    }

    public function update(Request $request, RegistrationDraft $draft): JsonResponse
    {
        $this->authorizeDraft($draft);
        if ($draft->status !== RegistrationDraft::STATUS_DRAFT) {
            return response()->json(['success' => false, 'code' => 'DRAFT_CLOSED', 'message' => 'هذه المسودة لم تعد مفتوحة.'], 409);
        }

        $data = $request->validate([
            'payload' => 'required|array',
            'current_step' => 'required|integer|min:1|max:5',
            'updated_at' => 'required|string',
        ]);

        // Optimistic lock: a second tab (or an old copy) must not silently overwrite newer data.
        try {
            $token = Carbon::parse($data['updated_at'])->getTimestamp();
        } catch (\Throwable) {
            $token = null;
        }
        if ($token === null || $token !== $draft->updated_at->getTimestamp()) {
            return response()->json(['success' => false, 'code' => 'DRAFT_STALE', 'message' => 'تم تعديل المسودة من نافذة أخرى. حدّث الصفحة قبل المتابعة.'], 409);
        }

        $payload = $this->service->cleanPayload($data['payload']);
        if (strlen(json_encode($payload, JSON_UNESCAPED_UNICODE)) > RegistrationDraftService::MAX_PAYLOAD_BYTES) {
            return response()->json(['success' => false, 'message' => 'بيانات المسودة أكبر من الحد المسموح.'], 422);
        }

        $identity = $this->service->identityKey($payload);
        $draft->forceFill([
            'payload' => $payload,
            'current_step' => $data['current_step'],
            'title' => $this->service->titleFor($payload),
            'identity_key' => $identity,
            'last_saved_at' => now(),
        ])->save();

        return response()->json([
            'success' => true, 'draft' => $this->full($draft->fresh()), 'warnings' => $this->service->warningsFor($identity, $draft->id),
        ]);
    }

    public function uploadFile(Request $request, RegistrationDraft $draft): JsonResponse
    {
        $this->authorizeDraft($draft);
        if ($draft->status !== RegistrationDraft::STATUS_DRAFT) {
            return response()->json(['success' => false, 'code' => 'DRAFT_CLOSED', 'message' => 'هذه المسودة لم تعد مفتوحة.'], 409);
        }

        $data = $request->validate([
            'slot' => 'required|string|max:40',
            'label' => 'nullable|string|max:150',
            'file' => 'required|file',
        ]);
        if (! RegistrationDraftService::slotIsValid($data['slot'])) {
            return response()->json(['success' => false, 'message' => 'خانة المستند غير معروفة.', 'errors' => ['slot' => ['خانة المستند غير معروفة.']]], 422);
        }

        [$file, $error] = $this->service->attachFile($draft, $data['slot'], $request->file('file'), $data['label'] ?? null, Auth::user());
        if (! $file) {
            // Nothing else about the draft changes: data, step and the other files stay as they were.
            return response()->json(['success' => false, 'code' => 'FILE_REJECTED', 'message' => $error], 422);
        }

        return response()->json(['success' => true, 'file' => $this->service->filePayload($file), 'draft' => $this->full($draft->fresh())], 201);
    }

    public function deleteFile(RegistrationDraft $draft, int $fileId): JsonResponse
    {
        $this->authorizeDraft($draft);
        // The row leaves the draft; the encrypted vault file is retained (no silent loss of personal documents).
        $draft->files()->findOrFail($fileId)->delete();
        $draft->touch();

        return response()->json(['success' => true, 'message' => 'تم إزالة الملف من المسودة.']);
    }

    public function discard(RegistrationDraft $draft): JsonResponse
    {
        $this->authorizeDraft($draft);
        $draft->forceFill(['status' => RegistrationDraft::STATUS_DISCARDED])->save();

        return response()->json(['success' => true, 'message' => 'تم إلغاء المسودة (تبقى محفوظة في السجل).']);
    }

    /** The creator, a holder of students.approve_branch in the same branch, or central staff. */
    private function authorizeDraft(RegistrationDraft $draft): void
    {
        $user = Auth::user();
        if ($draft->created_by !== $user->id && ! $this->seesAll($user)) {
            abort(404);
        }
    }

    private function seesAll($user): bool
    {
        return $user->hasGlobalAccessScope() || $user->hasPermission('students.approve_branch');
    }

    private function summary(RegistrationDraft $d): array
    {
        return [
            'id' => $d->id, 'title' => $d->title, 'current_step' => (int) $d->current_step, 'updated_at' => $d->updated_at?->toIso8601String(),
            'files_count' => (int) ($d->files_count ?? $d->files()->count()), 'created_by' => $d->created_by, 'branch_id' => $d->branch_id,
        ];
    }

    private function full(RegistrationDraft $d): array
    {
        return [
            'id' => $d->id, 'status' => $d->status, 'title' => $d->title, 'current_step' => (int) $d->current_step,
            'payload' => $d->payload ?? [], 'updated_at' => $d->updated_at?->toIso8601String(), 'branch_id' => $d->branch_id,
            'student_id' => $d->student_id,
        ];
    }
}
