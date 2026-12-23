<?php

namespace App\Http\Controllers\Api\Teachers;

use App\Http\Controllers\Controller;
use App\Models\Teachers\TeachingAssignment;
use App\Models\Teachers\TeachingClass;
use App\Models\Teachers\TimetableEntry;
use App\Services\Teachers\TimetableService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TimetableController extends Controller
{
    use AnswersTimetable;

    private const NAMES = [
        'view' => 'طريقة العرض', 'id' => 'الفصل أو المعلم', 'date' => 'التاريخ', 'branch_id' => 'الفرع', 'year_id' => 'العام الدراسي',
        'class_id' => 'الفصل', 'assignment_id' => 'الإسناد', 'weekday' => 'اليوم', 'period_id' => 'الحصة',
    ];

    public function __construct(private readonly TimetableService $timetable) {}

    public function show(Request $request): JsonResponse
    {
        $data = $this->check($request, [
            'view' => ['required', 'in:class,teacher'], 'id' => ['required', 'integer'], 'date' => ['nullable', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer'], 'year_id' => ['nullable', 'integer'],
        ], self::NAMES);

        return $this->ok('', $this->timetable->week($request->user(), $data['view'], (int) $data['id'], $data['branch_id'] ?? null, $data['year_id'] ?? null, $data['date'] ?? null));
    }

    public function slotOptions(Request $request): JsonResponse
    {
        $data = $this->check($request, [
            'class_id' => ['required', 'integer'], 'weekday' => ['required', 'integer', 'between:0,6'], 'period_id' => ['required', 'integer'],
        ], self::NAMES);
        $class = TeachingClass::query()->findOrFail($data['class_id']);

        return $this->ok('', ['items' => $this->timetable->slotOptions($class, (int) $data['weekday'], (int) $data['period_id'])]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->check($request, [
            'assignment_id' => ['required', 'integer'], 'weekday' => ['required', 'integer', 'between:0,6'], 'period_id' => ['required', 'integer'],
        ], self::NAMES);
        $assignment = TeachingAssignment::query()->findOrFail($data['assignment_id']);
        $entry = $this->timetable->add($request->user(), $assignment, (int) $data['weekday'], (int) $data['period_id']);

        return $this->ok('أُضيفت الحصة.', ['id' => $entry->id, 'valid_from' => $entry->valid_from->toDateString()], 201);
    }

    public function end(Request $request, int $id): JsonResponse
    {
        $entry = TimetableEntry::query()->findOrFail($id);
        $this->timetable->end($request->user(), $entry);

        return $this->ok('أُنهيت الحصة.', ['id' => $entry->id]);
    }
}
