<?php

namespace App\Http\Controllers\Tasks;

use App\Http\Controllers\Controller;
use App\Models\BranchNotice;
use App\Models\StaffTask;
use App\Models\User;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Teachers\TeacherAccess;
use App\Support\Database\BusyRetry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** The task boards of the staff (contract item 4). A task is never deleted: it is cancelled with a reason. */
class TaskController extends Controller
{
    private const DONE_DAYS = 30;

    public function __construct(private readonly AuditLedger $audit) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $board = $this->board($request);
        $all = $request->boolean('all');
        $tasks = StaffTask::query()->where('branch_id', $board)->with(['assignee', 'creator'])->whereIn('status', array_keys(StaffTask::COLUMNS))
            ->when(! $all, fn ($q) => $q->where(fn ($q) => $q->where('status', '!=', 'DONE')->orWhere('moved_at', '>=', now()->subDays(self::DONE_DAYS))))
            ->orderByDesc('urgent')->orderByRaw('due_date is null, due_date')->orderBy('id')->get();

        return view('tasks.index', [
            'board' => $board, 'branches' => TeacherAccess::branches($user), 'all' => $all, 'days' => self::DONE_DAYS,
            'manage' => $user->hasPermission('tasks.manage'), 'staff' => $user->hasPermission('tasks.manage') ? $this->staff($board) : collect(),
            'cards' => $tasks->map(fn (StaffTask $t) => [
                'id' => $t->id, 'title' => $t->title, 'details' => (string) $t->details, 'status' => $t->status, 'urgent' => $t->urgent, 'due_date' => $t->due_date?->format('Y-m-d') ?? '',
                'late' => $t->due_date !== null && $t->status !== 'DONE' && $t->due_date->lt(today()), 'assignee_id' => (string) $t->assignee_id, 'assignee' => $t->assignee?->name,
                'creator' => $t->creator?->name, 'from_hq' => $t->from_hq, 'mine' => $t->assignee_id === $user->id, 'targets' => $t->targetsFor($user), 'locked' => $this->locked($t, $user),
            ])->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        $board = $this->board($request);
        $data = $this->validated($request, $board) + ['branch_id' => $board, 'created_by' => $user->id, 'from_hq' => $user->hasGlobalAccessScope(), 'moved_at' => now()];
        $this->write(function () use ($data, $user) {
            $task = StaffTask::create($data);
            $this->record('TASK_CREATED', $task, $user, 'إضافة مهمة: ' . $task->title, null, $task->only(['title', 'assignee_id', 'due_date', 'urgent']));
            if ($task->branch_id !== null && $task->from_hq) {
                BranchNotice::notify($task->branch_id, 'مهمة جديدة من الإدارة العامة', $task->title);
            }
        });

        return $this->done($board, 'أضيفت المهمة.');
    }

    public function update(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        $task = StaffTask::query()->seenBy($user)->where('status', '!=', 'CANCELLED')->findOrFail($id);
        // of a task of the administration the branch chooses only who does it
        $data = $this->locked($task, $user) ? $request->validate($this->assigneeRule($task->branch_id), [], ['assignee_id' => 'المكلف']) : $this->validated($request, $task->branch_id);
        $this->write(function () use ($task, $data, $user) {
            $old = $task->only(array_keys($data));
            $task->update($data);
            $this->record('TASK_UPDATED', $task, $user, 'تعديل مهمة: ' . $task->title, $old, $task->only(array_keys($data)));
        });

        return $this->done($task->branch_id, 'حُفظ التعديل.');
    }

    public function move(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['from' => ['required', 'string'], 'to' => ['required', Rule::in(array_keys(StaffTask::COLUMNS))]]);
        $user = $request->user();
        $this->write(function () use ($id, $data, $user) {
            $task = StaffTask::query()->seenBy($user)->findOrFail($id);
            abort_unless(in_array($data['to'], $task->targetsFor($user), true), 403, 'لا يمكنك نقل هذه المهمة إلى هذا العمود.');
            if ($task->status !== $data['from']) {
                throw ValidationException::withMessages(['task' => 'نقل شخص آخر هذه المهمة. حدّث الصفحة.']);
            }
            if ($data['to'] !== $data['from']) {
                $task->update(['status' => $data['to'], 'moved_at' => now()]);
                $this->record('TASK_MOVED', $task, $user, "نقل مهمة إلى «" . StaffTask::COLUMNS[$data['to']] . "»: {$task->title}", ['status' => $data['from']], ['status' => $data['to']]);
            }
        });

        return response()->json(['success' => true]);
    }

