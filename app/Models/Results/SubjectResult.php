<?php

namespace App\Models\Results;

use App\Models\Traits\BelongsToBranch;
use Database\Factories\Results\SubjectResultFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Concerns\HasImportProvenance;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Derived per-subject result of one enrollment in one round. Written only by the computation service; never typed by a person.
 */
class SubjectResult extends Model
{
    use BelongsToBranch;
    use HasImportProvenance;
    use HasFactory;

    public const STATE_COMPUTED = 'COMPUTED';
    public const STATE_STALE = 'STALE';
    public const STATE_APPROVED = 'APPROVED';
    public const STATES = [self::STATE_COMPUTED, self::STATE_STALE, self::STATE_APPROVED];
    public const OUTCOME_PASS = 'PASS';
    public const OUTCOME_FAIL = 'FAIL';
    public const OUTCOME_ABSENT = 'ABSENT';
    public const OUTCOME_EXEMPT = 'EXEMPT';
    public const OUTCOME_PENDING_ROUND = 'PENDING_ROUND';
    public const OUTCOMES = [self::OUTCOME_PASS, self::OUTCOME_FAIL, self::OUTCOME_ABSENT, self::OUTCOME_EXEMPT, self::OUTCOME_PENDING_ROUND];
    public const SOURCE_COMPUTED = 'COMPUTED';
    public const SOURCE_IMPORTED_OFFICIAL = 'IMPORTED_OFFICIAL';

    protected $table = 'subject_results';

    protected $guarded = ['id'];

    protected $casts = ['detail' => 'array', 'computed_at' => 'datetime'];

    protected static function newFactory(): SubjectResultFactory
    {
        return SubjectResultFactory::new();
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

    public function subject(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Subject::class, 'subject_id');
    }
}
