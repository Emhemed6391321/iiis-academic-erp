<?php

namespace App\Http\Controllers\Teachers;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\StudyYear;
use App\Models\Teachers\Teacher;
use App\Models\Teachers\TeachingClass;
use App\Services\Teachers\TeacherAccess;
use App\Services\Teachers\TeacherSheet;
use App\Services\Teachers\TimetableService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TimetablePagesController extends Controller
{
    public function __construct(private readonly TimetableService $timetable) {}

    public function classes(Request $request): View
    {
        return view('teachers.classes', ['boot' => $this->boot($request) + [
            'studyYears' => StudyYear::query()->orderBy('level_order')->get(['id', 'name']),
            'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'genders' => config('teachers.class_genders'),
        ]]);
    }

    public function timetable(Request $request): View
    {
        return view('teachers.timetable', ['boot' => $this->boot($request) + [
            'view' => $request->query('view') === 'teacher' ? 'teacher' : 'class',
            'targetId' => (int) $request->query('id') ?: null,
        ]]);
    }

    public function print(Request $request): View
    {
        $data = $request->validate([
            'view' => ['required', 'in:class,teacher,branch'], 'id' => ['required_unless:view,branch', 'integer'],
            'date' => ['nullable', 'date_format:Y-m-d'], 'branch_id' => ['nullable', 'integer'], 'year_id' => ['nullable', 'integer'],
        ]);
        $user = $request->user();
        $date = $data['date'] ?? null;
        $branchId = TeacherAccess::branchFilter($user, $data['branch_id'] ?? null);

        if ($data['view'] === 'branch') {
            abort_if($branchId === null, 404);
            $year = TeacherAccess::year($data['year_id'] ?? null);
            $title = 'جداول الحصص';
            $sheets = array_map(fn (array $week) => ['label' => $this->classLabel($week['class'])] + $week, $this->timetable->branchWeeks($branchId, $year, $date));
        } elseif ($data['view'] === 'class') {
            $class = TeachingClass::query()->with(['studyYear', 'academicYear'])->findOrFail($data['id']);
            $year = $class->academicYear;
            $branchId = (int) $class->branch_id;
            $title = 'الجدول الأسبوعي للفصل';
            $sheets = [['label' => $this->classLabel($class)] + $this->timetable->week($user, 'class', $class->id, null, null, $date)];
        } else {
            $teacher = Teacher::query()->findOrFail($data['id']);
            $year = TeacherAccess::year($data['year_id'] ?? null);
            $title = 'الجدول الأسبوعي للمعلم';
            $sheets = [['label' => 'المعلم: ' . $teacher->full_name] + $this->timetable->week($user, 'teacher', $teacher->id, $branchId, $year->id, $date)];
        }

        return view('teachers.print.timetable', ['p' => TeacherSheet::payload($user, $title, $branchId, [
            'view' => $data['view'], 'year' => $year->name, 'date' => $date, 'sheets' => $sheets,
        ], landscape: true)]);
    }

    private function classLabel(TeachingClass $class): string
    {
        return 'الفصل: ' . $class->name . ' - ' . $class->studyYear?->name;
    }

    private function boot(Request $request): array
    {
        $user = $request->user();
        $branches = TeacherAccess::branches($user);

        return [
            'branches' => $branches,
            'branchId' => TeacherAccess::branchFilter($user, $request->query('branch_id')) ?? $branches->first()?->id,
            'years' => AcademicYear::query()->selectable()->orderByDesc('id')->get(['id', 'name']),
            'yearId' => (int) TeacherAccess::year($request->query('year_id'))->id,
            'canManage' => $user->hasPermission('teachers.timetable.manage'),
        ];
    }
}
