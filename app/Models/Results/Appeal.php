<?php

namespace App\Models\Results;

use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * An appeal against an announced result. open_key keeps one open appeal per enrollment and round.
 */
class Appeal extends Model
{
    use BelongsToBranch;

    public const STATUS_FILED = 'FILED';
    public const STATUS_UNDER_REVIEW = 'UNDER_REVIEW';
    public const STATUS_ESCALATED = 'ESCALATED';
    public const STATUS_DECIDED = 'DECIDED';
    public const STATUSES = [self::STATUS_FILED, self::STATUS_UNDER_REVIEW, self::STATUS_ESCALATED, self::STATUS_DECIDED];

    protected $table = 'appeals';

    protected $guarded = ['id'];

    protected $casts = ['filed_at' => 'datetime', 'deadline_at' => 'datetime', 'decided_at' => 'datetime'];

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('سجلات النتائج والترحيل لا تُحذف؛ تُلغى أو تُعاد حسابها.');
        });
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(\App\Models\StudentEnrollment::class, 'enrollment_id');
    }

    public function release(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Results\ResultRelease::class, 'release_id');
    }
}
