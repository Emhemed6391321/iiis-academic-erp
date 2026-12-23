<?php

namespace App\Http\Controllers\Teachers;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Services\Teachers\TeacherAccess;
use App\Services\Teachers\TeacherDepartment;
use App\Services\Teachers\TeacherReports;
use App\Services\Teachers\TeacherSheet;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ReportPagesController extends Controller
{
    public function home(Request $request, TeacherDepartment $department): View
    {
        $data = $request->validate(['branch_id' => ['nullable', 'integer', 'exists:branches,id']], [], ['branch_id' => 'الفرع']);
        $user = $request->user();
        $central = $user->hasGlobalAccessScope();

        return view('teachers.home', [
            'overview' => $department->overview($user, $data['branch_id'] ?? null),
            'branches' => $central ? TeacherAccess::branches($user) : collect(),
            'branchId' => TeacherAccess::branchFilter($user, $data['branch_id'] ?? null),
            'table' => $central ? $department->branchTable($user) : null,
        ]);
    }

    public function index(Request $request): View
    {
        $reports = TeacherReports::CATALOG;
        if (! $request->user()->hasGlobalAccessScope()) {
            unset($reports['duplicates']);
        }

        return view('teachers.reports', ['reports' => $reports]);
    }

    public function show(Request $request, string $key): View
    {
        $this->guard($request, $key);
        $user = $request->user();
        $report = TeacherReports::CATALOG[$key];
        $defaults = array_fill_keys($report['filters'], '');
        if ($key === 'teachers') {
            $defaults['status'] = 'ACTIVE';
        }
        if (isset($defaults['month'])) {
            $defaults['month'] = now()->format('Y-m');
        }

        return view('teachers.report', [
            'key' => $key,
            'report' => $report,
            'filters' => array_merge($defaults, array_filter(array_intersect_key($request->query(), $defaults), 'is_string')),
            'branches' => $user->hasGlobalAccessScope() ? TeacherAccess::branches($user) : collect(),
            'years' => isset($defaults['year_id']) ? AcademicYear::query()->orderByDesc('start_date')->get(['id', 'name']) : collect(),
        ]);
    }

    public function print(Request $request, TeacherReports $reports, string $key): View
    {
        $this->guard($request, $key);
        $user = $request->user();
        $report = $reports->build($key, $user, $request->query());
        $branchId = TeacherAccess::branchFilter($user, $request->query('branch_id'));

        return view('teachers.print.report', [
            'report' => $report,
            'applied' => $this->appliedFilters($report, $request),
            'p' => TeacherSheet::payload($user, $report['title'], $branchId, [], count($report['columns']) > 6),
        ]);
    }

    public function settings(Request $request, TeacherDepartment $department): View
    {
        $user = $request->user();

        return view('teachers.settings', [
            'settings' => $user->hasPermission('teachers.settings') ? $department->settings() : null,
            'canPeriods' => $user->hasPermission('teachers.timetable.manage'),
            'branches' => TeacherAccess::branches($user),
        ]);
    }

    /**
     * What narrows the printed list, so a part of it does not read as the whole. The branch has its own line, and a period report
     * states its dates in its notes.
     *
     * @return array<string, string> label => value
     */
    private function appliedFilters(array $report, Request $request): array
    {
        $names = ['status' => 'الحالة', 'gender' => 'الجنس', 'job_title' => 'المسمى الوظيفي', 'contract_type' => 'نوع التعاقد', 'degree_level' => 'المؤهل', 'type' => 'نوع الطلب'];
        if (! in_array('month', $report['filters'], true)) {
            $names += ['from' => 'من تاريخ', 'to' => 'إلى تاريخ'];
        }
        $values = [
            'status' => $report['key'] === 'movements' ? config('teachers.movement_statuses') : config('teachers.statuses') + ['ALL' => 'الكل'],
            'gender' => config('teachers.genders'), 'job_title' => config('teachers.job_titles'), 'contract_type' => config('teachers.contract_types'),
            'degree_level' => config('teachers.degree_levels') + ['NONE' => 'بلا مؤهل مسجل'], 'type' => config('teachers.movement_types'),
        ];
        $out = [];
        foreach (array_intersect_key($names, array_flip($report['filters'])) as $name => $label) {
            // the teachers list holds the working ones unless another status is asked for
            $value = $request->query($name) ?: ($name === 'status' && $report['key'] === 'teachers' ? 'ACTIVE' : null);
            if ($value) {
                $out[$label] = $values[$name][$value] ?? $value;
            }
        }

        return $out;
    }

    /** Pages answer with a plain 404/403; the service's refusals are JSON envelopes. */
    private function guard(Request $request, string $key): void
    {
        abort_unless(isset(TeacherReports::CATALOG[$key]), 404);
        abort_if($key === 'duplicates' && ! $request->user()->hasGlobalAccessScope(), 403, 'هذا التقرير للإدارة العامة.');
    }
}
