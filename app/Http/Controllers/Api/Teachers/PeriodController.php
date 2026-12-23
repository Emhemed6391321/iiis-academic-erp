<?php

namespace App\Http\Controllers\Api\Teachers;

use App\Http\Controllers\Controller;
use App\Services\Teachers\TeacherAccess;
use App\Services\Teachers\TimetableService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PeriodController extends Controller
{
    use AnswersTimetable;

    public function __construct(private readonly TimetableService $timetable) {}

    public function index(Request $request): JsonResponse
    {
        return $this->answer($request, TeacherAccess::requireBranch($request->user(), $request->query('branch_id')), '');
    }

    public function update(Request $request): JsonResponse
    {
        $data = $this->check($request, [
            'items' => ['required', 'array', 'min:1', 'max:12'],
            'items.*.period_no' => ['required', 'integer', 'between:1,12', 'distinct'],
            'items.*.start_time' => ['required', 'date_format:H:i'],
            'items.*.end_time' => ['required', 'date_format:H:i'],
            'items.*.is_active' => ['required', 'boolean'],
        ], [
            'items' => 'قائمة الحصص', 'items.*.period_no' => 'رقم الحصة', 'items.*.start_time' => 'وقت البداية',
            'items.*.end_time' => 'وقت النهاية', 'items.*.is_active' => 'حالة الحصة',
        ]);
        $branchId = TeacherAccess::requireBranch($request->user(), $request->input('branch_id'));
        $this->timetable->savePeriods($request->user(), $branchId, $data['items']);

        return $this->answer($request, $branchId, 'حُفظت أوقات الحصص.');
    }

    private function answer(Request $request, int $branchId, string $message): JsonResponse
    {
        return $this->ok($message, ['items' => $this->timetable->periods($branchId), 'can_manage' => $request->user()->hasPermission('teachers.timetable.manage')]);
    }
}
