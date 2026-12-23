<?php

namespace App\Http\Controllers\Api\Teachers;

use App\Http\Controllers\Controller;
use App\Models\Teachers\TeacherMovement;
use App\Services\Teachers\TeacherMovementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** contracts/api.md section B. A movement of two other branches is a 404 (TeacherMovementScope). */
class MovementController extends Controller
{
    private const ATTRIBUTES = [
        'type' => 'نوع الطلب', 'teacher_id' => 'المعلم', 'identity_number' => 'رقم الهوية', 'to_branch_id' => 'الفرع المطلوب',
        'from_branch_id' => 'الفرع المكلف فيه', 'reason' => 'السبب', 'direct' => 'التنفيذ المباشر', 'decision' => 'القرار', 'notes' => 'الملاحظات',
        'status' => 'الحالة', 'q' => 'البحث', 'page' => 'الصفحة', 'box' => 'القائمة', 'branch_id' => 'الفرع',
    ];

    private const MESSAGES = ['reason.min' => 'اكتب سبباً لا يقل عن :min أحرف.', 'notes.required_if' => 'اكتب سبب الرفض.'];

    public function __construct(private readonly TeacherMovementService $movements) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(config('teachers.movement_statuses')))],
            'type' => ['nullable', Rule::in(array_keys(config('teachers.movement_types')))],
            'q' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'min:1'], 'box' => ['nullable', 'in:todo,open,all'],
            'branch_id' => ['nullable', 'integer'],
        ], self::MESSAGES, self::ATTRIBUTES);

        return $this->ok('', $this->movements->list($request->user(), $filters));
    }

    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate(['identity_number' => ['required', 'string', 'max:30']], self::MESSAGES, self::ATTRIBUTES);

        return $this->ok('', $this->movements->lookup($request->user(), $data['identity_number']));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(config('teachers.movement_types')))],
            'teacher_id' => ['nullable', 'integer'],
            'identity_number' => ['nullable', 'string', 'max:30'],
            'to_branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('is_active', true)],
            'from_branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'reason' => ['required', 'string', 'min:' . config('audit.min_reason_length'), 'max:1000'],
            'direct' => ['nullable', 'boolean'], // the server decides it from the user
        ], self::MESSAGES, self::ATTRIBUTES);
        $movement = $this->movements->request($request->user(), $data);

        return $this->done($request, $movement, $movement->is_direct
            ? 'نُفذ الطلب برقم ' . $movement->movement_number . '.'
            : 'قُدم الطلب برقم ' . $movement->movement_number . ' وينتظر قرار الإدارة العامة.', 201);
    }

    public function decide(Request $request, int $id): JsonResponse
    {
        TeacherMovement::query()->findOrFail($id);
        [$approve, $notes] = $this->decision($request);
        $movement = $this->movements->decide($request->user(), $id, $approve, $notes);

        return $this->done($request, $movement, match ($movement->status) {
            TeacherMovement::PENDING_RECEIVER => 'اعتُمد الطلب وينتظر قبول الفرع المستقبل.',
            TeacherMovement::COMPLETED => 'اعتُمد الطلب ونُفذ.',
            default => 'رُفض الطلب.',
        });
    }

    public function receive(Request $request, int $id): JsonResponse
    {
        TeacherMovement::query()->findOrFail($id);
        [$accept, $notes] = $this->decision($request);
        $this->movements->receive($request->user(), $id, $accept, $notes);

        return $this->done($request, TeacherMovement::query()->findOrFail($id), $accept ? 'قُبل المعلم ونُفذ النقل.' : 'رُفض استقبال المعلم.');
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        TeacherMovement::query()->findOrFail($id);
        $data = $request->validate(['reason' => ['required', 'string', 'min:' . config('audit.min_reason_length'), 'max:1000']], self::MESSAGES, self::ATTRIBUTES);

        return $this->done($request, $this->movements->cancel($request->user(), $id, $data['reason']), 'أُلغي الطلب.');
    }

    /** @return array{0: bool, 1: ?string} */
    private function decision(Request $request): array
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'notes' => ['nullable', 'required_if:decision,reject', 'string', 'max:1000'],
        ], self::MESSAGES, self::ATTRIBUTES);

        return [$data['decision'] === 'approve', $data['notes'] ?? null];
    }

    /** The movement as a list row, with the dialog's postings, which a completed movement changes. */
    private function done(Request $request, TeacherMovement $movement, string $message, int $status = 200): JsonResponse
    {
        $movement->load(['teacher', 'fromBranch', 'toBranch']);

        return $this->ok($message, $this->movements->present($request->user(), collect([$movement]))[0] + [
            'postings' => $this->movements->postingOptions($request->user()),
        ], $status);
    }

    private function ok(string $message, array $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data], $status);
    }
}
