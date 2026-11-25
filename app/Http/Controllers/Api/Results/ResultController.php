<?php

namespace App\Http\Controllers\Api\Results;

use App\Exceptions\Results\ResultsException;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\SubjectResult;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Models\Subject;
use App\Services\Academic\NoEffectiveRuleSet;
use App\Services\Results\Dto\Incomplete;
use App\Services\Results\ResultComputationService;
use App\Services\Results\ResultHistoryReader;
use App\Services\Results\ResultSectionScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * contracts/results-api.md "Results": POST /results/compute (results.compute), GET /results and GET /results/enrollments/{id}
 * (results.view). No endpoint accepts a result value (Principle V): compute takes only a scope (branch, year, round) and the
 * system derives everything from approved marks. BranchScope makes a foreign branch's enrollment a 404; a branch user naming
 * another branch is refused the same way.
 */
class ResultController extends Controller
{
    /** failed years in a row from which the lists colour the row (FR-033) */
    private const FLAG_FROM = 2;

    public function __construct(
        private readonly ResultComputationService $computation,
        private readonly ResultHistoryReader $history,
    ) {}

    public function compute(Request $request): JsonResponse
    {
        ResultSectionScope::refuseBranchWide($request->user());
        $data = $request->validate([
            'year' => ['required', 'integer', 'exists:academic_years,id'],
            'round' => ['required', 'string', Rule::in(ResultComputationService::SUPPORTED_ROUNDS)],
            'branch' => ['nullable', 'integer'],
        ], [
            'round.in' => 'هذا الدور لا يُحتسب بعد.',
            'year.exists' => 'العام الدراسي غير موجود.',
        ]);
        $this->assertYearOpen((int) $data['year']);

        $branchIds = $this->branchesFor($request, $data['branch'] ?? null);
        $computed = [];
        $incomplete = [];
        foreach ($branchIds as $branchId) {
            try {
                $report = $this->computation->computeBranch($branchId, (int) $data['year'], $data['round']);
            } catch (NoEffectiveRuleSet) {
                throw new ResultsException('لا يوجد إصدار قواعد منشور لهذا العام؛ لا يمكن احتساب النتائج.', 'no_rule_set');
            }
            $computed += $report->computed;
            array_push($incomplete, ...$report->incompleteAsArray());
        }

        return $this->ok('تم احتساب النتائج.', [
            'computed' => count($computed),
            'outcomes' => array_count_values($computed),
            'incomplete' => $incomplete,
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'exists:academic_years,id'],
            'round' => ['nullable', 'string', Rule::in(EnrollmentResult::ROUNDS)],
            'level' => ['nullable', 'integer', 'min:1'],
            'outcome' => ['nullable', 'string', Rule::in(EnrollmentResult::OUTCOMES)],
            'branch' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $perPage = (int) ($data['per_page'] ?? 50);

        $query = EnrollmentResult::query() // BranchScope: a branch user sees only their own rows
            ->where('enrollment_results.academic_year_id', $data['year'])
            ->where('enrollment_results.round', $data['round'] ?? EnrollmentResult::ROUND_FIRST)
            ->when(isset($data['outcome']), fn ($q) => $q->where('enrollment_results.outcome', $data['outcome']))
            ->when(isset($data['branch']), fn ($q) => $q->where('enrollment_results.branch_id', $this->branchesFor($request, $data['branch'])[0]))
            ->when(isset($data['level']), fn ($q) => $q->whereIn('enrollment_results.enrollment_id',
                StudentEnrollment::withoutGlobalScopes()->whereIn('study_year_id', StudyYear::where('level_order', $data['level'])->pluck('id'))->select('id')))
            // search by student name or number over the whole year, not only the page on screen
            ->when(\App\Support\StudentSearch::words($data['q'] ?? null) !== [], fn ($q) => $q->whereIn('enrollment_results.enrollment_id',
                StudentEnrollment::withoutGlobalScopes()->whereIn('student_id',
                    \App\Support\StudentSearch::apply(Student::withoutGlobalScopes(), $data['q'])->select('id'))->select('id')))
            ->orderBy('enrollment_results.id');
        ResultSectionScope::limit($query, $request->user(), 'enrollment_results.enrollment_id');

        $total = (clone $query)->count();
        $rows = $query->forPage((int) ($data['page'] ?? 1), $perPage)->get();
        $enrollments = StudentEnrollment::withoutGlobalScopes()->whereIn('id', $rows->pluck('enrollment_id'))->get()->keyBy('id');
        $students = Student::withoutGlobalScopes()->whereIn('id', $enrollments->pluck('student_id'))->get()->keyBy('id');
        $levels = StudyYear::all()->keyBy('id');

        $list = $rows->map(function (EnrollmentResult $r) use ($enrollments, $students, $levels): array {
            $enrollment = $enrollments[$r->enrollment_id];
            $fails = $this->history->consecutiveFails($enrollment, $r->outcome);

            return [
                'enrollment_id' => (int) $r->enrollment_id,
                'branch_id' => (int) $r->branch_id,
                'student_name' => $students[$enrollment->student_id]?->full_name,
                'academic_number' => $students[$enrollment->student_id]?->academic_number,
                'level_order' => (int) ($levels[$enrollment->study_year_id]?->level_order ?? 0),
                'level_name' => $levels[$enrollment->study_year_id]?->name,
                'enrollment_type' => $enrollment->enrollment_type,
                'round' => $r->round,
                'outcome' => $r->outcome,
                'state' => $r->state,
                'percentage' => $r->percentage === null ? null : (float) $r->percentage,
                'grade_band' => $r->grade_band,
                'unexcused_absences' => (int) $r->unexcused_absences,
                'rule_set_version_id' => $r->rule_set_version_id,
                // FR-033 / SC-008: the UI colours a student who failed two years in a row
                'consecutive_fails' => $fails,
                'consecutive_fails_flag' => $fails >= self::FLAG_FROM,
            ];
        })->all();

        return $this->ok('', ['rows' => $list, 'total' => $total, 'page' => (int) ($data['page'] ?? 1), 'per_page' => $perPage]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $enrollment = StudentEnrollment::findOrFail($id); // BranchScope: a foreign branch id is a 404
        ResultSectionScope::assertVisible($request->user(), (int) $enrollment->id);
        $student = Student::withoutGlobalScopes()->find($enrollment->student_id);
        $level = StudyYear::find($enrollment->study_year_id);

        $results = EnrollmentResult::query()->where('enrollment_id', $enrollment->id)->orderBy('id')->get();
        $subjects = SubjectResult::query()->where('enrollment_id', $enrollment->id)->orderBy('id')->get()->groupBy('round');
        $names = [];
        $rounds = $results->map(function (EnrollmentResult $r) use ($enrollment, $subjects, &$names): array {
            return [
                'round' => $r->round, 'outcome' => $r->outcome, 'state' => $r->state, 'source' => $r->source,
                'percentage' => $r->percentage === null ? null : (float) $r->percentage, 'grade_band' => $r->grade_band,
                'unexcused_absences' => (int) $r->unexcused_absences,
                'rule_set_version_id' => $r->rule_set_version_id, 'engine_version' => $r->engine_version, 'inputs_hash' => $r->inputs_hash,
                'computed_at' => $r->computed_at?->toIso8601String(),
                'detail' => $r->detail,
                'suggestions' => $r->detail['suggestions'] ?? [],
                'subjects' => ($subjects[$r->round] ?? collect())->map(function (SubjectResult $s) use ($enrollment, &$names): array {
                    $names[$s->subject_id] ??= Subject::find($s->subject_id)?->nameIn((int) $enrollment->academic_year_id);

                    return [
                        'subject_id' => (int) $s->subject_id, 'subject_name' => $names[$s->subject_id], 'outcome' => $s->outcome, 'state' => $s->state,
                        'detail' => $s->detail, // mark, coursework, exam, percentage, grade band, raise / rounding applied
                    ];
                })->values()->all(),
            ];
        })->values()->all();

        // no final row yet: say what is still missing instead of showing an empty page (FR-002)
        $incomplete = null;
        if ($results->where('round', EnrollmentResult::ROUND_FIRST)->isEmpty()) {
            try {
                $probe = $this->computation->evaluate($enrollment, EnrollmentResult::ROUND_FIRST);
                $incomplete = $probe instanceof Incomplete ? $probe->toArray() : null;
            } catch (NoEffectiveRuleSet) {
                $incomplete = null;
            }
        }
        $first = $results->firstWhere('round', EnrollmentResult::ROUND_FIRST) ?? $results->first();

        return $this->ok('', [
            'enrollment' => [
                'id' => (int) $enrollment->id, 'branch_id' => (int) $enrollment->branch_id,
                'student_name' => $student?->full_name, 'academic_number' => $student?->academic_number,
                'level_order' => (int) ($level?->level_order ?? 0), 'level_name' => $level?->name,
                'enrollment_type' => $enrollment->enrollment_type, 'annual_status' => $enrollment->annual_status,
                'academic_year' => AcademicYear::withoutGlobalScopes()->whereKey($enrollment->academic_year_id)->value('name'),
            ],
            'consecutive_fails' => $this->history->consecutiveFails($enrollment, $first?->outcome),
            'results' => $rounds,
            'incomplete' => $incomplete,
        ]);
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
