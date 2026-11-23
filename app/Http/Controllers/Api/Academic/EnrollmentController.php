<?php

namespace App\Http\Controllers\Api\Academic;

use App\Http\Controllers\Controller;
use App\Models\AcademicReviewItem;
use App\Models\Student;
use App\Models\StudentEnrollment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * contracts/api.md "سجل القيد": read-only (enrollments.view). Branch isolation comes from the BranchScope on
 * StudentEnrollment and Student: a branch user never sees another branch (a foreign student is 404, not 403). The
 * ledger has no write endpoints in 003: only EnrollmentLedger writes it.
 */
class EnrollmentController extends Controller
{
    private const MAX_PER_PAGE = 200;

    public function index(Request $request): JsonResponse
    {
        $query = StudentEnrollment::query()->with(['student:id,first_name,father_name,grandfather_name,family_name,academic_number', 'studyYear:id,name,level_order', 'academicYear:id,name,code']);
        if (! $request->boolean('include_voided')) {
            $query->whereNull('voided_at');
        }
        if ($request->filled('year_id')) {
            $query->where('academic_year_id', (int) $request->input('year_id'));
        }
        if ($request->filled('branch_id')) {
            $query->where('branch_id', (int) $request->input('branch_id'));
        }
        if ($request->filled('level')) {
            $query->whereHas('studyYear', fn ($q) => $q->where('level_order', (int) $request->input('level')));
        }
        if ($request->filled('status')) {
            $query->where('annual_status', (string) $request->input('status'));
        }

        if ($request->filled('q')) {
            // search by student name or academic number: every word must appear in one of the name parts or the number
            $words = array_slice(array_filter(preg_split('/\s+/u', trim((string) $request->input('q'))) ?: []), 0, 5);
            $query->whereHas('student', function ($q) use ($words) {
                foreach ($words as $word) {
                    $term = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $word) . '%';
                    $q->where(function ($w) use ($term) {
                        $w->where('academic_number', 'like', $term)->orWhere('first_name', 'like', $term)
                            ->orWhere('father_name', 'like', $term)->orWhere('grandfather_name', 'like', $term)
                            ->orWhere('family_name', 'like', $term);
                    });
                }
            });
        }

        $perPage = min(max((int) $request->input('per_page', 50), 1), self::MAX_PER_PAGE);
        $page = $query->orderBy('id')->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $page->getCollection()->map(fn (StudentEnrollment $e) => $this->row($e))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function forStudent(int $student): JsonResponse
    {
        // Student carries the BranchScope: a student of another branch is simply not found.
        $found = Student::query()->findOrFail($student);
        $rows = StudentEnrollment::query()
            ->with(['student:id,first_name,father_name,grandfather_name,family_name,academic_number', 'studyYear:id,name,level_order', 'academicYear:id,name,code'])
            ->where('student_id', $found->id)
            ->orderBy('academic_year_id')->orderBy('id')
            ->get();

        return response()->json(['status' => 'success', 'data' => $rows->map(fn (StudentEnrollment $e) => $this->row($e))->values()]);
    }

    /** Backfill exceptions (students whose level/branch/year could not be derived): central users only. */
    public function review(Request $request): JsonResponse
    {
        if (! $request->user()->hasGlobalAccessScope()) {
            return response()->json(['status' => 'error', 'message' => 'قائمة استثناءات التعبئة متاحة للإدارة المركزية فقط.'], 403);
        }
        $items = AcademicReviewItem::query()
            ->where('kind', 'BACKFILL_EXCEPTION')
            ->when(! $request->boolean('resolved'), fn ($q) => $q->whereNull('resolved_at'))
            ->orderBy('id')
            ->limit(1000)
            ->get(['id', 'kind', 'entity_type', 'entity_id', 'detail', 'created_at', 'resolved_at', 'resolution_note']);

        return response()->json(['status' => 'success', 'data' => $items]);
    }

    /** @return array<string, mixed> */
    private function row(StudentEnrollment $e): array
    {
        $student = $e->relationLoaded('student') ? $e->student : null;

        return [
            'id' => $e->id,
            'student_id' => $e->student_id,
            'student_name' => $student?->full_name,
            'academic_number' => $student?->academic_number,
            'academic_year_id' => $e->academic_year_id,
            'academic_year' => $e->academicYear?->name,
            'study_year_id' => $e->study_year_id,
            'level' => $e->studyYear?->level_order,
            'branch_id' => $e->branch_id,
            'enrollment_type' => $e->enrollment_type,
            'department_id' => $e->department_id,
            'seat_number' => $e->seat_number,
            'annual_status' => $e->annual_status,
            'source' => $e->source,
            'previous_enrollment_id' => $e->previous_enrollment_id,
            'is_exceptional_year' => (bool) $e->is_exceptional_year,
            'voided' => $e->isVoided(),
            'voided_at' => $e->voided_at?->toDateTimeString(),
            'void_reason' => $e->void_reason,
            'status_changed_at' => $e->status_changed_at?->toDateTimeString(),
        ];
    }
}
