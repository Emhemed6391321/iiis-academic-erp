<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdministrativeRequest;
use App\Models\Student;
use App\Services\Registration\RegistrationRoutingService;
use App\Services\Registration\RegistrationSubmissionService;
use App\Services\SecureFileVaultService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * US3: the exceptional registration endpoints. The reasons are always recomputed on the server.
 */
class ExceptionalRegistrationController extends Controller
{
    /** POST /students/exceptional-registration: same fields and files as POST /students + guardian_request + justification. */
    public function store(Request $request): JsonResponse
    {
        return app(StudentController::class)->register($request, true);
    }

    /** POST /students/{student}/resubmit-exceptional: a rejected file (no number) goes back to HQ as a NEW request. */
    public function resubmit(Request $request, Student $student): JsonResponse
    {
        $user = Auth::user();

        if ($student->academic_status !== 'REJECTED_REVISION' || ! empty($student->academic_number)) {
            return response()->json(['success' => false, 'code' => 'NOT_RESUBMITTABLE', 'message' => 'لا يُعاد رفع إلا ملف مرفوض لم يصدر له رقم قيد.'], 422);
        }

        $submission = app(RegistrationSubmissionService::class);
        $justification = (string) $request->input('justification', '');
        if (! RegistrationSubmissionService::justificationOk($justification)) {
            return response()->json(['success' => false, 'code' => 'MISSING_JUSTIFICATION', 'message' => 'يجب كتابة سبب إعادة الرفع (10 أحرف على الأقل).', 'errors' => ['justification' => ['السبب إلزامي (10 أحرف على الأقل).']]], 422);
        }

        $previous = AdministrativeRequest::withoutGlobalScopes()->where('student_id', $student->id)->latest('id')->first();
        $reasons = $previous ? $previous->reasonTypes() : [];
        if ($reasons === [] || ! $previous || ! app(\App\Services\AdminRequests\RequestTypeRegistry::class)->has($reasons[0])) {
            $reasons = [$student->nationality_category === 'OTHER' ? AdministrativeRequest::TYPE_NON_LIBYAN : AdministrativeRequest::TYPE_LEGACY_REGISTRATION_REVIEW];
        }

        // Guardian request: a new upload, or the one of the previous request.
        $guardian = null;
        $fresh = false;
        if ($request->hasFile('guardian_request')) {
            $guardian = $submission->storeGuardianRequest($request, null, (int) $student->branch_id);
            if (is_string($guardian)) {
                return response()->json(['success' => false, 'code' => 'FILE_REJECTED', 'message' => $guardian, 'field' => 'guardian_request'], 422);
            }
            $fresh = true;
        } else {
            $old = $previous?->files()->where('slot', 'GUARDIAN_REQUEST')->latest('id')->first();
            if ($old) {
                $guardian = ['path' => $old->vault_path, 'mime' => $old->mime_type, 'hash' => $old->file_hash, 'size' => (int) $old->file_size, 'name' => $old->original_name];
            }
        }
        if (! $guardian) {
            return response()->json(['success' => false, 'code' => 'MISSING_GUARDIAN_REQUEST', 'message' => 'يجب رفع طلب ولي الأمر.', 'errors' => ['guardian_request' => ['طلب ولي الأمر إلزامي.']]], 422);
        }

        try {
            $created = DB::transaction(function () use ($student, $reasons, $justification, $guardian, $user) {
                $student->update(['academic_status' => 'PENDING_HQ']);

                return $submission = app(RegistrationSubmissionService::class)->createExceptionalRequest(
                    $student, $reasons, $justification, $guardian, $user, ['resubmission' => true]
                );
            });
        } catch (\Throwable $e) {
            if ($fresh) {
                app(SecureFileVaultService::class)->discard([$guardian['path']]);
            }
            throw $e;
        }

        return response()->json([
            'success' => true,
            'message' => 'أُعيد رفع الملف إلى الإدارة العامة بالطلب ' . $created->request_no . '.',
            'request' => [
                'id' => $created->id, 'request_no' => $created->request_no, 'request_type' => $created->request_type,
                'reasons' => $created->reasons, 'status' => $created->status,
            ],
        ], 201);
    }
}
