<?php

namespace App\Models\Marks;

use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A request to reopen ONE approved cell. open_key = mark_id while PENDING/APPROVED (unique), NULL afterwards.
 * The decision itself is an administrative request of type GRADE_UNLOCK (feature 002); this row carries the cell data.
 *
 * @property int $id
 * @property string $request_number
 * @property int $branch_id
 * @property int $mark_id
 * @property string $status
 * @property ?int $open_key
 */
class UnlockRequest extends Model
{
    use BelongsToBranch;

    public const PENDING = 'PENDING';
    public const APPROVED = 'APPROVED';
    public const REJECTED = 'REJECTED';
    public const CONSUMED = 'CONSUMED';
    public const CANCELLED = 'CANCELLED';
    public const STATUSES = [self::PENDING, self::APPROVED, self::REJECTED, self::CONSUMED, self::CANCELLED];

    public const ORIGIN_BRANCH = 'BRANCH';
    public const ORIGIN_APPEAL = 'APPEAL';
    public const ORIGINS = [self::ORIGIN_BRANCH, self::ORIGIN_APPEAL];

    protected $table = 'unlock_requests';

    protected $guarded = ['id'];

    protected $casts = [
        'decided_at' => 'datetime',
        'consumed_at' => 'datetime',
        'current_value' => 'decimal:2',
        'requested_value' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('طلب فك الاعتماد لا يُحذف.');
        });
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::PENDING, self::APPROVED], true);
    }

    public function mark(): BelongsTo
    {
        return $this->belongsTo(Mark::class, 'mark_id');
    }

    public function sheet(): BelongsTo
    {
        return $this->belongsTo(MarkSheet::class, 'mark_sheet_id');
    }
}
