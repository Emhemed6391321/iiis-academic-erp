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

    public const OUTCOME_PROMOTE = 'PROMOTE';
    public const OUTCOME_REPEAT = 'REPEAT';
    public const OUTCOME_GRADUATE = 'GRADUATE';
    public const OUTCOME_BLOCKED = 'BLOCKED';
    public const OUTCOME_EXCEPTIONAL = 'EXCEPTIONAL';
    public const OUTCOME_RESUME = 'RESUME';
    public const OUTCOME_DEFER = 'DEFER';
    public const OUTCOME_NONE = 'NONE';
    public const OUTCOMES = [self::OUTCOME_PROMOTE, self::OUTCOME_REPEAT, self::OUTCOME_GRADUATE, self::OUTCOME_BLOCKED, self::OUTCOME_EXCEPTIONAL, self::OUTCOME_RESUME, self::OUTCOME_DEFER, self::OUTCOME_NONE];

    public const BLOCK_NOT_CENTRAL_APPROVED = 'NOT_CENTRAL_APPROVED';
    public const BLOCK_INCOMPLETE = 'INCOMPLETE';
    public const BLOCK_OPEN_APPEAL = 'OPEN_APPEAL';
    public const BLOCK_PENDING_CHANGE_REQUEST = 'PENDING_CHANGE_REQUEST';
    public const BLOCK_TWO_CONSECUTIVE_FAILS = 'TWO_CONSECUTIVE_FAILS';
    public const BLOCK_DROPOUT = 'DROPOUT';
    public const BLOCK_REASONS = [self::BLOCK_NOT_CENTRAL_APPROVED, self::BLOCK_INCOMPLETE, self::BLOCK_OPEN_APPEAL, self::BLOCK_PENDING_CHANGE_REQUEST, self::BLOCK_TWO_CONSECUTIVE_FAILS, self::BLOCK_DROPOUT];

    protected $table = 'rollover_items';

    protected $guarded = ['id'];

    protected $casts = ['processed_at' => 'datetime', 'legacy_before' => 'array', 'target_created_by_run' => 'boolean'];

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
