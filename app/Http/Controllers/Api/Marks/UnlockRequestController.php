<?php

namespace App\Http\Controllers\Api\Marks;

use App\Http\Controllers\Controller;
use App\Http\Requests\Marks\DecideUnlockRequest;
use App\Http\Requests\Marks\StoreUnlockRequest;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\Marks\UnlockRequest;
use App\Services\Marks\UnlockInboxBuilder;
use App\Services\Marks\UnlockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * contracts/marks-api.md "unlock": create (marks.unlock_request), list (either permission), decide (marks.unlock_decide, HQ
 * only) and cancel (the requester). BranchScope confines branch users to their own branch, so a foreign id is a 404.
 * The state changes belong to UnlockService.
 */
class UnlockRequestController extends Controller
{
    public function __construct(
        private readonly UnlockService $unlocks,
        private readonly UnlockInboxBuilder $inbox,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = UnlockRequest::query()->orderByDesc('id');
        if ($request->filled('status') && in_array($request->input('status'), UnlockRequest::STATUSES, true)) {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('branch_id') && $user->hasGlobalAccessScope()) {
            $query->where('branch_id', (int) $request->input('branch_id'));
        }
        if ($request->filled('q')) {
            $query->where('request_number', 'like', '%' . trim((string) $request->input('q')) . '%');
        }
        $rows = $query->limit(300)->get();
        if (! $user->hasPermission('marks.enter_diploma')) {
            $diploma = MarkSheet::withoutGlobalScopes()->whereIn('id', $rows->pluck('mark_sheet_id'))->where('component', MarkSheet::COMPONENT_DIPLOMA_EXAM)->pluck('id');
            $rows = $rows->reject(fn (UnlockRequest $r) => $diploma->contains($r->mark_sheet_id))->values();
        }

        if ($user->isSectionRestricted()) {
            // only requests on cells of the user's own sections
            $dept = Mark::withoutGlobalScopes()->whereIn('marks.id', $rows->pluck('mark_id'))
                ->join('student_enrollments', 'student_enrollments.id', '=', 'marks.enrollment_id')
                ->pluck('student_enrollments.department_id', 'marks.id');
            $rows = $rows->filter(fn (UnlockRequest $r) => $user->canSeeEnrollmentSection(($dept[$r->mark_id] ?? null) !== null ? (int) $dept[$r->mark_id] : null))->values();
        }

        return $this->ok('', $this->inbox->rows($rows, $user));
    }

    public function store(StoreUnlockRequest $request): JsonResponse
    {
        $user = $request->user();
        $mark = Mark::findOrFail((int) $request->input('mark_id')); // BranchScope: a foreign branch cell is a 404
        $sheet = MarkSheet::withoutGlobalScopes()->findOrFail($mark->mark_sheet_id);
        if ($sheet->component === MarkSheet::COMPONENT_DIPLOMA_EXAM && ! $user->hasPermission('marks.enter_diploma')) {
            abort(404);
        }

        if ($user->isSectionRestricted()) {
            $dept = \App\Models\StudentEnrollment::withoutGlobalScopes()->whereKey($mark->enrollment_id)->value('department_id');
            abort_unless($user->canSeeEnrollmentSection($dept !== null ? (int) $dept : null), 404); // outside the user's sections: same as a foreign branch
        }

        $unlock = $this->unlocks->create($mark, $user, $request->input('requested_value'), $request->input('requested_status'), (string) $request->input('reason'));

        return $this->ok('أُرسل طلب فك الاعتماد برقم ' . $unlock->request_number . ' إلى مدير مكتب الدراسة والامتحانات.', $this->one($unlock, $request), 201);
    }

    public function decide(DecideUnlockRequest $request, int $id): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->hasGlobalAccessScope(), 403, 'البت في طلبات فك الاعتماد من اختصاص الإدارة العامة.');
        $unlock = UnlockRequest::withoutGlobalScopes()->findOrFail($id);

        [$decided, $decision] = $this->unlocks->decide($unlock, $user, (string) $request->input('outcome'), $request->input('notes'));

        $message = $decided->status === UnlockRequest::APPROVED
            ? 'تمت الموافقة بالقرار ' . $decision->decision_number . '؛ فُتحت الخانة المطلوبة وحدها.'
            : 'تم رفض الطلب بالقرار ' . $decision->decision_number . '.';

        return $this->ok($message, $this->one($decided, $request) + ['decision_number' => $decision->decision_number]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $unlock = UnlockRequest::findOrFail($id); // BranchScope: a foreign branch request is a 404
        abort_unless((int) $unlock->requested_by === (int) $user->id, 403, 'لا يسحب الطلبَ إلا مقدِّمُه.');

        $cancelled = $this->unlocks->cancel($unlock, $user);

        return $this->ok('سُحب طلب فك الاعتماد.', $this->one($cancelled, $request));
    }

    /** @return array<string, mixed> */
    private function one(UnlockRequest $unlock, Request $request): array
    {
        return $this->inbox->rows(collect([$unlock]), $request->user())[0];
    }

    private function ok(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data], $status);
    }
}
