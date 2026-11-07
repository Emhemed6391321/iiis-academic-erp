<?php

namespace App\Models\Results;

use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One source enrollment of a rollover run and the follow-up enrollment it produced.
 */
class RolloverItem extends Model
{
    use BelongsToBranch;

    public const STATUS_PENDING = 'PENDING';
    public const STATUS_DONE = 'DONE';
    public const STATUS_ERROR = 'ERROR';
    public const STATUS_SKIPPED = 'SKIPPED';
    public const STATUS_REVERTED = 'REVERTED';
    public const STATUSES = [self::STATUS_PENDING, self::STATUS_DONE, self::STATUS_ERROR, self::STATUS_SKIPPED, self::STATUS_REVERTED];

    protected $table = 'rollover_items';

    protected $guarded = ['id'];

    protected $casts = ['processed_at' => 'datetime'];

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('سجلات النتائج والترحيل لا تُحذف؛ تُلغى أو تُعاد حسابها.');
        });
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Results\RolloverRun::class, 'run_id');
    }

    public function sourceEnrollment(): BelongsTo
    {
        return $this->belongsTo(\App\Models\StudentEnrollment::class, 'source_enrollment_id');
    }

    public function targetEnrollment(): BelongsTo
    {
        return $this->belongsTo(\App\Models\StudentEnrollment::class, 'target_enrollment_id');
    }
}
