<?php

namespace App\Http\Controllers\Api\Academic;

use App\Exceptions\AuditWriteFailedException;
use App\Exceptions\Academic\AcademicYearException;
use App\Exceptions\DeletionBlockedException;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Services\Academic\AcademicYearLifecycleService;
use App\Services\StudyYearDeletionService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** contracts/api.md "الأعوام الدراسية": envelope {status, message, data}; every write goes through the lifecycle service. */
class AcademicYearController extends Controller
{
    public function __construct(private readonly AcademicYearLifecycleService $years) {}

    public function index(Request $request): JsonResponse
    {
        $query = AcademicYear::query()->orderByDesc('id');
        if (! $request->boolean('include_historical')) {
            $query->selectable();
        }

        return response()->json(['status' => 'success', 'data' => $query->get()->map(fn (AcademicYear $y) => $this->present($y))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $request->user()?->hasGlobalAccessScope()) {
            return $this->error('هذا الإجراء للإدارة المركزية فقط.', 403);
        }
        $validator = Validator::make($request->all(), [
            'code' => 'required|string|max:20|unique:academic_years,code',
            'name' => 'required|string|max:100',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after:start_date',
            'label_gregorian' => 'nullable|string|max:9',
            'label_hijri' => 'nullable|string|max:9',
            'notes' => 'nullable|string|max:500',
        ]);
        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        return $this->guarded(function () use ($request): JsonResponse {
            $year = $this->years->create($request->only(['code', 'name', 'start_date', 'end_date', 'label_gregorian', 'label_hijri', 'notes']));

            return response()->json(['status' => 'success', 'message' => "تم إنشاء العام «{$year->name}» كمسودة.", 'data' => $this->present($year)], 201);
        });
    }

    /** Client decision 2026-11-10: the years are managed from this screen, including code, name, dates and notes. A closed year is not edited. */
    public function update(Request $request, int $id): JsonResponse
    {
        if (! $request->user()?->hasGlobalAccessScope()) {
            return $this->error('هذا الإجراء للإدارة المركزية فقط.', 403);
        }
        $year = AcademicYear::findOrFail($id);
        $validator = Validator::make($request->all(), [
            'code' => 'required|string|max:20|unique:academic_years,code,' . $year->id,
            'name' => 'required|string|max:100',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after:start_date',
            'notes' => 'nullable|string|max:500',
            'reason' => 'required|string|min:5|max:500',
        ], [
            'code.required' => 'رمز العام مطلوب.',
            'code.unique' => 'هذا الرمز مستخدم لعام آخر.',
            'name.required' => 'اسم العام مطلوب.',
            'start_date.required' => 'تاريخ البداية مطلوب.',
            'end_date.required' => 'تاريخ النهاية مطلوب.',
            'end_date.after' => 'تاريخ النهاية يجب أن يكون بعد تاريخ البداية.',
            'reason.required' => 'يجب إدخال سبب التعديل لتوثيقه في سجل التدقيق.',
            'reason.min' => 'سبب التعديل يجب ألا يقل عن 5 أحرف.',
        ]);
        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }
        if ($year->is_locked) {
            return $this->error("لا يمكن تعديل العام «{$year->name}» لأنه مغلق.", 422, 'YEAR_CLOSED');
        }

        return $this->guarded(function () use ($request, $year): JsonResponse {
            $updated = $this->years->updateDetails($year, $request->only(['code', 'name', 'start_date', 'end_date', 'notes']), (string) $request->input('reason'));

            return response()->json(['status' => 'success', 'message' => "تم تحديث بيانات العام «{$updated->name}».", 'data' => $this->present($updated)]);
        });
    }

    public function labels(Request $request, int $id): JsonResponse
    {
        if (! $request->user()?->hasGlobalAccessScope()) {
            return $this->error('هذا الإجراء للإدارة المركزية فقط.', 403);
        }
        $validator = Validator::make($request->all(), [
            'label_gregorian' => 'sometimes|nullable|string|max:9',
            'label_hijri' => 'sometimes|nullable|string|max:9',
            'label_hijri_is_proposed' => 'sometimes|boolean',
            'reason' => 'required|string|min:5|max:500',
        ], ['reason.required' => 'يجب إدخال سبب التعديل لتوثيقه في سجل التدقيق.']);
        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        return $this->guarded(function () use ($request, $id): JsonResponse {
            $year = $this->years->relabel(AcademicYear::findOrFail($id), $request->only(['label_gregorian', 'label_hijri', 'label_hijri_is_proposed']), (string) $request->input('reason'));

            return response()->json(['status' => 'success', 'message' => 'تم تحديث تسميات العام.', 'data' => $this->present($year)]);
        });
    }

