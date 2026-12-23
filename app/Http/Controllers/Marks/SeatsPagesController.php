<?php

namespace App\Http\Controllers\Marks;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Branch;
use App\Models\StudyYear;
use App\Services\Marks\ExamControlService;
use App\Services\Marks\ExamControlSheets;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** US6 screens: central diploma entry, seat numbers, confidential numbers. Rows come from the JSON API; this supplies filter lists. */
class SeatsPagesController extends Controller
{
    public function diploma(Request $request): View
    {
        abort_unless($request->user()->hasGlobalAccessScope(), 403, 'رصد الدبلوم مركزي للإدارة العامة فقط.');

        $level = StudyYear::where('level_order', \App\Services\Marks\SeatNumberGenerator::DIPLOMA_LEVEL_ORDER)->first();
        $year = $this->lists(true);

        return view('marks.diploma', $year + [
            'diplomaLevel' => $level,
            'subjects' => $level ? \App\Models\Subject::where('study_year_id', $level->id)->where('is_active', true)->orderBy('official_code')->get(['id', 'default_name']) : collect(),
        ]);
    }

    public function seats(Request $request): View
    {
        $hq = $request->user()->hasGlobalAccessScope();

        return view('marks.seats', $this->lists($hq) + [
            'isHq' => $hq,
            'canSecret' => $hq && $request->user()->hasPermission('marks.confidential_manage'),
            'canCentral' => $hq && $request->user()->hasPermission('marks.seats_central'),
            'ownBranch' => $hq ? null : Branch::withoutGlobalScopes()->find($request->user()->branch_id),
        ]);
    }

    public function control(Request $request): View
    {
        $hq = $request->user()->hasGlobalAccessScope();

        return view('marks.control', $this->lists($hq) + [
            'isHq' => $hq,
            'ownBranch' => $hq ? null : Branch::withoutGlobalScopes()->find($request->user()->branch_id),
            'seasons' => array_map(fn ($s) => $s['label'], ExamControlService::SEASONS),
            'docs' => ExamControlSheets::DOCS,
        ]);
    }

    public function confidential(Request $request): View
    {
        abort_unless($request->user()->hasGlobalAccessScope(), 403, 'الأرقام السرية للجنة المركزية فقط.');

        return view('marks.confidential', $this->lists(true));
    }

    /** @return array<string, mixed> */
    private function lists(bool $withBranches): array
    {
        $years = AcademicYear::selectable()->orderBy('id', 'desc')->get(['id', 'name']);

        return [
            'years' => $years,
            'currentYearId' => (AcademicYear::where('is_current', true)->value('id')) ?: $years->first()?->id,
            'levels' => StudyYear::orderBy('level_order')->get(['id', 'name', 'level_order']),
            'branches' => $withBranches ? Branch::withoutGlobalScopes()->orderBy('name')->get(['id', 'name']) : collect(),
        ];
    }
}
