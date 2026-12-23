<?php

namespace App\Models\Teachers;

use App\Models\Branch;
use App\Models\Concerns\NeverDeleted;
use App\Models\Scopes\TeacherMovementScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

class TeacherMovement extends Model
{
    use NeverDeleted;

    public const TRANSFER = 'TRANSFER';
    public const ADDITIONAL = 'ADDITIONAL';
    public const END_ADDITIONAL = 'END_ADDITIONAL';

    public const PENDING_CENTRAL = 'PENDING_CENTRAL';
    public const PENDING_RECEIVER = 'PENDING_RECEIVER';
    public const COMPLETED = 'COMPLETED';
    public const REJECTED_CENTRAL = 'REJECTED_CENTRAL';
    public const REJECTED_RECEIVER = 'REJECTED_RECEIVER';
    public const CANCELLED = 'CANCELLED';
    public const OPEN = [self::PENDING_CENTRAL, self::PENDING_RECEIVER];

    protected $guarded = ['id'];

    protected $casts = [
        'is_direct' => 'boolean', 'central_at' => 'datetime', 'receiver_at' => 'datetime', 'cancelled_at' => 'datetime',
        'effective_on' => 'date:Y-m-d', 'active_slot' => 'integer',
    ];

    /** Shown instead of a teacher the viewer may not know yet. */
    public const HIDDEN_NAME = 'معلم من فرع آخر';

    protected static function booted(): void
    {
        static::addGlobalScope(new TeacherMovementScope());
    }

    /**
     * FR-01: a branch names a teacher of another branch by identity number only, so its own ADDITIONAL request says who it is only once
     * completed. A list passes visibleTeacherIds() of its rows, to ask once.
     */
    public function hidesTeacherFrom(User $user, ?Collection $visibleTeacherIds = null): bool
    {
        return ! $user->hasGlobalAccessScope() && $this->type === self::ADDITIONAL && $this->status !== self::COMPLETED
            && ! ($visibleTeacherIds ?? self::visibleTeacherIds([$this->teacher_id]))->contains($this->teacher_id);
    }

    /** Those of the ids whose file the signed-in user may open. */
    public static function visibleTeacherIds(iterable $teacherIds): Collection
    {
        return Teacher::query()->whereKey(collect($teacherIds)->unique()->all())->pluck('id');
    }

    /** The same rule in SQL, so that a search by name or file number does not find a hidden row. */
    public function scopeTeacherShownTo(Builder $q, User $user): Builder
    {
        return $user->hasGlobalAccessScope() ? $q : $q->where(fn (Builder $w) => $w->where('type', '!=', self::ADDITIONAL)
            ->orWhere('status', self::COMPLETED)->orWhereIn('teacher_id', Teacher::query()->select('id')));
    }

    /** The receiving branch reads the name of a teacher it does not hold yet, so this relation is not limited by the teacher scope. */
    public function teacher(): BelongsTo { return $this->belongsTo(Teacher::class)->withoutGlobalScopes(); }
    public function fromBranch(): BelongsTo { return $this->belongsTo(Branch::class, 'from_branch_id'); }
    public function toBranch(): BelongsTo { return $this->belongsTo(Branch::class, 'to_branch_id'); }
    public function requester(): BelongsTo { return $this->belongsTo(User::class, 'requested_by'); }
    public function centralUser(): BelongsTo { return $this->belongsTo(User::class, 'central_by'); }
    public function receiverUser(): BelongsTo { return $this->belongsTo(User::class, 'receiver_by'); }
}
