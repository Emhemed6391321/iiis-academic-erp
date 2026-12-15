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
}
