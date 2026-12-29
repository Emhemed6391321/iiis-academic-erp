<?php

namespace App\Services\Teachers;

use App\Exceptions\Teachers\TeachersException;
use App\Models\Teachers\Teacher;
use App\Models\Teachers\TeacherMovement;
use App\Models\Teachers\TeacherPosting;
use App\Models\Teachers\TimetableEntry;
use App\Models\User;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Safety\SerialNumberAllocator;
use App\Support\InstituteClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Transfers and additional branches of a teacher. A request changes nothing until it is completed; the change of branches itself goes
 * through TeacherPostingService. Teachers are read without the branch scope only where the contract allows it: by identity number, and
 * by the teacher_id of a movement the user already sees.
 */
class TeacherMovementService
{
    public function __construct(private readonly TeacherPostingService $postings, private readonly SerialNumberAllocator $serials) {}

    /** The general administration decides, and its own movements are completed at once. */
    public static function isCentral(User $user): bool
    {
        return $user->hasGlobalAccessScope() && $user->hasPermission('teachers.transfers.decide');
    }

    public static function canRequest(User $user): bool
    {
        return self::isCentral($user) || (! $user->hasGlobalAccessScope() && $user->hasPermission('teachers.transfers.request'));
    }

    /** @param array<string, mixed> $filters */
    public function list(User $user, array $filters): array
    {
        $query = TeacherMovement::query()->with(['teacher', 'fromBranch', 'toBranch'])
            ->when($filters['status'] ?? null, fn (Builder $q, $v) => $q->where('status', $v))
            ->when($filters['type'] ?? null, fn (Builder $q, $v) => $q->where('type', $v))
            // either side; the model scope already limits a branch user to its own movements
            ->when($filters['branch_id'] ?? null, fn (Builder $q, $v) => $q->where(fn (Builder $w) => $w->where('from_branch_id', $v)->orWhere('to_branch_id', $v)));

        $box = $filters['box'] ?? 'all';
        if ($box === 'open') {
            $query->whereIn('status', TeacherMovement::OPEN);
        } elseif ($box === 'todo') {
            if (self::isCentral($user)) {
                $query->where('status', TeacherMovement::PENDING_CENTRAL);
            } else {
                $query->where('status', TeacherMovement::PENDING_RECEIVER)->where('to_branch_id', $user->branch_id ?? -1);
            }
        }

        if (filled($filters['q'] ?? null)) {
            $term = '%' . addcslashes(trim($filters['q']), '\\%_') . '%';
            $query->where(fn (Builder $w) => $w->whereLike('movement_number', $term)
                ->orWhere(fn (Builder $named) => $named->teacherShownTo($user)
                    ->whereHas('teacher', fn (Builder $t) => $t->where(fn (Builder $n) => $n->whereLike('full_name', $term)->orWhereLike('file_number', $term)))));
        }

        $page = $query->orderByDesc('id')->paginate(25, ['*'], 'page', (int) ($filters['page'] ?? 1));

        return ['items' => $this->present($user, collect($page->items())), 'total' => $page->total(), 'page' => $page->currentPage(), 'pages' => $page->lastPage()];
    }

