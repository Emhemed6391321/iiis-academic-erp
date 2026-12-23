<?php

namespace App\Http\Controllers\Api\Teachers;

use App\Http\Controllers\Controller;
use App\Models\Teachers\TeachingAssignment;
use App\Models\Teachers\TeachingClass;
use App\Services\Teachers\TeacherAccess;
use App\Services\Teachers\TimetableService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AssignmentController extends Controller
{
    use AnswersTimetable;

    private const NAMES = [
        'teaching_class_id' => 'الفصل', 'course_id' => 'المقرر', 'teacher_id' => 'المعلم', 'weekly_periods' => 'عدد الحصص في الأسبوع',
        'reason' => 'السبب', 'branch_id' => 'الفرع', 'year_id' => 'العام الدراسي', 'class_id' => 'الفصل',
    ];

    public function __construct(private readonly TimetableService $timetable) {}

    public function index(Request $request): JsonResponse
    {
        $data = $this->check($request, [
            'branch_id' => ['nullable', 'integer'], 'year_id' => ['nullable', 'integer'], 'class_id' => ['nullable', 'integer'], 'teacher_id' => ['nullable', 'integer'],
        ], self::NAMES);
        $class = isset($data['class_id']) ? TeachingClass::query()->findOrFail($data['class_id']) : null;
        $year = TeacherAccess::year($class ? $class->academic_year_id : ($data['year_id'] ?? null));
        $branchId = $class ? (int) $class->branch_id : TeacherAccess::branchFilter($request->user(), $data['branch_id'] ?? null);

        return $this->ok('', [
            'items' => $this->timetable->assignments($branchId, (int) $year->id, $class?->id, isset($data['teacher_id']) ? (int) $data['teacher_id'] : null),
            'courses' => $class ? $this->timetable->courses($class)->all() : [],
            'can_manage' => $request->user()->hasPermission('teachers.timetable.manage') && ! $year->is_locked,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->check($request, [
            'teaching_class_id' => ['required', 'integer'], 'course_id' => ['required', 'integer'], 'teacher_id' => ['required', 'integer'],
            'weekly_periods' => ['required', 'integer', 'between:1,40'],
        ], self::NAMES);
        $class = TeachingClass::query()->findOrFail($data['teaching_class_id']);
        $assignment = $this->timetable->assign($request->user(), $class, (int) $data['course_id'], (int) $data['teacher_id'], (int) $data['weekly_periods']);

        return $this->ok('أُسند المقرر إلى المعلم.', ['id' => $assignment->id], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $assignment = TeachingAssignment::query()->findOrFail($id);
        $data = $this->check($request, ['weekly_periods' => ['required', 'integer', 'between:1,40']], self::NAMES);
        $this->timetable->setWeekly($request->user(), $assignment, (int) $data['weekly_periods']);

        return $this->ok('حُفظ عدد الحصص.', ['id' => $assignment->id]);
    }

    public function end(Request $request, int $id): JsonResponse
    {
        $assignment = TeachingAssignment::query()->findOrFail($id);
        $data = $this->check($request, ['reason' => ['required', 'string', 'min:5', 'max:500']], self::NAMES);
        $this->timetable->endAssignment($request->user(), $assignment, $data['reason']);

        return $this->ok('أُنهي الإسناد وحصصه.', ['id' => $assignment->id]);
    }

    public function replace(Request $request, int $id): JsonResponse
    {
        $assignment = TeachingAssignment::query()->findOrFail($id);
        $data = $this->check($request, ['teacher_id' => ['required', 'integer'], 'reason' => ['required', 'string', 'min:5', 'max:500']], self::NAMES);
        $new = $this->timetable->replace($request->user(), $assignment, (int) $data['teacher_id'], $data['reason']);

        return $this->ok('استُبدل المعلم ونُقلت حصصه.', ['id' => $new->id]);
    }
}