    public function cancel(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        $task = StaffTask::query()->seenBy($user)->where('status', '!=', 'CANCELLED')->findOrFail($id);
        abort_if($this->locked($task, $user), 403, 'هذه مهمة من الإدارة العامة، ولا يلغيها الفرع.');
        $reason = $request->validate(['cancel_reason' => ['required', 'string', 'min:5', 'max:250']], [], ['cancel_reason' => 'سبب الإلغاء'])['cancel_reason'];
        $this->write(function () use ($task, $reason, $user) {
            $old = $task->only('status');
            $task->update(['status' => 'CANCELLED', 'cancel_reason' => $reason, 'moved_at' => now()]);
            $this->record('TASK_CANCELLED', $task, $user, 'إلغاء مهمة: ' . $task->title, $old, ['status' => 'CANCELLED'], $reason);
        });

        return $this->done($task->branch_id, 'أُلغيت المهمة.');
    }

    // ------------------------------------------------------------------ helpers

    private function locked(StaffTask $task, User $user): bool
    {
        return $task->from_hq && ! $user->hasGlobalAccessScope();
    }

    /** A branch account its own board; an account of the administration the one it chose, null = the administration's. */
    private function board(Request $request): ?int
    {
        $request->validate(['branch_id' => ['nullable', 'integer', 'exists:branches,id']], [], ['branch_id' => 'اللوحة']);

        return TeacherAccess::branchFilter($request->user(), $request->input('branch_id'));
    }

    /** Who a task of the board can be given to. */
    private function staff(?int $board): Collection
    {
        return User::query()->where('is_active', true)->with('role:id,display_name')
            ->when($board, fn ($q) => $q->where('branch_id', $board))->whereHas('role', fn ($q) => $q->where('scope_type', $board ? '!=' : '=', 'GLOBAL_SCOPE'))
            ->orderBy('name')->get(['id', 'name', 'role_id']);
    }

    private function assigneeRule(?int $board): array
    {
        return ['assignee_id' => ['nullable', 'integer', Rule::in($this->staff($board)->pluck('id'))]];
    }

    private function validated(Request $request, ?int $board): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'], 'details' => ['nullable', 'string', 'max:2000'], 'due_date' => ['nullable', 'date_format:Y-m-d'],
        ] + $this->assigneeRule($board), [], ['title' => 'المهمة', 'details' => 'التفاصيل', 'due_date' => 'الموعد', 'assignee_id' => 'المكلف']);

        return ['urgent' => $request->boolean('urgent')] + $data;
    }

    private function write(\Closure $work): void
    {
        BusyRetry::run(fn () => DB::transaction($work));
    }

    private function done(?int $board, string $message): JsonResponse|RedirectResponse
    {
        $url = '/tasks' . ($board && request()->user()->hasGlobalAccessScope() ? '?branch_id=' . $board : '');

        return request()->expectsJson() ? response()->json(['success' => true, 'message' => $message, 'url' => $url]) : redirect($url)->with('notice', $message);
    }

    private function record(string $event, StaffTask $task, User $user, string $description, ?array $old, ?array $new, ?string $reason = null): void
    {
        $this->audit->record(new AuditRecord(eventType: $event, entityType: 'staff_task', entityId: $task->id, old: $old, new: $new, reason: $reason, actorId: (int) $user->id, branchId: $task->branch_id, description: $description));
    }
}
