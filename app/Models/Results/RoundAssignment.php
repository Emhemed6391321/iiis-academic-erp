<?php

namespace App\Models\Results;

use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A student sent to the second round, special exam or supplementary round. Cancelled (never deleted) when a recompute changes the reason.
 */
class RoundAssignment extends Model
{
    use BelongsToBranch;

    public const ROUND_SECOND = 'SECOND';
    public const ROUND_SPECIAL = 'SPECIAL';
    public const ROUND_SUPPLEMENTARY = 'SUPPLEMENTARY';
    public const ROUNDS = [self::ROUND_SECOND, self::ROUND_SPECIAL, self::ROUND_SUPPLEMENTARY];
    public const REASON_FAILED = 'FAILED';
    public const REASON_EXCUSED_ABSENCE = 'EXCUSED_ABSENCE';
    public const REASON_POLICY_SUPPLEMENTARY = 'POLICY_SUPPLEMENTARY';
    public const REASONS = [self::REASON_FAILED, self::REASON_EXCUSED_ABSENCE, self::REASON_POLICY_SUPPLEMENTARY];
    public const STATUS_PROPOSED = 'PROPOSED';
    public const STATUS_CONFIRMED = 'CONFIRMED';
    public const STATUS_CANCELLED = 'CANCELLED';
    public const STATUSES = [self::STATUS_PROPOSED, self::STATUS_CONFIRMED, self::STATUS_CANCELLED];

    protected $table = 'round_assignments';

    protected $guarded = ['id'];

    protected $casts = ['confirmed_at' => 'datetime'];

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

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(\App\Models\AcademicYear::class, 'academic_year_id');
    }
}
