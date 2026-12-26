<?php

namespace App\Models\Warehouse;

use App\Models\InventoryItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WarehouseCountLine extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['item_id' => 'integer', 'counted' => 'integer', 'expected' => 'integer'];

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'item_id');
    }
}
