<?php

namespace App\Models\Warehouse;

use App\Models\Branch;
use App\Models\InventoryTransaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Items that entered a store, left it, or are sent to another one. The items of a transfer are in neither store until it is confirmed. */
class WarehousePermit extends Model
{
    public const KINDS = ['IN' => 'إذن توريد', 'OUT' => 'إذن صرف', 'TRANSFER' => 'إذن تحويل'];

    public const STATUSES = ['DONE' => 'منفذ', 'PENDING' => 'في الطريق', 'CANCELLED' => 'ملغى'];

    protected $guarded = ['id'];

    protected $casts = ['branch_id' => 'integer', 'to_branch_id' => 'integer', 'received_at' => 'datetime', 'cancelled_at' => 'datetime'];

    public function getNumberAttribute(): string
    {
        return sprintf('WH-%05d', $this->id);
    }

    public function storeName(): string
    {
        return $this->branch?->name ?? 'المخزن المركزي';
    }

    public function targetName(): string
    {
        return $this->kind === 'TRANSFER' ? ($this->toBranch?->name ?? 'المخزن المركزي') : (string) $this->party;
    }

    /** A branch account sees what its store sent and what was sent to it. */
    public function scopeSeenBy(Builder $query, User $user): void
    {
        if (! $user->hasGlobalAccessScope()) {
            $id = $user->branch_id ?? -1;
            $query->where(fn ($q) => $q->where('branch_id', $id)->orWhere(fn ($q) => $q->where('to_branch_id', $id)->where('kind', 'TRANSFER')));
        }
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function toBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'to_branch_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** What the permit moved when it was written; the receiving store reads the lines of the sending one, so without the branch scope. */
    public function lines(): HasMany
    {
        return $this->hasMany(InventoryTransaction::class, 'permit_id')->withoutGlobalScopes()->whereIn('transaction_type', ['in', 'out', 'transfer_out'])->orderBy('id');
    }
}
