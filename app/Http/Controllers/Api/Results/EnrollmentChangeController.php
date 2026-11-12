<?php

namespace App\Http\Controllers\Api\Results;

use App\Http\Controllers\Controller;
use App\Models\Results\EnrollmentChangeRequest;
use App\Models\StudentEnrollment;
use App\Services\Enrollment\EnrollmentChangeService;
use App\Services\Results\ReleaseScopeResolver;
use App\Services\Results\ResultSectionScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * contracts/results-api.md "Enrollment changes": POST /enrollment-changes (enrollment_changes.request), POST /{id}/decide (central decision:
 * enrollment_changes.decide, or admin_requests.decide.exceptional_year for an exceptional year), POST /{id}/apply (the only call with an
 * effect; a suspension needs enrollment_changes.apply_suspension), POST /{id}/cancel, plus the reads the screens need.
 * A foreign branch's request or enrollment is a 404 (BranchScope) before any input is looked at.
 */
class EnrollmentChangeController extends Controller
{
    public function __construct(private readonly EnrollmentChangeService $changes, private readonly ReleaseScopeResolver $scope) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(EnrollmentChangeRequest::TYPES)],
            'enrollment_id' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'target_year_id' => ['nullable', 'integer'],
            'target_type' => ['nullable', Rule::in(StudentEnrollment::TYPES)],
            'study_year_id' => ['nullable', 'integer'],
            'age_exception_note' => ['nullable', 'string', 'max:1000'],
        ], [
            'type.required' => 'نوع الطلب مطلوب.', 'type.in' => 'نوع الطلب غير معروف.', 'enrollment_id.required' => 'رقم قيد الطالب مطلوب.',
            'reason.required' => 'سبب الطلب مطلوب.', 'reason.min' => 'سبب الطلب 5 أحرف على الأقل.', 'target_type.in' => 'صفة القيد تكون نظامي أو انتساب.',
        ]);

        $enrollment = StudentEnrollment::findOrFail((int) $data['enrollment_id']); // BranchScope: a foreign enrollment is a 404
        ResultSectionScope::assertVisible($request->user(), (int) $enrollment->id);
        $change = $this->changes->submit($request->user(), $data['type'], $enrollment, $data);

        return $this->ok('قُدِّم الطلب برقم ' . $change->request_number . ' وينتظر قرار الإدارة العامة.', $this->one($change), 201);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(EnrollmentChangeRequest::STATUSES)], 'type' => ['nullable', Rule::in(EnrollmentChangeRequest::TYPES)],
            'branch' => ['nullable', 'integer'], 'student_id' => ['nullable', 'integer'],
        ]);

        return $this->ok('', ['rows' => $this->changes->present($this->listing($request, $data))]);
    }

    /** Automatic proposals (two failed / dropout years) not yet submitted by the branch. */
    public function suggested(Request $request): JsonResponse
    {
        $data = $request->validate(['branch' => ['nullable', 'integer']]);

        return $this->ok('', ['rows' => $this->changes->present($this->listing($request, $data + ['suggested' => true]))]);
    }

    /** @param array<string, mixed> $data */
    public function listing(Request $request, array $data): \Illuminate\Support\Collection
    {
        if (isset($data['branch'])) {
            $data['branch'] = $this->scope->branchFor($request->user(), $data['branch']); // a foreign branch is a 404
        }

        $rows = $this->changes->list($data);
        if ($request->user()->isSectionRestricted()) {
            $keep = array_flip(ResultSectionScope::visibleIds($request->user(), $rows->pluck('enrollment_id')->map(fn ($i) => (int) $i)->all()));
            $rows = $rows->filter(fn ($c) => isset($keep[(int) $c->enrollment_id]))->values();
        }

        return $rows;
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $change = EnrollmentChangeRequest::findOrFail($id);
        ResultSectionScope::assertModelVisible($request->user(), $change);

        return $this->ok('', $this->one($change));
    }

    public function decide(Request $request, int $id): JsonResponse
    {
        $change = EnrollmentChangeRequest::findOrFail($id); // a foreign request is a 404 before the input is looked at
        ResultSectionScope::assertModelVisible($request->user(), $change);
        $data = $request->validate([
            'outcome' => ['required', Rule::in(['APPROVED', 'REJECTED'])],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], ['outcome.required' => 'حدّد القرار: اعتماد أو رفض.', 'outcome.in' => 'القرار يكون اعتماداً أو رفضاً.']);

        $change = $this->changes->decide($request->user(), $change, $data['outcome'], $data['notes'] ?? null);

        return $this->ok($change->status === EnrollmentChangeRequest::STATUS_APPROVED ? 'صدر قرار الاعتماد ولم يسرِ أثره بعد؛ يُنفَّذ من الفرع.' : 'صدر قرار الرفض.', $this->one($change));
    }

    public function apply(Request $request, int $id): JsonResponse
    {
        $change = EnrollmentChangeRequest::findOrFail($id);
        ResultSectionScope::assertModelVisible($request->user(), $change);
        $change = $this->changes->apply($request->user(), $change);

        return $this->ok('نُفِّذ الطلب بقرار الإدارة العامة.', $this->one($change));
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $change = EnrollmentChangeRequest::findOrFail($id);
        ResultSectionScope::assertModelVisible($request->user(), $change);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']], ['reason.required' => 'سبب الإلغاء مطلوب.', 'reason.min' => 'سبب الإلغاء 5 أحرف على الأقل.']);

        return $this->ok('أُلغي الطلب.', $this->one($this->changes->cancel($request->user(), $change, $data['reason'])));
    }

    /** @return array<string, mixed> */
    private function one(EnrollmentChangeRequest $change): array
    {
        return $this->changes->present(collect([$change->fresh() ?? $change]))[0];
    }

    private function ok(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data], $status);
    }
}