    /**
     * @param  Collection<int, TeacherMovement>  $movements
     * @return array<int, array<string, mixed>>
     */
    public function present(User $user, Collection $movements): array
    {
        $names = User::query()->whereKey($movements->flatMap(fn ($m) => [$m->requested_by, $m->central_by, $m->receiver_by, $m->cancelled_by])->filter()->unique()->all())
            ->pluck('name', 'id');
        $lessons = $this->lessonCounts($movements->pluck('teacher_id')->all());
        $visible = TeacherMovement::visibleTeacherIds($movements->pluck('teacher_id'));
        $central = self::isCentral($user);
        $branchId = $user->hasGlobalAccessScope() ? null : (int) $user->branch_id;
        $requests = $user->hasPermission('teachers.transfers.request');
        $at = fn ($date) => InstituteClock::show($date);

        return $movements->map(function (TeacherMovement $m) use ($user, $visible, $names, $lessons, $central, $branchId, $requests, $at) {
            $hidden = $m->hidesTeacherFrom($user, $visible);
            $open = in_array($m->status, TeacherMovement::OPEN, true);
            // a new additional posting stops nothing
            $stops = $open && $m->type !== TeacherMovement::ADDITIONAL;

            return [
                'id' => $m->id, 'number' => $m->movement_number,
                'teacher' => [
                    'id' => $m->teacher_id, 'full_name' => $hidden ? TeacherMovement::HIDDEN_NAME : $m->teacher->full_name,
                    'file_number' => $hidden ? '' : $m->teacher->file_number,
                ],
                'type' => $m->type, 'type_label' => config('teachers.movement_types')[$m->type] ?? $m->type,
                'from_branch_id' => (int) $m->from_branch_id, 'from_branch' => $m->fromBranch?->name,
                'to_branch_id' => (int) $m->to_branch_id, 'to_branch' => $m->toBranch?->name,
                'status' => $m->status, 'status_label' => config('teachers.movement_statuses')[$m->status] ?? $m->status,
                'reason' => $m->reason, 'is_direct' => $m->is_direct,
                'requested_by' => $names[$m->requested_by] ?? null, 'requested_at' => $at($m->created_at),
                'central_by' => $names[$m->central_by] ?? null, 'central_at' => $at($m->central_at), 'central_notes' => $m->central_notes,
                'receiver_by' => $names[$m->receiver_by] ?? null, 'receiver_at' => $at($m->receiver_at), 'receiver_notes' => $m->receiver_notes,
                'cancelled_by' => $names[$m->cancelled_by] ?? null, 'cancelled_at' => $at($m->cancelled_at), 'cancel_reason' => $m->cancel_reason,
                'effective_on' => $m->effective_on?->toDateString(),
                'open_lessons' => $stops ? (int) ($lessons[$m->teacher_id . ':' . $m->from_branch_id] ?? 0) : 0,
                'can' => [
                    'decide' => $central && $m->status === TeacherMovement::PENDING_CENTRAL,
                    'receive' => $requests && $branchId === (int) $m->to_branch_id && $m->status === TeacherMovement::PENDING_RECEIVER,
                    'cancel' => $open && ($central || ($requests && $branchId !== null && $branchId === (int) $m->requesting_branch_id
                        && $m->status === TeacherMovement::PENDING_CENTRAL)),
                ],
            ];
        })->values()->all();
    }

    /**
     * The postings the request dialog chooses from: a branch acts on its own teachers (transfer) and on the additional postings it
     * holds or its teachers hold elsewhere (ending); the general administration on all of them.
     *
     * @return array<int, array<string, mixed>>
     */
    public function postingOptions(User $user): array
    {
        if (! self::canRequest($user)) {
            return [];
        }
        $branchId = self::isCentral($user) ? null : (int) $user->branch_id;
        $postings = TeacherPosting::query()->where('active_slot', 1)
            ->whereHas('teacher', fn (Builder $t) => $t->where('status', Teacher::ACTIVE))
            ->with(['teacher:id,full_name,file_number,branch_id', 'branch:id,name'])->get()
            ->filter(fn (TeacherPosting $p) => $branchId === null || (int) $p->branch_id === $branchId
                || (! $p->is_primary && (int) $p->teacher->branch_id === $branchId));
        $lessons = $this->lessonCounts($postings->pluck('teacher_id')->all());

        return $postings->map(fn (TeacherPosting $p) => [
            'key' => $p->teacher_id . ':' . $p->branch_id,
            'teacher_id' => (int) $p->teacher_id, 'name' => $p->teacher->full_name, 'file_number' => $p->teacher->file_number,
            'branch_id' => (int) $p->branch_id, 'branch' => $p->branch?->name, 'primary' => $p->is_primary,
            'lessons' => (int) ($lessons[$p->teacher_id . ':' . $p->branch_id] ?? 0),
        ])->sortBy('name')->values()->all();
    }

    /** Exact identity number, any branch: a branch user learns only whether it may ask, never who the teacher is. */
    public function lookup(User $user, string $identity): array
    {
        $teacher = $this->byIdentity($identity);
        $out = [
            'found' => (bool) $teacher,
            'already_here' => $teacher && ! $user->hasGlobalAccessScope() && $this->postings->openIn($teacher, (int) $user->branch_id) !== null,
            'open_request' => $teacher && $this->hasOpenRequest((int) $teacher->id),
        ];
        if ($user->hasGlobalAccessScope()) {
            $out += ['teacher_id' => $teacher?->id, 'full_name' => $teacher?->full_name, 'branch_name' => $teacher?->branch?->name];
        }

        return $out;
    }

