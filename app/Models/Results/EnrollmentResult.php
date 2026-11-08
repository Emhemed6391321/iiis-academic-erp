<?php

namespace App\Models\Results;

use App\Models\Traits\BelongsToBranch;
use Database\Factories\Results\EnrollmentResultFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Concerns\HasImportProvenance;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Derived year-level result of one enrollment in one round (FINAL = the consolidated row used by rollover).
 */
class EnrollmentResult extends Model
{
    use BelongsToBranch;
    use HasImportProvenance;
    use HasFactory;

    public const ROUND_FIRST = 'FIRST';
    public const ROUND_SECOND = 'SECOND';
    public const ROUND_SPECIAL = 'SPECIAL';
    public const ROUND_SUPPLEMENTARY = 'SUPPLEMENTARY';
    public const ROUND_FINAL = 'FINAL';
    public const ROUNDS = [self::ROUND_FIRST, self::ROUND_SECOND, self::ROUND_SPECIAL, self::ROUND_SUPPLEMENTARY, self::ROUND_FINAL];
    public const STATE_COMPUTED = 'COMPUTED';
    public const STATE_STALE = 'STALE';
    public const STATE_APPROVED = 'APPROVED';
    public const STATES = [self::STATE_COMPUTED, self::STATE_STALE, self::STATE_APPROVED];
    public const OUTCOME_PROMOTED = 'PROMOTED';
    public const OUTCOME_GRADUATED = 'GRADUATED';
    public const OUTCOME_FAILED = 'FAILED';
    public const OUTCOME_SECOND_ROUND = 'SECOND_ROUND';
    public const OUTCOME_SPECIAL_EXAM = 'SPECIAL_EXAM';
    public const OUTCOME_SUPPLEMENTARY = 'SUPPLEMENTARY';
    public const OUTCOME_REPEAT = 'REPEAT';
    public const OUTCOMES = [self::OUTCOME_PROMOTED, self::OUTCOME_GRADUATED, self::OUTCOME_FAILED, self::OUTCOME_SECOND_ROUND, self::OUTCOME_SPECIAL_EXAM, self::OUTCOME_SUPPLEMENTARY, self::OUTCOME_REPEAT];
    public const SOURCE_COMPUTED = 'COMPUTED';
    public const SOURCE_IMPORTED_OFFICIAL = 'IMPORTED_OFFICIAL';

    protected $table = 'enrollment_results';

    protected $guarded = ['id'];

    protected $casts = ['detail' => 'array', 'missing_subjects' => 'array', 'computed_at' => 'datetime', 'unexcused_absences' => 'integer', 'percentage' => 'decimal:2'];

    protected static function newFactory(): EnrollmentResultFactory
    {
        return EnrollmentResultFactory::new();
    }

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
