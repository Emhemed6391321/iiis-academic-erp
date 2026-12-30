<?php

namespace App\Http\Controllers\Api\Academic;

use App\Exceptions\Academic\AcademicYearException;
use App\Exceptions\AuditWriteFailedException;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\OperationalWindow;
use App\Models\OperationalWindowException;
use App\Services\Academic\AssessmentPeriodService;
use App\Services\Academic\PeriodAvailabilityService;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * contracts/api.md "الفترات العشر". Envelope {success, status, message, data?, errors?, code?}. Writes go through
 * AssessmentPeriodService; the extension routes also accept windows.grant_exception (route middleware). Branch users
 * only ever see their own branch's extensions (BelongsToBranch on the extension model).
 */
class AssessmentPeriodController extends Controller
{
    public function __construct(
        private readonly AssessmentPeriodService $periods,
        private readonly PeriodAvailabilityService $availability,
    ) {}

    public function index(Request $request, int $id): JsonResponse
    {
        $year = AcademicYear::findOrFail($id);
        $branchId = $this->branchFilter($request);

        $rows = [];
        foreach (OperationalWindow::PERIOD_KEYS as $index => $key) {
            $window = OperationalWindow::forPeriod($year->id, $key);
            $row = $window === null ? $this->placeholder($key, $index) : $this->present($window, $key);
            if ($branchId !== null) {
                $row['open_for_branch'] = $this->availability->check($key, $branchId, $year->id)['open'];
            }
            $rows[] = $row;
        }

        return $this->ok('', $rows);
    }

    public function update(Request $request, int $id, string $periodKey): JsonResponse
    {
        if (! in_array($periodKey, OperationalWindow::PERIOD_KEYS, true)) {
            return $this->fail('مفتاح الفترة غير معروف.', 404, 'PERIOD_UNKNOWN');
        }
        $year = AcademicYear::findOrFail($id);
        $validator = Validator::make($request->all(), [
            'start_at' => 'sometimes|date',
            'end_at' => 'sometimes|date',
            'is_active' => 'sometimes|boolean',
            'level_scope' => ['sometimes', Rule::in(OperationalWindow::LEVEL_SCOPES)],
            'title' => 'sometimes|string|max:150',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }

        return $this->guarded(function () use ($request, $year, $periodKey): JsonResponse {
            $window = $this->periods->update($year, $periodKey, $request->only(['start_at', 'end_at', 'is_active', 'level_scope', 'title']));

            $warnings = $request->has('start_at') ? $this->periods->boundsWarnings($year, $window) : [];

            return $this->ok('تم حفظ الفترة.', $this->present($window, $periodKey) + ['warnings' => $warnings]);
        });
    }

    public function copy(Request $request, int $id): JsonResponse
    {
        $target = AcademicYear::findOrFail($id);
        $validator = Validator::make($request->all(), [
            'source_year_id' => 'required|integer|exists:academic_years,id',
            'shift_years' => 'required|integer|min:-10|max:10',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }

        return $this->guarded(function () use ($request, $target): JsonResponse {
            $count = $this->periods->copyFromYear($target, AcademicYear::findOrFail((int) $request->input('source_year_id')), (int) $request->input('shift_years'));

            return $this->ok("تم نسخ تواريخ {$count} فترة. لم تُفعَّل أي فترة بالنسخ.", ['copied' => $count]);
        });
    }

    public function extend(Request $request, int $windowId): JsonResponse
    {
        $window = OperationalWindow::findOrFail($windowId);
        $validator = Validator::make($request->all(), [
            'branch_id' => 'required|integer|exists:branches,id',
            'extended_until' => 'required|date',
            'reason' => 'required|string|min:5|max:500',
        ], ['reason.required' => 'يجب إدخال سبب التمديد لتوثيقه في سجل التدقيق.']);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }

        // FR-076: a branch-scoped user may only act on their own branch, even if the permission was granted to a branch role.
        $user = $request->user();
        if ($user && ! $user->hasGlobalAccessScope() && (int) $request->input('branch_id') !== (int) $user->branch_id) {
            return $this->fail('لا يمكن تمديد الفترة لفرع غير فرعك.', 403);
        }

        return $this->guarded(function () use ($request, $window): JsonResponse {
            $extension = $this->periods->extend($window, (int) $request->input('branch_id'), (string) $request->input('extended_until'), (string) $request->input('reason'));

            return $this->ok('تم تمديد الفترة للفرع.', $this->presentExtension($extension), 201);
        });
    }

    public function revoke(Request $request, int $id): JsonResponse
    {
        $extension = OperationalWindowException::findOrFail($id); // BelongsToBranch scope: 404 for another branch's extension
        $validator = Validator::make($request->all(), ['reason' => 'required|string|min:5|max:500'], ['reason.required' => 'يجب إدخال سبب سحب التمديد لتوثيقه في سجل التدقيق.']);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }

        return $this->guarded(function () use ($request, $extension): JsonResponse {
            $this->periods->revokeExtension($extension, (string) $request->input('reason'));

            return $this->ok('تم سحب التمديد.');
        });
    }

