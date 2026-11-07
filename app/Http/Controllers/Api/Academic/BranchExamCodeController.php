<?php

namespace App\Http\Controllers\Api\Academic;

use App\Exceptions\Academic\AcademicYearException;
use App\Exceptions\AuditWriteFailedException;
use App\Http\Controllers\Controller;
use App\Services\Academic\BranchExamCodeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** contracts/api.md "رموز الفروع": read = branches.view|branch_exam_codes.manage, write = branch_exam_codes.manage. */
class BranchExamCodeController extends Controller
{
    public function __construct(private readonly BranchExamCodeService $codes) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $scoped = $user !== null && ! $user->hasGlobalAccessScope() && $user->branch_id;

        return response()->json(['status' => 'success', 'data' => $this->codes->report($scoped ? (int) $user->branch_id : null)]);
    }

    public function update(Request $request, int $branchId): JsonResponse
    {
        // FR-076: a branch-scoped user may only act on their own branch, even if the permission was granted to a branch role.
        $user = $request->user();
        if ($user !== null && ! $user->hasGlobalAccessScope() && (int) $user->branch_id !== $branchId) {
            return response()->json(['status' => 'error', 'message' => 'لا يمكن تعديل رمز فرع غير فرعك.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'exam_center_code' => 'present|nullable|integer|between:' . BranchExamCodeService::MIN . ',' . BranchExamCodeService::MAX,
            'reason' => 'nullable|string|max:500',
        ], [
            'exam_center_code.present' => 'يجب إرسال رمز الامتحان (أو null لتفريغه).',
            'exam_center_code.integer' => 'رمز الامتحان يجب أن يكون رقماً صحيحاً.',
            'exam_center_code.between' => 'رمز الامتحان يجب أن يكون بين ' . BranchExamCodeService::MIN . ' و' . BranchExamCodeService::MAX . '.',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => 'error', 'message' => $validator->errors()->first()], 422);
        }

        try {
            $value = $request->input('exam_center_code');
            $code = $this->codes->assign($branchId, $value === null ? null : (int) $value, $request->user()?->id, $request->input('reason'));
        } catch (AcademicYearException $e) {
            return response()->json(['status' => 'error', 'code' => $e->codeName, 'message' => $e->getMessage()], 422);
        } catch (AuditWriteFailedException) {
            return response()->json(['status' => 'error', 'code' => 'AUDIT_FAILED', 'message' => 'تعذّر توثيق العملية في سجل التدقيق؛ لم يُحفظ أي تغيير.'], 500);
        }

        return response()->json(['status' => 'success', 'message' => 'تم تحديث الرمز الامتحاني للفرع.', 'data' => ['branch_id' => $branchId, 'exam_center_code' => $code]]);
    }
}
