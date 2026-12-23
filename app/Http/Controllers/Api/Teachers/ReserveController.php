<?php

namespace App\Http\Controllers\Api\Teachers;

use App\Http\Controllers\Controller;
use App\Services\Teachers\SubstitutionService;
use App\Services\Teachers\TeacherAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReserveController extends Controller
{
    public function __construct(private readonly SubstitutionService $service) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['branch_id' => ['nullable', 'integer'], 'year_id' => ['nullable', 'integer']], [], ['branch_id' => 'الفرع', 'year_id' => 'العام الدراسي']);
        $branchId = TeacherAccess::requireBranch($request->user(), $data['branch_id'] ?? null);

        return $this->ok('جدول الاحتياط.', $this->service->reserves($branchId, TeacherAccess::year($data['year_id'] ?? null), $request->user()));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer'], 'teacher_id' => ['required', 'integer'],
            'weekday' => ['required', 'integer', 'between:0,6'], 'period_id' => ['required', 'integer'],
        ], [], ['branch_id' => 'الفرع', 'teacher_id' => 'المعلم', 'weekday' => 'اليوم', 'period_id' => 'الحصة']);
        $duty = $this->service->addReserve(
            TeacherAccess::requireBranch($request->user(), $data['branch_id'] ?? null),
            (int) $data['teacher_id'], (int) $data['weekday'], (int) $data['period_id'], $request->user(),
        );

        return $this->ok('أضيف المعلم إلى الاحتياط.', ['id' => $duty->id]);
    }

    public function end(Request $request, int $id): JsonResponse
    {
        $this->service->endReserve($id, $request->user());

        return $this->ok('أُنهي الاحتياط.', ['id' => $id]);
    }

    private function ok(string $message, mixed $data): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data]);
    }
}
