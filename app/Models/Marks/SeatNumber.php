<?php

namespace App\Models\Marks;

use App\Models\StudentEnrollment;
use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * An issued seat number (authoritative; student_enrollments.seat_number is a mirror). branch_id is the student's branch;
 * branch_key is the numbering space (branch id for BRANCH scope, 0 for CENTRAL). Numbers are never reused or deleted.
 *
 * @property int $id
 * @property string $scope
 * @property int $branch_key
 * @property int $enrollment_id
 * @property int $sequence
 * @property string $seat_number
 */
class SeatNumber extends Model
{
    use BelongsToBranch;

    public const SCOPE_BRANCH = 'BRANCH';
    public const SCOPE_CENTRAL = 'CENTRAL';
    public const SCOPES = [self::SCOPE_BRANCH, self::SCOPE_CENTRAL];
    /** Scope of a branch number whose student moved to another branch: prefix + row id. Kept so the number is never reissued. */
    public const RETIRED_PREFIX = 'OLD';

    protected $table = 'seat_numbers';

    protected $guarded = ['id'];

    protected $casts = ['issued_at' => 'datetime', 'sent_to_branch_at' => 'datetime'];

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('رقم الجلوس الصادر لا يُحذف ولا يُعاد استعماله.');
        });
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(StudentEnrollment::class, 'enrollment_id');
    }

    /** The diploma exams use the central number; every other sheet uses the branch number. */
    public static function scopeForComponent(string $component): string
    {
        return $component === MarkSheet::COMPONENT_DIPLOMA_EXAM ? self::SCOPE_CENTRAL : self::SCOPE_BRANCH;
    }

    /**
     * The numbers of one scope. A branch user never gets a central number before it is sent to the branches.
     *
     * @param  iterable<int>  $enrollmentIds
     * @return \Illuminate\Support\Collection<int, string> enrollment id => seat number
     */
    public static function numbersOf(iterable $enrollmentIds, string $scope, bool $hq): \Illuminate\Support\Collection
    {
        return static::withoutGlobalScopes()->whereIn('enrollment_id', $enrollmentIds)->where('scope', $scope)
            ->when($scope === self::SCOPE_CENTRAL && ! $hq, fn ($q) => $q->whereNotNull('sent_to_branch_at'))
            ->pluck('seat_number', 'enrollment_id');
    }
}
