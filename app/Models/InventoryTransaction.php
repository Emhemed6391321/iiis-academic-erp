<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Traits\BelongsToBranch;

class InventoryTransaction extends Model
{
    use HasFactory, BelongsToBranch;

    public $timestamps = false;

    protected $fillable = [
        'item_id',
        'transaction_type',
        'quantity',
        'previous_quantity',
        'new_quantity',
        'branch_id',
        'request_id',
        'created_by',
        'notes',
        'created_at',
        'permit_id',
        'count_id',
    ];

    protected $casts = ['quantity' => 'integer', 'new_quantity' => 'integer', 'created_at' => 'datetime'];

    public const TYPES = [
        'in' => 'توريد', 'out' => 'صرف', 'transfer_out' => 'تحويل صادر', 'transfer_in' => 'تحويل وارد', 'cancel' => 'إلغاء إذن', 'adjustment' => 'فرق جرد',
    ];

    /** The balance of a store is the sum of its movements, so a movement is never changed or removed. */
    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('حركات المخزن لا تُعدّل.'));
        static::deleting(fn () => throw new \LogicException('حركات المخزن لا تُحذف.'));
    }

    public function permit(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Warehouse\WarehousePermit::class, 'permit_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'item_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
