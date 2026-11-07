<?php

namespace App\Models\Results;

use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One branch's yearly rollover from one year to the next. Insert-only toward the target year.
 */
class RolloverRun extends Model
{
    use BelongsToBranch;

    public const STATUS_PLANNED = 'PLANNED';
    public const STATUS_RUNNING = 'RUNNING';
    public const STATUS_PAUSED = 'PAUSED';
    public const STATUS_COMPLETED = 'COMPLETED';
    public const STATUS_COMPLETED_WITH_ERRORS = 'COMPLETED_WITH_ERRORS';
    public const STATUS_CANCELLED = 'CANCELLED';
    public const STATUS_REVERTED = 'REVERTED';
    public const STATUSES = [self::STATUS_PLANNED, self::STATUS_RUNNING, self::STATUS_PAUSED, self::STATUS_COMPLETED, self::STATUS_COMPLETED_WITH_ERRORS, self::STATUS_CANCELLED, self::STATUS_REVERTED];

    protected $table = 'rollover_runs';

    protected $guarded = ['id'];

    protected $casts = ['plan_summary' => 'array', 'reconciliation' => 'array', 'window_start_at' => 'datetime', 'deadline_at' => 'datetime', 'backup_verified_at' => 'datetime', 'last_warned_at' => 'datetime', 'started_at' => 'datetime', 'completed_at' => 'datetime'];

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('سجلات النتائج والترحيل لا تُحذف؛ تُلغى أو تُعاد حسابها.');
        });
    }

    public function fromYear(): BelongsTo
    {
        return $this->belongsTo(\App\Models\AcademicYear::class, 'from_year_id');
    }

    public function toYear(): BelongsTo
    {
        return $this->belongsTo(\App\Models\AcademicYear::class, 'to_year_id');
    }
}
