<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdministrativeRequest;
use App\Models\AdministrativeRequestFile;
use App\Models\Student;
use App\Services\AdministrativeRequestService;
use App\Services\Registration\CoreDataGuard;
use App\Services\Registration\RegistrationRequirementsRepository;
use App\Services\SecureFileVaultService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * US7 / T079: the branch path for core-data changes of an approved student (FR-039, FR-040).
 * POST files a CORE_DATA_CHANGE request (old/new values, reason, proofs); nothing is applied before HQ approves it.
 */
class CoreDataChangeController extends Controller
{
    private const MAX_PROOFS = 5;
    private const IDENTITY_FIELDS = ['national_id', 'administrative_number', 'passport_number'];

    public function __construct(
        private readonly CoreDataGuard $guard,
        private readonly RegistrationRequirementsRepository $requirements,
        private readonly AdministrativeRequestService $requests,
        private readonly SecureFileVaultService $vault,
    ) {
    }

    /** POST /students/{student}/core-change-requests */
    public function store(Request $request, Student $student): JsonResponse
    {
        $user = Auth::user();
        if (! $user || ! $user->hasPermission('students.approve_branch')) {
            return response()->json([
                'success' => false,
                'code' => 'APPROVAL_NOT_ALLOWED',
                'message' => 'لا تملك صلاحية رفع طلب تعديل البيانات الأساسية (students.approve_branch).',
            ], 403);
        }

        if (! $this->guard->isApproved($student)) {
            return $this->refuse('NOT_APPROVED', 'الطالب غير معتمد بعد؛ تُعدَّل بياناته مباشرة دون طلب.', 422);
        }

        $reason = trim((string) $request->input('reason', ''));
        if (mb_strlen($reason) < 10) {
            return response()->json(['success' => false, 'code' => 'REASON_REQUIRED', 'message' => 'سبب التعديل إلزامي (10 أحرف على الأقل).', 'errors' => ['reason' => ['سبب التعديل إلزامي (10 أحرف على الأقل).']]], 422);
        }

        $changes = $request->input('changes');
        if (! is_array($changes) || $changes === []) {
            return $this->refuse('NO_CHANGES', 'حدّد الحقول الأساسية المراد تعديلها وقيمها الجديدة.', 422);
        }

        $notCore = array_values(array_diff(array_keys($changes), $this->requirements->coreFields()));
        if ($notCore !== []) {
            return response()->json(['success' => false, 'code' => 'NOT_CORE_FIELD', 'fields' => $notCore, 'message' => 'هذه الحقول ليست أساسية ويمكن تعديلها مباشرة: ' . implode('، ', $notCore)], 422);
        }

        $validator = Validator::make($changes, array_intersect_key($this->valueRules(), $changes));
        if ($validator->fails()) {
            return response()->json(['success' => false, 'code' => 'INVALID_VALUE', 'message' => 'قيمة غير صالحة في أحد الحقول.', 'errors' => $validator->errors()->toArray()], 422);
        }

        $pending = AdministrativeRequest::withoutGlobalScopes()
            ->where('student_id', $student->id)
            ->where('request_type', AdministrativeRequest::TYPE_CORE_DATA_CHANGE)
            ->where('status', AdministrativeRequest::STATUS_PENDING)
            ->exists();
        if ($pending) {
            return $this->refuse('PENDING_REQUEST_EXISTS', 'يوجد طلب تعديل بيانات معلّق لهذا الطالب؛ انتظر قراره.', 409);
        }

        $diff = [];
        foreach ($changes as $field => $value) {
            if (CoreDataGuard::normalise($field, $value) === CoreDataGuard::normalise($field, $student->getAttribute($field))) {
                continue;
            }
            $diff[$field] = ['old' => CoreDataGuard::display($field, $student->getAttribute($field)), 'new' => CoreDataGuard::display($field, $value)];
        }
        if ($diff === []) {
            return $this->refuse('NO_EFFECTIVE_CHANGE', 'القيم المدخلة مطابقة للبيانات المحفوظة؛ لا يوجد تعديل يُرفع.', 422);
        }

        foreach (self::IDENTITY_FIELDS as $field) {
            if (isset($diff[$field]) && filled($diff[$field]['new'])
                && Student::withoutGlobalScopes()->where('id', '!=', $student->id)->where($field, $diff[$field]['new'])->exists()) {
                return $this->refuse('DUPLICATE_IDENTITY', 'الهوية المدخلة مسجّلة لطالب آخر؛ لا يُرفع طلب تعديل بها.', 409);
            }
        }

        $proofs = (array) $request->file('proof', []);
        if (count($proofs) > self::MAX_PROOFS) {
            return $this->refuse('TOO_MANY_PROOFS', 'الحد الأقصى لمرفقات الإثبات ' . self::MAX_PROOFS . ' ملفات.', 422);
        }

        return $this->submit($request, $student, $user, $diff, $reason, $proofs);
    }

