<?php

namespace App\Http\Controllers\Api\Results;

use App\Exceptions\Results\ResultsException;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Results\RoundAssignment;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Models\Subject;
use App\Services\Results\RoundAssignmentService;
use App\Services\Results\ResultSectionScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * contracts/results-api.md "Results & rounds": GET /rounds/assignments, POST /rounds/assignments/confirm (results.compute), plus
 * POST /rounds/assignments/propose (results.compute) which refreshes the proposals from the stored results (also done automatically
 * after a computation). Nobody types who sits a round: proposals come from results and confirmation only changes their status.
 * BranchScope hides a foreign branch's assignments (404), and a branch user naming another branch is refused the same way.
 */
class RoundAssignmentController extends Controller
{
    public function __construct(private readonly RoundAssignmentService $rounds) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'exists:academic_years,id'],
            'round' => ['nullable', 'string', Rule::in(RoundAssignment::ROUNDS)],
            'status' => ['nullable', 'string', Rule::in(RoundAssignment::STATUSES)],
            'branch' => ['nullable', 'integer'],
        ]);

        $query = RoundAssignment::query() // BranchScope: a branch user sees only their own rows
            ->where('academic_year_id', $data['year'])
            ->when(isset($data['round']), fn ($q) => $q->where('round', $data['round']))
            ->when(isset($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->when(isset($data['branch']), fn ($q) => $q->where('branch_id', $this->branchesFor($request, $data['branch'])[0]))
            ->orderBy('round')->orderBy('id');
        ResultSectionScope::limit($query, $request->user(), 'enrollment_id');
        $rows = $query->get();

        $enrollments = StudentEnrollment::withoutGlobalScopes()->whereIn('id', $rows->pluck('enrollment_id'))->get()->keyBy('id');
        $students = Student::withoutGlobalScopes()->whereIn('id', $enrollments->pluck('student_id'))->get()->keyBy('id');
        $levels = StudyYear::all()->keyBy('id');
        $subjectIds = $this->rounds->subjectsOf($rows->pluck('id')->all());
        $names = Subject::query()->whereIn('id', collect($subjectIds)->flatten()->unique()->all())->get()->keyBy('id');

        $list = $rows->map(function (RoundAssignment $a) use ($enrollments, $students, $levels, $subjectIds, $names, $data): array {
            $enrollment = $enrollments[$a->enrollment_id];

            return [
                'id' => (int) $a->id,
                'enrollment_id' => (int) $a->enrollment_id,
                'branch_id' => (int) $a->branch_id,
                'student_name' => $students[$enrollment->student_id]?->full_name,
                'academic_number' => $students[$enrollment->student_id]?->academic_number,
                'level_name' => $levels[$enrollment->study_year_id]?->name,
                'enrollment_type' => $enrollment->enrollment_type,
                'round' => $a->round,
                'reason' => $a->reason,
                'status' => $a->status,
                'confirmed_at' => $a->confirmed_at?->toIso8601String(),
                'cancelled_reason' => $a->cancelled_reason,
                'subjects' => array_map(fn (int $id) => ['id' => $id, 'name' => $names[$id]?->nameIn((int) $data['year'])], $subjectIds[$a->id] ?? []),
            ];
        })->values()->all();

        return $this->ok('', ['rows' => $list, 'total' => count($list)]);
    }

    public function propose(Request $request): JsonResponse
    {
        ResultSectionScope::refuseBranchWide($request->user());
        $data = $request->validate([
            'year' => ['required', 'integer', 'exists:academic_years,id'],
            'branch' => ['nullable', 'integer'],
        ]);
        $this->assertYearOpen((int) $data['year']);

        $total = ['created' => 0, 'updated' => 0, 'cancelled' => 0];
        foreach ($this->branchesFor($request, $data['branch'] ?? null) as $branchId) {
            foreach ($this->rounds->propose($branchId, (int) $data['year']) as $key => $n) {
                $total[$key] += $n;
            }
        }

        return $this->ok('تم تحديث مقترحات الإحالة.', $total);
    }

    public function confirm(Request $request): JsonResponse
    {
        ResultSectionScope::refuseBranchWide($request->user());
        $data = $request->validate([
            'year' => ['required', 'integer', 'exists:academic_years,id'],
            'round' => ['nullable', 'string', Rule::in(RoundAssignment::ROUNDS)],
            'branch' => ['nullable', 'integer'],
            'ids' => ['nullable', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ]);
        $this->assertYearOpen((int) $data['year']);

        $ids = isset($data['ids']) ? array_values(array_unique(array_map('intval', $data['ids']))) : null;
        if ($ids !== null) {
            // BranchScope: an id of a foreign branch (or of another year) is simply not found
            $found = RoundAssignment::query()->whereIn('id', $ids)->where('academic_year_id', $data['year'])->pluck('branch_id', 'id');
            if ($found->count() !== count($ids)) {
                abort(404, 'الإحالة غير موجودة.');
            }
            $branchIds = $found->unique()->map(fn ($b) => (int) $b)->values()->all();
            if (isset($data['branch'])) {
                $branchIds = array_values(array_intersect($branchIds, $this->branchesFor($request, $data['branch'])));
            }
        } else {
            $branchIds = $this->branchesFor($request, $data['branch'] ?? null);
        }

        $confirmed = 0;
        foreach ($branchIds as $branchId) {
            $confirmed += $this->rounds->confirm($branchId, (int) $data['year'], $data['round'] ?? null, $ids)['confirmed'];
        }

        return $this->ok('تم تأكيد الإحالات.', ['confirmed' => $confirmed]);
    }

    /** @return int[] branches to work on: the named one, else the user's own, else (HQ only) every branch */
    private function branchesFor(Request $request, mixed $requested): array
    {
        $user = $request->user();
        if ($requested !== null) {
            $branch = Branch::query()->find((int) $requested);
            if ($branch === null || (! $user->hasGlobalAccessScope() && (int) $user->branch_id !== (int) $branch->id)) {
                abort(404, 'الفرع غير موجود.'); // never reveals whether a foreign branch exists
            }

            return [(int) $branch->id];
        }

        return $user->hasGlobalAccessScope() ? Branch::query()->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all() : [(int) $user->branch_id];
    }

    private function assertYearOpen(int $yearId): void
    {
        if (AcademicYear::withoutGlobalScopes()->whereKey($yearId)->value('lifecycle') === AcademicYear::LIFECYCLE_CLOSED) {
            throw ResultsException::yearClosed();
        }
    }

    private function ok(string $message, mixed $data = null): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data]);
    }
}
