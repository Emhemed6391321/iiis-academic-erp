<?php

namespace App\Http\Controllers\Api\Teachers;

use App\Http\Controllers\Controller;
use App\Services\Teachers\SubstitutionService;
use App\Services\Teachers\TeacherAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AttendanceController extends Controller
{
    private const NAMES = [
        'branch_id' => 'الفرع', 'date' => 'التاريخ', 'month' => 'الشهر', 'items' => 'قائمة الحضور', 'items.*.teacher_id' => 'المعلم',
        'items.*.status' => 'الحالة', 'items.*.late_minutes' => 'دقائق التأخير', 'items.*.notes' => 'الملاحظات',
    ];

    public function __construct(private readonly SubstitutionService $service) {}

    public function day(Request $request): JsonResponse
    {
        $data = $request->validate(['branch_id' => ['nullable', 'integer'], 'date' => ['nullable', 'date_format:Y-m-d']], [], self::NAMES);
        $branchId = TeacherAccess::requireBranch($request->user(), $data['branch_id'] ?? null);

        return $this->ok('حضور اليوم.', $this->service->attendanceDay($branchId, $data['date'] ?? now()->toDateString()));
    }

    public function save(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            'items' => ['required', 'array', 'max:500'],
            'items.*.teacher_id' => ['required', 'integer', 'distinct'],
            'items.*.status' => ['required', Rule::in(array_keys(config('teachers.attendance_statuses')))],
            'items.*.late_minutes' => ['nullable', 'integer', 'between:0,600'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
        ], [], self::NAMES);
        $branchId = TeacherAccess::requireBranch($request->user(), $data['branch_id'] ?? null);
        $changed = $this->service->saveAttendance($branchId, $data['date'], $data['items'], $request->user());

        return $this->ok($changed ? 'حُفظ الحضور.' : 'لا يوجد تغيير.', ['changed' => $changed]);
    }

    public function month(Request $request): JsonResponse
    {
        $data = $request->validate(['branch_id' => ['nullable', 'integer'], 'month' => ['nullable', 'date_format:Y-m']], [], self::NAMES);
        $branchId = TeacherAccess::requireBranch($request->user(), $data['branch_id'] ?? null);

        return $this->ok('حضور الشهر.', $this->service->attendanceMonth($branchId, $data['month'] ?? now()->format('Y-m')));
    }

    private function ok(string $message, mixed $data): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data]);
    }
}