    /** GET /students/{student}/core-change-requests (branch-scoped through the student and the request scope). */
    public function index(Student $student): JsonResponse
    {
        $rows = AdministrativeRequest::query()
            ->where('student_id', $student->id)
            ->where('request_type', AdministrativeRequest::TYPE_CORE_DATA_CHANGE)
            ->latest('id')
            ->get()
            ->map(fn (AdministrativeRequest $r) => [
                'id' => $r->id,
                'request_no' => $r->request_no,
                'status' => $r->status,
                'changes' => $r->payload['changes'] ?? [],
                'reason' => $r->payload['reason'] ?? $r->justification,
                'decision_notes' => $r->decision_notes,
                'created_at' => optional($r->created_at)->toDateTimeString(),
                'decided_at' => optional($r->decided_at)->toDateTimeString(),
            ])
            ->values();

        return response()->json(['success' => true, 'requests' => $rows]);
    }

    /**
     * Stores the proofs in the vault BEFORE the transaction; the request and its file rows commit together. A failure
     * removes the stored proofs again (no orphan files).
     */
    private function submit(Request $request, Student $student, $user, array $diff, string $reason, array $proofs): JsonResponse
    {
        $stored = [];
        foreach ($proofs as $file) {
            $result = $this->vault->storeSecure($file, 'admin_requests', (int) $student->branch_id);
            if (! ($result['success'] ?? false)) {
                $this->vault->discard(array_column($stored, 'path'));

                return $this->refuse('FILE_REJECTED', (string) ($result['error'] ?? 'تعذر حفظ مرفق الإثبات.'), 422);
            }
            $stored[] = [
                'path' => $result['path'], 'mime' => $result['mime'], 'hash' => $result['hash'],
                'size' => (int) $file->getSize(), 'name' => mb_substr($file->getClientOriginalName(), 0, 255),
            ];
        }

        try {
            $created = DB::transaction(function () use ($student, $user, $diff, $reason, $stored) {
                $req = $this->requests->submit([
                    'request_type' => AdministrativeRequest::TYPE_CORE_DATA_CHANGE,
                    'subject_name' => (string) $student->full_name,
                    'national_id' => $student->national_id,
                    'passport_number' => $student->passport_number,
                    'administrative_number' => $student->administrative_number,
                    'justification' => $reason,
                    'student_id' => $student->id,
                    'payload' => ['changes' => $diff, 'reason' => $reason, 'proof_file_ids' => []],
                ], (int) $student->branch_id, $user);

                $ids = [];
                foreach ($stored as $f) {
                    $ids[] = AdministrativeRequestFile::create([
                        'request_id' => $req->id, 'slot' => 'PROOF', 'original_name' => $f['name'], 'vault_path' => $f['path'],
                        'mime_type' => $f['mime'], 'file_size' => $f['size'], 'file_hash' => $f['hash'], 'uploaded_by' => $user->id,
                    ])->id;
                }
                if ($ids !== []) {
                    $payload = (array) $req->payload;
                    $payload['proof_file_ids'] = $ids;
                    AdministrativeRequest::withoutGlobalScopes()->whereKey($req->id)
                        ->update(['payload' => json_encode($payload, JSON_UNESCAPED_UNICODE)]);
                }

                return $req->fresh();
            });
        } catch (\Throwable $e) {
            $this->vault->discard(array_column($stored, 'path'));
            throw $e;
        }

        return response()->json([
            'success' => true,
            'message' => 'رُفع طلب تعديل البيانات (' . $created->request_no . ') إلى الإدارة العامة. لم يُطبَّق أي تعديل قبل الاعتماد.',
            'request' => [
                'id' => $created->id,
                'request_no' => $created->request_no,
                'request_type' => $created->request_type,
                'status' => $created->status,
                'changes' => $diff,
            ],
        ], 201);
    }

    private function refuse(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['success' => false, 'code' => $code, 'message' => $message], $status);
    }

    /** Validation of the NEW value of each core field (the same formats the registration form enforces). */
    private function valueRules(): array
    {
        return [
            'first_name' => 'required|string|max:50',
            'father_name' => 'required|string|max:50',
            'grandfather_name' => 'required|string|max:50',
            'family_name' => 'required|string|max:50',
            'mother_name' => 'required|string|max:100',
            'birth_date' => 'required|date|before_or_equal:today|after:1900-01-01',
            'birth_place' => 'required|string|max:100',
            'gender' => 'required|in:MALE,FEMALE',
            'nationality' => 'required|string|max:100',
            'nationality_category' => 'required|in:LIBYAN,LIBYAN_NO_NATIONAL_ID,OTHER',
            'national_id' => 'nullable|string|max:20',
            'administrative_number' => 'nullable|string|max:50',
            'passport_number' => 'nullable|string|max:50',
            'department_id' => 'required|exists:departments,id',
            'current_study_year_id' => 'required|exists:study_years,id',
            'study_type' => 'required|in:REGULAR,INTISAB',
            'health_status' => 'nullable|string|max:50',
            'has_disability' => 'nullable|boolean',
            'disability_type' => 'nullable|string|max:100',
        ];
    }
}