    /** @param array<string, mixed> $data validated by the controller */
    public function request(User $user, array $data): TeacherMovement
    {
        if (! self::canRequest($user)) {
            throw TeachersException::forbidden('طلب النقل أو التكليف يقدمه الفرع.');
        }

        return $this->serials->issue('teacher_movements', 'movement_number', 'TM-', 5, function (string $number) use ($user, $data) {
            $direct = self::isCentral($user);
            $mine = $direct ? null : (int) $user->branch_id;
            $teacher = $this->locked($this->requestedTeacher($direct, $data));

            if (! $teacher->isActive()) {
                throw TeachersException::refuse('خدمة المعلم منتهية؛ لا يُنقل ولا يُكلف.' . ($direct ? '' : ' راجع الإدارة العامة لإعادته إلى العمل.'), 'service_ended');
            }
            if ($this->hasOpenRequest((int) $teacher->id)) {
                throw TeachersException::conflict('لهذا المعلم طلب مفتوح. ينتهي الطلب أو يُلغى قبل تقديم غيره.');
            }

            $type = $data['type'];
            $primary = (int) $teacher->branch_id;
            if ($type === TeacherMovement::END_ADDITIONAL) {
                $from = (int) ($data['from_branch_id'] ?? 0) ?: throw TeachersException::refuse('اختر الفرع المكلف فيه المعلم.', 'branch_required');
                $to = $primary;
                if (! $direct && $mine !== $from && $mine !== $primary) {
                    throw TeachersException::forbidden('ينهي التكليف الفرع المكلف فيه المعلم أو فرعه الأساسي.');
                }
                $posting = $this->postings->openIn($teacher, $from);
                if (! $posting || $posting->is_primary) {
                    throw TeachersException::conflict('لا يوجد تكليف إضافي مفتوح للمعلم في هذا الفرع.');
                }
            } else {
                $from = $primary;
                $to = (int) ($data['to_branch_id'] ?? 0);
                if ($type === TeacherMovement::ADDITIONAL && ! $direct) {
                    if ($to && $to !== $mine) {
                        throw TeachersException::forbidden('يطلب الفرع التكليف لنفسه فقط.');
                    }
                    $to = $mine;
                }
                if (! $to) {
                    throw TeachersException::refuse('اختر الفرع المطلوب.', 'branch_required');
                }
                if ($type === TeacherMovement::TRANSFER && ! $direct && $mine !== $primary) {
                    throw TeachersException::forbidden('طلب النقل يقدمه الفرع الأساسي للمعلم.');
                }
                // 409: a second click of a direct movement finds the teacher already there
                if ($to === $primary || ($type === TeacherMovement::ADDITIONAL && $this->postings->openIn($teacher, $to))) {
                    throw TeachersException::conflict('المعلم يعمل في هذا الفرع بالفعل.');
                }
                if ($type === TeacherMovement::TRANSFER && ! $direct && ! TeachersSettings::transferWindowOpen()) {
                    throw TeachersException::refuse('باب طلبات النقل مغلق حالياً. قدّم الطلب بعد فتحه.', 'window_closed');
                }
            }

            $movement = TeacherMovement::create([
                'movement_number' => $number, 'teacher_id' => $teacher->id, 'type' => $type, 'from_branch_id' => $from, 'to_branch_id' => $to,
                'reason' => $data['reason'], 'status' => TeacherMovement::PENDING_CENTRAL, 'is_direct' => $direct,
                'requested_by' => $user->id, 'requesting_branch_id' => $mine, 'active_slot' => 1,
            ]);
            if ($direct) {
                $movement->fill(['central_by' => $user->id, 'central_at' => now()]);
                $this->complete($movement, $teacher, $user);
                $this->audit('TEACHER_MOVEMENT_COMPLETED', $movement, $user, null, $data['reason'], 'تنفيذ مباشر من الإدارة العامة');
            } else {
                $this->audit('TEACHER_MOVEMENT_REQUESTED', $movement, $user, null, $data['reason'], 'طلب نقل أو تكليف');
            }

            return $movement;
        });
    }

