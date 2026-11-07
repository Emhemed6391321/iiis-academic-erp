<?php

namespace App\Models\Results;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A recompute after a rule-set change (Q-003b): previewed, approved by a person, then applied in chunks. Never started automatically.
 */
class ResultRecomputeRun extends Model
{
    public const STATUS_PREVIEWED = 'PREVIEWED';
    public const STATUS_APPROVED = 'APPROVED';
    public const STATUS_APPLIED = 'APPLIED';
    public const STATUS_CANCELLED = 'CANCELLED';
    public const STATUSES = [self::STATUS_PREVIEWED, self::STATUS_APPROVED, self::STATUS_APPLIED, self::STATUS_CANCELLED];

    protected $table = 'result_recompute_runs';

    protected $guarded = ['id'];

    protected $casts = ['scope' => 'array', 'preview_json' => 'array', 'applied_at' => 'datetime', 'affected_count' => 'integer'];

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('سجلات النتائج والترحيل لا تُحذف؛ تُلغى أو تُعاد حسابها.');
        });
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(\App\Models\AcademicYear::class, 'academic_year_id');
    }
}
