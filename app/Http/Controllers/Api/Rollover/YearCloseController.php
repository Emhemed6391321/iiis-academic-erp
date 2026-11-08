<?php

namespace App\Http\Controllers\Api\Rollover;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Results\YearClosingEvent;
use App\Services\Rollover\YearCloseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * contracts/results-api.md: POST /rollover/years/{id}/close | reopen (year.close), GET /rollover/years/{id}/status. Closing a year
 * spans every branch, so it is HQ only (a branch user holding the permission by mistake is refused). The lifecycle write is
 * 003's AcademicYearLifecycleService, reached through YearCloseService.
 */
class YearCloseController extends Controller
{
    public function __construct(private readonly YearCloseService $years) {}

    public function status(Request $request, int $id): JsonResponse
    {
        $this->assertCentral($request);
        $year = AcademicYear::findOrFail($id);
        $status = $this->years->status($year);

        return $this->ok('', [
            'academic_year_id' => (int) $year->id, 'name' => $year->name, 'lifecycle' => $year->lifecycle, 'closed' => $status['closed'],
            'last_event' => $status['last_event'] === null ? null : $this->eventPayload($status['last_event']),
            'unfinished_branches' => Branch::query()->whereIn('id', $status['unfinished_branch_ids'])->orderBy('id')->get(['id', 'name'])->map(fn ($b) => ['id' => (int) $b->id, 'name' => $b->name])->all(),
        ]);
    }

    public function close(Request $request, int $id): JsonResponse
    {
        $this->assertCentral($request);
        $data = $request->validate([
            'basis' => ['required', Rule::in(YearClosingEvent::BASES)],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'exception_branch_ids' => ['nullable', 'array'], 'exception_branch_ids.*' => ['integer', 'exists:branches,id'],
        ], ['reason.required' => 'سبب الإغلاق مطلوب.', 'reason.min' => 'سبب الإغلاق 5 أحرف على الأقل.', 'basis.in' => 'أساس الإغلاق غير صالح.', 'basis.required' => 'أساس الإغلاق مطلوب.']);

        $event = $this->years->close($request->user(), AcademicYear::findOrFail($id), $data['basis'], $data['reason'], $data['exception_branch_ids'] ?? []);

        return $this->ok('أُغلق العام الدراسي بقرار مرقم؛ جُمّدت قواعده ولم يُحذف شيء.', $this->eventPayload($event), 201);
    }

    public function reopen(Request $request, int $id): JsonResponse
    {
        $this->assertCentral($request);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']], ['reason.required' => 'سبب إعادة الفتح مطلوب.', 'reason.min' => 'سبب إعادة الفتح 5 أحرف على الأقل.']);

        $event = $this->years->reopen($request->user(), AcademicYear::findOrFail($id), $data['reason']);

        return $this->ok('أُعيد فتح العام الدراسي بقرار مرقم وسُجّل ذلك في سجل الإغلاق.', $this->eventPayload($event), 201);
    }

    private function assertCentral(Request $request): void
    {
        abort_unless($request->user()->hasGlobalAccessScope(), 403, 'إغلاق العام الدراسي من اختصاص الإدارة العامة.');
    }

    /** @return array<string, mixed> */
    private function eventPayload(YearClosingEvent $e): array
    {
        return [
            'id' => (int) $e->id, 'academic_year_id' => (int) $e->academic_year_id, 'action' => $e->action,
            'action_label' => $e->action === YearClosingEvent::ACTION_CLOSE ? 'إغلاق' : 'إعادة فتح',
            'basis' => $e->basis, 'administrative_decision_id' => $e->administrative_decision_id, 'actor_id' => (int) $e->actor_id,
            'reason' => $e->reason, 'created_at' => $e->created_at?->toIso8601String(),
        ];
    }

    private function ok(string $message, mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data], $status);
    }
}
