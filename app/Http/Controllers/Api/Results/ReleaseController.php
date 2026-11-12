<?php

namespace App\Http\Controllers\Api\Results;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRelease;
use App\Services\Results\ReleaseListingService;
use App\Services\Results\ReleaseScopeResolver;
use App\Services\Results\ReleaseService;
use App\Services\Results\ResultSectionScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * contracts/results-api.md "Release & gates": POST /releases/request, GET /releases/general-sheet | lists | success-sheets
 * (behind `result.gate:<capability>`), POST /releases/{id}/approve-central | announce, GET /releases/central-board (HQ only).
 * A foreign branch's release is a 404 (BranchScope); no endpoint accepts a result value. Printing / PDF belongs to 006.
 */
class ReleaseController extends Controller
{
    public function __construct(
        private readonly ReleaseService $releases,
        private readonly ReleaseListingService $listings,
        private readonly ReleaseScopeResolver $scope,
    ) {}

    public function request(Request $request): JsonResponse
    {
        ResultSectionScope::refuseBranchWide($request->user());
        $data = $request->validate([
            'year' => ['required', 'integer', 'exists:academic_years,id'],
            'round' => ['required', 'string', Rule::in(ReleaseScopeResolver::rounds())],
            'branch' => ['nullable', 'integer'],
        ], ['year.exists' => 'العام الدراسي غير موجود.', 'round.in' => 'الدور المطلوب غير صالح.']);

        $branchId = $this->scope->branchFor($request->user(), $data['branch'] ?? null);
        $release = $this->releases->request($request->user(), $branchId, (int) $data['year'], $data['round']);

        return $this->ok('أُرسلت نتائج الفرع للاعتماد المركزي.', $this->summary($release));
    }

    public function generalSheet(Request $request): JsonResponse
    {
        ['branch' => $b, 'year' => $y, 'round' => $r] = $this->scope->resolve($request);

        return $this->ok('', $this->listings->generalSheet($b, $y, $r, $request->user()));
    }

    public function lists(Request $request): JsonResponse
    {
        ['branch' => $b, 'year' => $y, 'round' => $r] = $this->scope->resolve($request);

        return $this->ok('', $this->listings->passFailLists($b, $y, $r, $request->user()));
    }

    public function successSheets(Request $request): JsonResponse
    {
        ['branch' => $b, 'year' => $y, 'round' => $r] = $this->scope->resolve($request);

        return $this->ok('', $this->listings->successSheets($b, $y, $r, $request->user()));
    }

    public function approveCentral(Request $request, int $id): JsonResponse
    {
        // M-14: central approval is HQ-only, even for a branch-bound holder of results.approve_release
        abort_unless($request->user()->hasGlobalAccessScope(), 403, 'الاعتماد المركزي للنتائج من اختصاص الإدارة العامة.');
        $data = $request->validate(['notes' => ['required', 'string', 'min:5', 'max:1000']], ['notes.required' => 'ملاحظات الاعتماد مطلوبة.', 'notes.min' => 'ملاحظات الاعتماد 5 أحرف على الأقل.']);

        $release = $this->releases->approveCentral($request->user(), ResultRelease::findOrFail($id), $data['notes']); // BranchScope: foreign = 404

        return $this->ok('اعتُمدت النتائج مركزياً بقرار مرقم.', $this->summary($release));
    }

    public function announce(Request $request, int $id): JsonResponse
    {
        ResultSectionScope::refuseBranchWide($request->user());
        $release = $this->releases->announce($request->user(), ResultRelease::findOrFail($id));

        return $this->ok('أُعلنت النتائج وبدأت مهلة الطعون.', $this->summary($release));
    }

    /** HQ list across branches: what is waiting for approval and what was already approved or announced. */
    public function centralBoard(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasGlobalAccessScope(), 403, 'لوحة الاعتماد المركزي من اختصاص الإدارة العامة.');
        $data = $request->validate([
            'year' => ['nullable', 'integer'], 'round' => ['nullable', Rule::in(ReleaseScopeResolver::rounds())],
            'state' => ['nullable', Rule::in(ResultRelease::STATES)], 'branch' => ['nullable', 'integer'],
        ]);

        return $this->ok('', ['rows' => self::boardRows($data)]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public static function boardRows(array $filters): array
    {
        $releases = ResultRelease::query()
            ->when(! empty($filters['year']), fn ($q) => $q->where('academic_year_id', $filters['year']))
            ->when(! empty($filters['round']), fn ($q) => $q->where('round', $filters['round']))
            ->when(! empty($filters['state']), fn ($q) => $q->where('state', $filters['state']))
            ->when(! empty($filters['branch']), fn ($q) => $q->where('branch_id', $filters['branch']))
            ->orderByRaw("CASE state WHEN 'BRANCH_READY' THEN 0 WHEN 'CENTRAL_APPROVED' THEN 1 WHEN 'ANNOUNCED' THEN 2 ELSE 3 END")->orderBy('id')->get();
        $branches = Branch::query()->pluck('name', 'id');
        $years = AcademicYear::withoutGlobalScopes()->pluck('name', 'id');

        return $releases->map(function (ResultRelease $r) use ($branches, $years): array {
            $counts = EnrollmentResult::withoutGlobalScopes()->importVisible()->where('branch_id', $r->branch_id)->where('academic_year_id', $r->academic_year_id)->where('round', $r->round)
                ->selectRaw('count(*) as total, sum(case when outcome in (?, ?) then 1 else 0 end) as passed', [EnrollmentResult::OUTCOME_PROMOTED, EnrollmentResult::OUTCOME_GRADUATED])->first();

            return ReleaseListingService::summary($r, (int) $r->branch_id, (int) $r->academic_year_id, $r->round) + [
                'branch_name' => $branches[$r->branch_id] ?? null, 'year_name' => $years[$r->academic_year_id] ?? null,
                'students' => (int) ($counts->total ?? 0), 'passed' => (int) ($counts->passed ?? 0),
            ];
        })->all();
    }

    /** @return array<string, mixed> */
    private function summary(ResultRelease $release): array
    {
        return ReleaseListingService::summary($release, (int) $release->branch_id, (int) $release->academic_year_id, $release->round);
    }

    private function ok(string $message, mixed $data = null): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data]);
    }
}
