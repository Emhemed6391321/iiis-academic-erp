<?php

namespace App\Models\Marks;

use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One transition of a mark sheet (BRANCH_APPROVE, CENTRAL_APPROVE, RETURN, REAPPROVE, UNLOCK_OPEN, RELOCK).
 * Append-only at three layers: model hooks, AppendOnlyBuilder and the database trigger installed by migration
 * 2026_12_01_000001. It complements, and never replaces, the protected audit ledger.
 */
class MarkApprovalEvent extends Model
{
    use AppendOnly;

    public const ACTIONS = ['BRANCH_APPROVE', 'CENTRAL_APPROVE', 'RETURN', 'REAPPROVE', 'UNLOCK_OPEN', 'RELOCK'];

    public $timestamps = false;

    protected $table = 'mark_approval_events';

    protected $guarded = ['id'];

    protected $casts = ['created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(function (self $event): void {
            $event->created_at ??= now();
        });
        $refuse = function (): void {
            throw new LogicException('أحداث الاعتماد للإضافة فقط ولا تُعدَّل ولا تُحذف.');
        };
        static::updating($refuse);
        static::deleting($refuse);
    }

    public function sheet(): BelongsTo
    {
        return $this->belongsTo(MarkSheet::class, 'mark_sheet_id');
    }
}
