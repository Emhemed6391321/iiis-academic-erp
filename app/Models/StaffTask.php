<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A card of a task board. Every staff account of the board's branch reads the board; the administration reads all of them. */
class StaffTask extends Model
{
    public const COLUMNS = ['TODO' => 'مطلوبة', 'DOING' => 'قيد التنفيذ', 'REVIEW' => 'للمراجعة', 'DONE' => 'منجزة'];

    protected $guarded = ['id'];

    protected $casts = ['branch_id' => 'integer', 'assignee_id' => 'integer', 'urgent' => 'boolean', 'from_hq' => 'boolean', 'due_date' => 'date', 'moved_at' => 'datetime'];

    public function scopeSeenBy(Builder $query, User $user): void
    {
        $query->when(! $user->hasGlobalAccessScope(), fn ($q) => $q->where('branch_id', $user->branch_id ?? -1));
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** The columns the user may move the card to: who runs the board, all; who does the task, all but the last. @return list<string> */
    public function targetsFor(User $user): array
    {
        if ($user->hasPermission('tasks.manage')) {
            return array_keys(self::COLUMNS);
        }

        return $this->assignee_id === $user->id && $this->status !== 'DONE' ? ['TODO', 'DOING', 'REVIEW'] : [];
    }

    public static function openFor(User $user): int
    {
        return self::query()->seenBy($user)->where('assignee_id', $user->id)->whereIn('status', ['TODO', 'DOING'])->count();
    }
}
