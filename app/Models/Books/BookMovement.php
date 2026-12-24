<?php

namespace App\Models\Books;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** One line of a store's card. The balance of a store is the sum of its lines, so a line is never changed or removed. */
class BookMovement extends Model
{
    public const TYPES = [
        'SUPPLY' => 'توريد', 'ISSUE' => 'صرف إلى فرع', 'ISSUE_CANCEL' => 'إلغاء إذن صرف', 'RECEIVE' => 'استلام من المركزي',
        'HANDOUT' => 'تسليم للطلبة', 'HANDOUT_CANCEL' => 'إلغاء تسليم', 'COUNT' => 'جرد',
    ];

    public const UPDATED_AT = null;

    protected $table = 'textbook_movements';

    protected $guarded = ['id'];

    protected $casts = ['branch_id' => 'integer', 'quantity' => 'integer'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('حركات المخزن لا تُعدّل.'));
        static::deleting(fn () => throw new LogicException('حركات المخزن لا تُحذف.'));
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
