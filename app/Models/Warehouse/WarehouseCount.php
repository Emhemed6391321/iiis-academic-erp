<?php

namespace App\Models\Warehouse;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One stocktaking of one store. While it is open the store writes no permit, so the balance cannot move under the count. */
class WarehouseCount extends Model
{
    public const STATUSES = ['OPEN' => 'مفتوح', 'CLOSED' => 'معتمد', 'CANCELLED' => 'ملغى'];

    protected $guarded = ['id'];

    protected $casts = ['branch_id' => 'integer', 'closed_at' => 'datetime'];

    public function storeName(): string
    {
        return $this->branch?->name ?? 'المخزن المركزي';
    }

    public function scopeSeenBy(Builder $query, User $user): void
    {
        $query->when(! $user->hasGlobalAccessScope(), fn ($q) => $q->where('branch_id', $user->branch_id ?? -1));
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(WarehouseCountLine::class);
    }
}
