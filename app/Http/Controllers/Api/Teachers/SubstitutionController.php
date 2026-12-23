<?php

namespace App\Http\Controllers\Api\Teachers;

use App\Http\Controllers\Controller;
use App\Services\Teachers\SubstitutionService;
use App\Services\Teachers\TeacherAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SubstitutionController extends Controller
{
    private const NAMES = [
        'branch_id' => 'الفرع', 'date' => 'التاريخ', 'entry_id' => 'الحصة', 'teacher_id' => 'المعلم البديل', 'status' => 'الحالة', 'notes' => 'الملاحظات',
    ];

    public function __construct(private readonly SubstitutionService $service) {}

    public function day(Request $request): JsonResponse
    {
        $data = $request->validate(['branch_id' => ['nullable', 'integer'], 'date' => ['nullable', 'date_format:Y-m-d']], [], self::NAMES);
        $branchId = TeacherAccess::requireBranch($request->user(), $data['branch_id'] ?? null);

        return $this->ok('حصص الاحتياط.', $this->service->substitutionDay($branchId, $data['date'] ?? now()->toDateString()));
    }

    public function candidates(Request $request): JsonResponse
    {
        $data = $request->validate(['entry_id' => ['required', 'integer'], 'date' => ['required', 'date_format:Y-m-d']], [], self::NAMES);

        return $this->ok('المعلمون المتاحون.', ['items' => $this->service->candidates((int) $data['entry_id'], $data['date'])]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'entry_id' => ['required', 'integer'], 'date' => ['required', 'date_format:Y-m-d'],
            'teacher_id' => ['required', 'integer'], 'notes' => ['nullable', 'string', 'max:500'],
        ], [], self::NAMES);
        $row = $this->service->assign((int) $data['entry_id'], $data['date'], (int) $data['teacher_id'], $data['notes'] ?? null, $request->user());

        return $this->ok('كُلف المعلم البديل.', ['id' => $row->id]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(config('teachers.substitution_statuses')))], 'notes' => ['nullable', 'string', 'max:500'],
        ], [], self::NAMES);
        $this->service->updateSubstitution($id, $data, $request->user());

        return $this->ok($data['status'] === 'CANCELLED' ? 'أُلغي التكليف.' : 'حُفظ التكليف.', ['id' => $id]);
    }

    private function ok(string $message, mixed $data): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data]);
    }
}