    public function activate(Request $request, int $id): JsonResponse
    {
        if (! $request->user()?->hasGlobalAccessScope()) {
            return $this->error('هذا الإجراء للإدارة المركزية فقط.', 403);
        }
        $validator = Validator::make($request->all(), ['confirm' => 'required|accepted'], ['confirm.accepted' => 'يجب تأكيد التفعيل؛ سيُقفل العام النشط الحالي.']);
        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        return $this->guarded(function () use ($id): JsonResponse {
            $result = $this->years->activate(AcademicYear::findOrFail($id));

            return response()->json([
                'status' => $result['already_active'] ? 'warning' : 'success',
                'message' => $result['already_active'] ? 'العام المحدد نشط بالفعل.' : "تم تفعيل العام «{$result['active']->name}» بنجاح.",
                'data' => [
                    'active' => $this->present($result['active']),
                    'closed' => $result['closed'] ? $this->present($result['closed']) : null,
                ],
            ]);
        });
    }

    public function close(Request $request, int $id): JsonResponse
    {
        if (! $request->user()?->hasGlobalAccessScope()) {
            return $this->error('هذا الإجراء للإدارة المركزية فقط.', 403);
        }
        $validator = Validator::make($request->all(), ['reason' => 'required|string|min:10|max:500'], [
            'reason.required' => 'يجب إدخال سبب الإغلاق لتوثيقه في سجل التدقيق.',
            'reason.min' => 'يجب أن يكون سبب الإغلاق وصفاً كافياً (10 أحرف على الأقل).',
        ]);
        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        return $this->guarded(function () use ($request, $id): JsonResponse {
            $year = $this->years->close(AcademicYear::findOrFail($id), (string) $request->input('reason'));

            return response()->json(['status' => 'success', 'message' => "تم إغلاق العام «{$year->name}».", 'data' => $this->present($year)]);
        });
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        if (! $request->user()?->hasGlobalAccessScope()) {
            return $this->error('هذا الإجراء للإدارة المركزية فقط.', 403);
        }
        $year = AcademicYear::findOrFail($id);
        try {
            app(StudyYearDeletionService::class)->safeDelete($year, $request->user()?->id, $request->ip());
        } catch (DeletionBlockedException $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage(), 'blockers' => $e->result->blockers], 409);
        }

        return response()->json(['status' => 'success', 'message' => 'تم حذف العام الدراسي.']);
    }

    /** @return array<string, mixed> */
    private function present(AcademicYear $y): array
    {
        return [
            'id' => $y->id,
            'code' => $y->code,
            'name' => $y->name,
            'start_date' => optional($y->start_date)->toDateString(),
            'end_date' => optional($y->end_date)->toDateString(),
            'notes' => $y->notes,
            'lifecycle' => $y->lifecycle,
            'label_gregorian' => $y->label_gregorian,
            'label_hijri' => $y->label_hijri,
            'label_hijri_is_proposed' => (bool) $y->label_hijri_is_proposed,
            'is_historical' => (bool) $y->is_historical,
            'is_current' => (bool) $y->is_current,
            'is_locked' => (bool) $y->is_locked,
            'status' => $y->status,
        ];
    }

    private function guarded(Closure $action): JsonResponse
    {
        try {
            return $action();
        } catch (AcademicYearException $e) {
            return $this->error($e->getMessage(), 422, $e->codeName);
        } catch (AuditWriteFailedException) {
            return response()->json(['status' => 'error', 'code' => 'AUDIT_FAILED', 'message' => 'تعذّر توثيق العملية في سجل التدقيق؛ لم يُحفظ أي تغيير.'], 500);
        }
    }

    private function error(string $message, int $status, ?string $code = null): JsonResponse
    {
        return response()->json(array_filter(['status' => 'error', 'message' => $message, 'code' => $code], fn ($v) => $v !== null), $status);
    }
}