    /** The general administration's decision: a transfer then waits for the receiving branch, the other types are completed. */
    public function decide(User $user, int $id, bool $approve, ?string $notes): TeacherMovement
    {
        if (! self::isCentral($user)) {
            throw TeachersException::forbidden('البت في الطلب للإدارة العامة.');
        }

        return DB::transaction(function () use ($user, $id, $approve, $notes) {
            $movement = $this->current($id, [TeacherMovement::PENDING_CENTRAL]);
            $old = ['status' => $movement->status];
            $movement->fill(['central_by' => $user->id, 'central_at' => now(), 'central_notes' => $notes]);
            $event = 'TEACHER_MOVEMENT_DECIDED';

            if (! $approve) {
                $movement->fill(['status' => TeacherMovement::REJECTED_CENTRAL, 'active_slot' => null])->save();
            } else {
                $teacher = $this->stillValid($movement);
                if ($movement->type === TeacherMovement::TRANSFER) {
                    $movement->fill(['status' => TeacherMovement::PENDING_RECEIVER])->save();
                } else {
                    $this->complete($movement, $teacher, $user);
                    $event = 'TEACHER_MOVEMENT_COMPLETED';
                }
            }
            $this->audit($event, $movement, $user, $old, $notes, $approve ? 'اعتماد الإدارة العامة' : 'رفض الإدارة العامة');

            return $movement;
        });
    }

    public function receive(User $user, int $id, bool $accept, ?string $notes): TeacherMovement
    {
        return DB::transaction(function () use ($user, $id, $accept, $notes) {
            $movement = TeacherMovement::query()->lockForUpdate()->findOrFail($id);
            if ($user->hasGlobalAccessScope() || (int) $user->branch_id !== (int) $movement->to_branch_id) {
                throw TeachersException::forbidden('قبول المعلم أو رفض استقباله للفرع المستقبل.');
            }
            if ($movement->status !== TeacherMovement::PENDING_RECEIVER) {
                throw TeachersException::conflict('الطلب لا ينتظر قرار الفرع المستقبل. حدّث الصفحة.');
            }
            $old = ['status' => $movement->status];
            $movement->fill(['receiver_by' => $user->id, 'receiver_at' => now(), 'receiver_notes' => $notes]);

            if ($accept) {
                $this->complete($movement, $this->stillValid($movement), $user);
            } else {
                $movement->fill(['status' => TeacherMovement::REJECTED_RECEIVER, 'active_slot' => null])->save();
            }
            $this->audit($accept ? 'TEACHER_MOVEMENT_COMPLETED' : 'TEACHER_MOVEMENT_DECIDED', $movement, $user, $old, $notes, $accept ? 'قبول الفرع المستقبل' : 'رفض الفرع المستقبل');

            return $movement;
        });
    }

    public function cancel(User $user, int $id, string $reason): TeacherMovement
    {
        return DB::transaction(function () use ($user, $id, $reason) {
            $movement = TeacherMovement::query()->lockForUpdate()->findOrFail($id);
            $central = self::isCentral($user);
            if (! $central && ($user->hasGlobalAccessScope() || (int) $user->branch_id !== (int) $movement->requesting_branch_id
                || ! $user->hasPermission('teachers.transfers.request'))) {
                throw TeachersException::forbidden('يلغي الطلب الفرع الذي قدمه أو الإدارة العامة.');
            }
            if (! in_array($movement->status, $central ? TeacherMovement::OPEN : [TeacherMovement::PENDING_CENTRAL], true)) {
                throw TeachersException::conflict('لم يعد إلغاء هذا الطلب ممكناً. حدّث الصفحة.');
            }
            $old = ['status' => $movement->status];
            $movement->fill([
                'status' => TeacherMovement::CANCELLED, 'active_slot' => null, 'cancelled_by' => $user->id, 'cancelled_at' => now(), 'cancel_reason' => $reason,
            ])->save();
            $this->audit('TEACHER_MOVEMENT_CANCELLED', $movement, $user, $old, $reason, 'إلغاء طلب');

            return $movement;
        });
    }

