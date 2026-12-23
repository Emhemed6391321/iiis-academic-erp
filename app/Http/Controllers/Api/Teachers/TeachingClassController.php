<?php

namespace App\Http\Controllers\Api\Teachers;

use App\Http\Controllers\Controller;
use App\Models\Teachers\TeachingClass;
use App\Services\Teachers\TeacherAccess;
use App\Services\Teachers\TimetableService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TeachingClassController extends Controller
{
    use AnswersTimetable;

    public function __construct(private readonly TimetableService $timetable) {}

    public function index(Request $request): JsonResponse
    {
        $branchId = TeacherAccess::requireBranch($request->user(), $request->query('branch_id'));
        $year = TeacherAccess::year($request->query('year_id'));

        return $this->ok('', [
            'items' => $this->timetable->classes($branchId, (int) $year->id),
            'can_manage' => $request->user()->hasPermission('teachers.timetable.manage') && ! $year->is_locked,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->input($request);
        $branchId = TeacherAccess::requireBranch($request->user(), $request->input('branch_id'));
        $class = $this->timetable->saveClass($request->user(), null, $data, $branchId);

        return $this->ok('أُضيف الفصل.', ['id' => $class->id], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $class = TeachingClass::query()->findOrFail($id);
        $this->timetable->saveClass($request->user(), $class, $this->input($request));

        return $this->ok('حُفظت بيانات الفصل.', ['id' => $class->id]);
    }

    private function input(Request $request): array
    {
        return $this->check($request, [
            'year_id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'max:60'],
            'study_year_id' => ['required', 'integer', 'exists:study_years,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'gender_type' => ['required', Rule::in(array_keys(config('teachers.class_genders')))],
            'room' => ['nullable', 'string', 'max:80'],
            'is_active' => ['sometimes', 'boolean'],
        ], [
            'name' => 'اسم الفصل', 'study_year_id' => 'السنة الدراسية', 'department_id' => 'الشعبة', 'gender_type' => 'نوع الفصل',
            'room' => 'القاعة', 'is_active' => 'حالة الفصل', 'year_id' => 'العام الدراسي',
        ]);
    }
}
