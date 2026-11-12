<?php

namespace App\Http\Controllers\Api\Results;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Student;
use App\Models\StudentEnrollment;
use Illuminate\Http\JsonResponse;
use App\Services\Results\ResultSectionScope;
use Illuminate\Http\Request;

/**
 * Read-only student lookup for the appeal and enrollment-change forms: staff type a name or an academic number and pick a student;
 * the form sends that student's enrollment of the chosen year. Branch isolation comes from the BranchScope on StudentEnrollment and
 * Student: a branch user never finds another branch's student.
 */
class EnrollmentLookupController extends Controller
{
    private const LIMIT = 20;

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100'], 'year_id' => ['nullable', 'integer']]);
        $term = trim($data['q']);
        $yearId = ! empty($data['year_id']) ? (int) $data['year_id']
            : (int) (AcademicYear::where('is_current', true)->value('id') ?? AcademicYear::orderByDesc('id')->value('id'));

        $query = StudentEnrollment::query()
            ->with(['student:id,first_name,father_name,grandfather_name,family_name,academic_number', 'studyYear:id,name', 'academicYear:id,name'])
            ->whereNull('voided_at')
            ->where('academic_year_id', $yearId)
            ->whereHas('student', fn ($s) => $s->where(fn ($w) => $w->whereNameMatches($term)->orWhere('academic_number', 'like', '%' . $term . '%')));

        ResultSectionScope::limit($query, $request->user(), 'student_enrollments.id');
        $total = (clone $query)->count();
        $rows = $query->orderBy('id')->limit(self::LIMIT)->get();
        $branches = Branch::withoutGlobalScopes()->whereIn('id', $rows->pluck('branch_id')->unique())->pluck('name', 'id');

        return response()->json([
            'status' => 'success',
            'data' => $rows->map(fn (StudentEnrollment $e) => [
                'enrollment_id' => $e->id,
                'student_name' => $e->student?->full_name,
                'academic_number' => $e->student?->academic_number,
                'branch_name' => $branches[$e->branch_id] ?? null,
                'level_name' => $e->studyYear?->name,
                'year_name' => $e->academicYear?->name,
            ])->values(),
            'meta' => ['total' => $total, 'shown' => $rows->count()],
        ]);
    }
}
