<?php

namespace App\Http\Controllers\Results;

use App\Http\Controllers\Api\Results\ResultController;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Results\EnrollmentResult;
use App\Models\StudyYear;
use App\Services\Academic\NoEffectiveRuleSet;
use App\Services\Academic\RuleSetResolver;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * «النتائج»: the list of computed results of a year and the detail of one enrollment. The rows come from the JSON controller
 * (same permission, same branch scope, same consecutive-fail flag), so the page can never show what the API would refuse.
 * Read-only: nothing here writes a result (Principle V).
 */
class ResultsPageController extends Controller
{
    public function __construct(private readonly ResultController $api, private readonly RuleSetResolver $rules) {}

    public function index(Request $request): View
    {
        $years = AcademicYear::orderByDesc('id')->get(['id', 'name', 'is_current']);
        $yearId = (int) ($request->query('year') ?: ($years->firstWhere('is_current', true)?->id ?? $years->first()?->id ?? 0));
        $rows = [];
        $total = 0;
        $perPage = 100;
        $round = in_array($request->query('round'), EnrollmentResult::ROUNDS, true) ? $request->query('round') : EnrollmentResult::ROUND_FIRST;
        $page = max(1, (int) $request->query('page', 1));
        if ($yearId > 0 && $years->contains('id', $yearId)) {
            $request->merge(['year' => $yearId, 'round' => $round, 'per_page' => $perPage, 'page' => $page]);
            $data = $this->api->index($request)->getData(true)['data'];
            $rows = $data['rows'];
            $total = $data['total'];
        }

        return view('results.index', [
            'years' => $years,
            'yearId' => $yearId,
            'levels' => StudyYear::orderBy('level_order')->get(['level_order', 'name']),
            'levelFilter' => $request->query('level'),
            'outcomeFilter' => $request->query('outcome'),
            'searchQuery' => mb_substr(trim((string) $request->query('q', '')), 0, 100),
            'rows' => $rows,
            'total' => $total,
            'round' => $round, 'rounds' => collect(EnrollmentResult::ROUNDS)->mapWithKeys(fn ($r) => [$r => \App\Services\Results\ResultLabels::round($r)])->all(),
            'page' => $page, 'perPage' => $perPage,
            'canCompute' => $request->user()->hasPermission('results.compute') && in_array($round, \App\Services\Results\ResultComputationService::SUPPORTED_ROUNDS, true),
            'canRecompute' => $request->user()->hasGlobalAccessScope() && $request->user()->hasPermission('results.recompute_request|results.recompute_approve'),
            'bands' => $this->bandLabels($yearId),
        ]);
    }

    public function show(Request $request, int $id): View
    {
        $data = $this->api->show($request, $id)->getData(true)['data'];
        $yearId = (int) \App\Models\StudentEnrollment::findOrFail($id)->academic_year_id;
        $missingNames = collect($data['incomplete']['missing_subjects'] ?? [])
            ->map(fn ($subjectId) => \App\Models\Subject::find($subjectId)?->nameIn($yearId) ?? 'مقرر')->all();

        return view('results.show', ['detail' => $data, 'bands' => $this->bandLabels($yearId), 'yearId' => $yearId, 'missingNames' => $missingNames]);
    }

    /** @return array<string, string> band key => the label the year's rule set gives it */
    private function bandLabels(int $yearId): array
    {
        if ($yearId <= 0) {
            return [];
        }
        try {
            return collect($this->rules->effectiveFor($yearId)->policy->gradeBands)->mapWithKeys(fn ($b) => [$b->key => $b->label])->all();
        } catch (NoEffectiveRuleSet) {
            return [];
        }
    }
}
