<?php

namespace App\Models\Results;

use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Release state of one branch/year/round: NONE -> BRANCH_READY -> CENTRAL_APPROVED -> ANNOUNCED, forward only.
 */
class ResultRelease extends Model
{
    use BelongsToBranch;

    public const STATE_NONE = 'NONE';
    public const STATE_BRANCH_READY = 'BRANCH_READY';
    public const STATE_CENTRAL_APPROVED = 'CENTRAL_APPROVED';
    public const STATE_ANNOUNCED = 'ANNOUNCED';
    public const STATES = [self::STATE_NONE, self::STATE_BRANCH_READY, self::STATE_CENTRAL_APPROVED, self::STATE_ANNOUNCED];

    protected $table = 'result_releases';

    protected $guarded = ['id'];

    protected $casts = ['branch_ready_at' => 'datetime', 'observations_closed_at' => 'datetime', 'central_approved_at' => 'datetime', 'announced_at' => 'datetime', 'appeal_deadline_at' => 'datetime', 'reopened_at' => 'datetime'];

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('سجلات النتائج والترحيل لا تُحذف؛ تُلغى أو تُعاد حسابها.');
        });
    }

    /**
     * Branches whose results of the year were finally approved, now or before a correction reopened them. They keep the rule-set
     * version they were judged by.
     *
     * @return int[]
     */
    public static function finalBranchIds(int $yearId): array
    {
        return static::withoutGlobalScopes()->where('academic_year_id', $yearId)
            ->where(fn ($q) => $q->whereIn('state', [self::STATE_CENTRAL_APPROVED, self::STATE_ANNOUNCED])->orWhereNotNull('reopened_at'))
            ->distinct()->pluck('branch_id')->map(fn ($id) => (int) $id)->all();
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(\App\Models\AcademicYear::class, 'academic_year_id');
    }
}
