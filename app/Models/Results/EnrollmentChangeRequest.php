<?php

namespace App\Models\Results;

use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Request to change an enrollment (exceptional year, suspension, resume, withdrawal, next-year type change).
 */
class EnrollmentChangeRequest extends Model
{
    use BelongsToBranch;

    public const TYPE_EXCEPTIONAL_YEAR = 'EXCEPTIONAL_YEAR';
    public const TYPE_SUSPENSION = 'SUSPENSION';
    public const TYPE_RESUME = 'RESUME';
    public const TYPE_WITHDRAWAL = 'WITHDRAWAL';
    public const TYPE_TYPE_CHANGE = 'TYPE_CHANGE';
    public const TYPES = [self::TYPE_EXCEPTIONAL_YEAR, self::TYPE_SUSPENSION, self::TYPE_RESUME, self::TYPE_WITHDRAWAL, self::TYPE_TYPE_CHANGE];
    public const ORIGIN_MANUAL = 'MANUAL';
    public const ORIGIN_AUTO_SUGGESTED = 'AUTO_SUGGESTED';
    public const ORIGINS = [self::ORIGIN_MANUAL, self::ORIGIN_AUTO_SUGGESTED];
    public const STATUS_SUGGESTED = 'SUGGESTED';
    public const STATUS_PENDING_HQ = 'PENDING_HQ';
    public const STATUS_APPROVED = 'APPROVED';
    public const STATUS_APPLIED = 'APPLIED';
    public const STATUS_REJECTED = 'REJECTED';
    public const STATUS_CANCELLED = 'CANCELLED';
    public const STATUSES = [self::STATUS_SUGGESTED, self::STATUS_PENDING_HQ, self::STATUS_APPROVED, self::STATUS_APPLIED, self::STATUS_REJECTED, self::STATUS_CANCELLED];
    public const OPEN_STATUSES = [self::STATUS_SUGGESTED, self::STATUS_PENDING_HQ, self::STATUS_APPROVED];

    protected $table = 'enrollment_change_requests';

    protected $guarded = ['id'];

    protected $casts = ['payload' => 'array', 'branch_head_applied_at' => 'datetime', 'applied_at' => 'datetime'];

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('سجلات النتائج والترحيل لا تُحذف؛ تُلغى أو تُعاد حسابها.');
        });
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Student::class, 'student_id');
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(\App\Models\StudentEnrollment::class, 'enrollment_id');
    }
}