    private function complete(TeacherMovement $movement, Teacher $teacher, User $user): void
    {
        match ($movement->type) {
            TeacherMovement::TRANSFER => $this->postings->movePrimary($teacher, (int) $movement->to_branch_id, $user, (int) $movement->id),
            TeacherMovement::ADDITIONAL => $this->postings->openAdditional($teacher, (int) $movement->to_branch_id, (int) $user->id, (int) $movement->id),
            TeacherMovement::END_ADDITIONAL => $this->postings->endAdditional($teacher, (int) $movement->from_branch_id, $user),
        };
        $movement->fill(['status' => TeacherMovement::COMPLETED, 'active_slot' => null, 'effective_on' => now()->toDateString()])->save();
    }

    /** @param string[] $states */
    private function current(int $id, array $states): TeacherMovement
    {
        $movement = TeacherMovement::query()->lockForUpdate()->findOrFail($id);
        if (! in_array($movement->status, $states, true)) {
            throw TeachersException::conflict('بُتّ في هذا الطلب من قبل. حدّث الصفحة.');
        }

        return $movement;
    }

    /** The teacher of an approved movement: still in service, and a transfer still starts from the primary branch. */
    private function stillValid(TeacherMovement $movement): Teacher
    {
        $teacher = $this->locked((int) $movement->teacher_id);
        if (! $teacher->isActive() || ($movement->type === TeacherMovement::TRANSFER && (int) $teacher->branch_id !== (int) $movement->from_branch_id)) {
            throw TeachersException::conflict('تغيّرت حالة المعلم أو فرعه منذ تقديم الطلب. ارفض الطلب أو ألغه.');
        }

        return $teacher;
    }

    private function requestedTeacher(bool $direct, array $data): int
    {
        // a branch asking for an additional posting names a teacher it cannot see, so only the identity number will do
        $byIdentity = ! $direct && $data['type'] === TeacherMovement::ADDITIONAL;
        if (! $byIdentity && filled($data['teacher_id'] ?? null)) {
            return (int) Teacher::query()->findOrFail((int) $data['teacher_id'])->id;
        }
        if (($byIdentity || $direct) && filled($data['identity_number'] ?? null)) {
            return (int) ($this->byIdentity($data['identity_number'])?->id
                ?? throw TeachersException::refuse('لا يوجد معلم مسجل بهذا الرقم.', 'teacher_not_found'));
        }

        throw TeachersException::refuse($byIdentity ? 'أدخل رقم هوية المعلم.' : 'اختر المعلم.', 'teacher_required');
    }

    private function byIdentity(string $identity): ?Teacher
    {
        $normal = TeacherFileService::normalizeIdentity($identity);

        return Teacher::withoutGlobalScopes()->where('identity_number', $normal)->first();
    }

    private function locked(int $teacherId): Teacher
    {
        return Teacher::withoutGlobalScopes()->lockForUpdate()->findOrFail($teacherId);
    }

    private function hasOpenRequest(int $teacherId): bool
    {
        return TeacherMovement::withoutGlobalScopes()->where('teacher_id', $teacherId)->where('active_slot', 1)->exists();
    }

    /**
     * Open weekly lessons of many teachers in one query (TeacherPostingService::openLessons counts one).
     *
     * @param  int[]  $teacherIds
     * @return array<string, int> "teacher:branch" => lessons
     */
    private function lessonCounts(array $teacherIds): array
    {
        return TimetableEntry::withoutGlobalScopes()->whereIn('teacher_id', array_unique($teacherIds))->where('active_slot', 1)
            ->whereIn('academic_year_id', TeacherPostingService::unlockedYears())
            ->groupBy('teacher_id', 'branch_id')->selectRaw('teacher_id, branch_id, count(*) as lessons')->toBase()->get()
            ->mapWithKeys(fn ($r) => [$r->teacher_id . ':' . $r->branch_id => (int) $r->lessons])->all();
    }

    private function audit(string $event, TeacherMovement $movement, User $user, ?array $old, ?string $reason, string $description): void
    {
        app(AuditLedger::class)->record(new AuditRecord(
            eventType: $event, entityType: 'teacher_movement', entityId: $movement->id, old: $old,
            new: $movement->only(['movement_number', 'teacher_id', 'type', 'status', 'from_branch_id', 'to_branch_id', 'is_direct']),
            reason: $reason, requestNo: $movement->movement_number, actorId: (int) $user->id, branchId: (int) $movement->from_branch_id,
            description: $description,
        ));
    }
}
