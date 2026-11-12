<?php

namespace App\Http\Controllers\Api\Results;

use App\Http\Controllers\Controller;
use App\Models\StudentEnrollment;
use App\Services\Enrollment\EnrollmentStatusService;
use Illuminate\Http\JsonResponse;
use App\Services\Results\ResultSectionScope;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Manual change of the annual status by the head of the studies and exams office (enrollments.change_status). A foreign branch's
 * enrollment is a 404 (BranchScope) before the input is looked at. The rules live in EnrollmentStatusService.
 */
class EnrollmentStatusController extends Controller
{
    public function __construct(private readonly EnrollmentStatusService $statuses) {}

    /** The student's enrollments, one per year, with the current status and whether it can be changed by hand. */
    public function show(Request $request, int $enrollment): JsonResponse
    {
        $base = StudentEnrollment::findOrFail($enrollment);
        ResultSectionScope::assertVisible($request->user(), (int) $base->id);
        $rows = StudentEnrollment::query()->with(['academicYear:id,name,start_date', 'studyYear:id,name'])
            ->where('student_id', $base->student_id)->whereNull('voided_at')->get()
            ->sortByDesc(fn (StudentEnrollment $e) => (string) $e->academicYear?->start_date)
            ->filter(fn (StudentEnrollment $e) => $request->user()->canSeeEnrollmentSection($e->department_id === null ? null : (int) $e->department_id))->values();

        return response()->json(['success' => true, 'status' => 'success', 'message' => '', 'data' => [
            'enrollment_id' => (int) $base->id,
            'targets' => EnrollmentStatusService::targets(),
            'rows' => $rows->map(function (StudentEnrollment $e) use ($request): array {
                $block = $this->statuses->blockReason($request->user(), $e);

                return [
                    'enrollment_id' => (int) $e->id, 'year_name' => $e->academicYear?->name, 'level_name' => $e->studyYear?->name,
                    'status' => $e->annual_status, 'status_label' => EnrollmentStatusService::label($e->annual_status),
                    'can_change' => $block === null, 'block_reason' => $block,
                ];
            })->all(),
        ]]);
    }

    public function change(Request $request, int $enrollment): JsonResponse
    {
        $row = StudentEnrollment::findOrFail($enrollment); // BranchScope: a foreign enrollment is a 404
        ResultSectionScope::assertVisible($request->user(), (int) $row->id);
        $data = $request->validate([
            'status' => ['required', 'string', Rule::in(EnrollmentStatusService::TARGETS)],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ], [
            'status.required' => 'اختر الحالة الجديدة.', 'status.in' => 'الحالة المطلوبة لا تُضبط يدوياً.',
            'reason.required' => 'سبب التغيير مطلوب.', 'reason.min' => 'سبب التغيير 5 أحرف على الأقل.',
        ]);

        $changed = $this->statuses->change($request->user(), $row, $data['status'], $data['reason']);

        return response()->json(['success' => true, 'status' => 'success', 'message' => 'تم تغيير الحالة السنوية إلى ' . EnrollmentStatusService::label($changed->annual_status) . '.', 'data' => [
            'enrollment_id' => (int) $changed->id, 'status' => $changed->annual_status,
        ]]);
    }
}