    public function availability(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'period_key' => ['required', Rule::in(OperationalWindow::PERIOD_KEYS)],
            'academic_year_id' => 'sometimes|integer|exists:academic_years,id',
            'branch_id' => 'sometimes|nullable|integer|exists:branches,id',
            'level' => 'sometimes|nullable|integer|min:1',
            'at' => 'sometimes|nullable|date',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422);
        }

        $yearId = $request->filled('academic_year_id')
            ? (int) $request->input('academic_year_id')
            : (int) AcademicYear::where('is_current', true)->value('id');
        $branchId = $this->branchFilter($request) ?? 0;

        $result = $this->availability->check(
            (string) $request->input('period_key'),
            $branchId,
            $yearId,
            $request->filled('level') ? (int) $request->input('level') : null,
            $request->filled('at') ? \App\Support\InstituteClock::parse((string) $request->input('at')) : null,
        );

        return $this->ok('', $result);
    }

    /** A branch user is always pinned to their own branch; HQ may pass any branch_id. */
    private function branchFilter(Request $request): ?int
    {
        $user = $request->user();
        if ($user && ! $user->hasGlobalAccessScope()) {
            return $user->branch_id !== null ? (int) $user->branch_id : null;
        }

        return $request->filled('branch_id') ? (int) $request->input('branch_id') : null;
    }

    /** @return array<string, mixed> */
    private function present(OperationalWindow $window, string $periodKey): array
    {
        return [
            'id' => $window->id,
            'period_key' => $periodKey,
            'title' => $window->title,
            'start_at' => $window->start_at?->toIso8601String(),
            'end_at' => $window->end_at?->toIso8601String(),
            'is_active' => (bool) $window->is_active,
            'level_scope' => $window->level_scope,
            'sort_order' => $window->sort_order,
            'extensions' => $window->exceptions()->orderBy('id')->get()->map(fn (OperationalWindowException $e) => $this->presentExtension($e))->all(),
        ];
    }

    /** @return array<string, mixed> a period that has no row yet (the year was never provisioned) */
    private function placeholder(string $key, int $index): array
    {
        return [
            'id' => null, 'period_key' => $key, 'title' => null, 'start_at' => null, 'end_at' => null, 'is_active' => false,
            'level_scope' => OperationalWindow::DEFAULT_LEVEL_SCOPE[$key], 'sort_order' => $index + 1, 'extensions' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function presentExtension(OperationalWindowException $extension): array
    {
        return [
            'id' => $extension->id,
            'window_id' => $extension->window_id,
            'branch_id' => (int) $extension->branch_id,
            'extended_until' => Carbon::parse($extension->extended_until)->toIso8601String(),
            'reason' => $extension->reason,
            'granted_by' => $extension->granted_by,
        ];
    }

    private function guarded(Closure $action): JsonResponse
    {
        try {
            return $action();
        } catch (AcademicYearException $e) {
            return $this->fail($e->getMessage(), 422, $e->codeName);
        } catch (AuditWriteFailedException) {
            return $this->fail('تعذّر توثيق العملية في سجل التدقيق؛ لم يُحفظ أي تغيير.', 500, 'AUDIT_FAILED');
        }
    }

    /** @param mixed $data */
    private function ok(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(array_filter(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data], fn ($v, $k) => $k !== 'data' ? true : $v !== null, ARRAY_FILTER_USE_BOTH), $status);
    }

    private function fail(string $message, int $status, ?string $code = null): JsonResponse
    {
        return response()->json(array_filter(['success' => false, 'status' => 'error', 'message' => $message, 'code' => $code], fn ($v) => $v !== null), $status);
    }
}
