<?php

namespace App\Models\Marks;

use App\Models\StudentEnrollment;
use App\Models\Traits\BelongsToBranch;
use Database\Factories\Marks\MarkFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Concerns\HasImportProvenance;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One cell: the raw input of one enrollment in one sheet. branch_id is a copy of the sheet branch (scope and index).
 * Only raw values are stored (CHEATING and ABSENT_* keep raw_value NULL); totals, bands and results are computed on read.
 *
 * @property int $id
 * @property int $mark_sheet_id
 * @property int $enrollment_id
 * @property int $branch_id
 * @property ?string $raw_value
 * @property string $entry_status
 * @property bool $is_required
 * @property string $roster_state
 * @property ?int $unlock_request_id
 * @property int $version
 */
class Mark extends Model
{
    use BelongsToBranch;
    use HasImportProvenance;
    use HasFactory;

    public const EMPTY = 'EMPTY';
    public const VALUE = 'VALUE';
    public const ABSENT_EXCUSED = 'ABSENT_EXCUSED';
    public const ABSENT_UNEXCUSED = 'ABSENT_UNEXCUSED';
    public const CHEATING = 'CHEATING';
    public const ENTRY_STATUSES = [self::EMPTY, self::VALUE, self::ABSENT_EXCUSED, self::ABSENT_UNEXCUSED, self::CHEATING];

    public const ROSTER_ACTIVE = 'ACTIVE';
    public const ROSTER_EXCLUDED = 'EXCLUDED';
    public const ROSTER_STATES = [self::ROSTER_ACTIVE, self::ROSTER_EXCLUDED];

    protected $table = 'marks';

    protected $guarded = ['id'];

    protected $casts = [
        'is_required' => 'boolean',
        'version' => 'integer',
        'raw_value' => 'decimal:2',
        'max_value' => 'decimal:2',
        'min_value' => 'decimal:2',
    ];

    protected static function newFactory(): MarkFactory
    {
        return MarkFactory::new();
    }

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('الدرجة لا تُحذف.');
        });
    }

    /** Cells that count: the student is on the sheet and the cell is filled (a value, an absence or cheating). */
    public function scopeEntered($query)
    {
        return $query->where('marks.roster_state', self::ROSTER_ACTIVE)->where('marks.entry_status', '!=', self::EMPTY)->whereNull('marks.import_voided_at');
    }

    /** Entered cells the limit refuses: a mark above it, or no limit at all because the year has no rule for the student's type. */
    public function scopeRefusedByLimit($query)
    {
        return $query->entered()->where(fn ($q) => $q->whereNull('marks.max_value')->orWhereColumn('marks.raw_value', '>', 'marks.max_value'));
    }

    public function sheet(): BelongsTo
    {
        return $this->belongsTo(MarkSheet::class, 'mark_sheet_id');
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(StudentEnrollment::class, 'enrollment_id');
    }

    public function unlockRequest(): BelongsTo
    {
        return $this->belongsTo(UnlockRequest::class, 'unlock_request_id');
    }
}
