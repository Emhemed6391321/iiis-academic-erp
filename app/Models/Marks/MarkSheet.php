<?php

namespace App\Models\Marks;

use App\Models\Traits\BelongsToBranch;
use Database\Factories\Marks\MarkSheetFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Concerns\HasImportProvenance;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * One mark sheet: branch x year x level x subject x assessment period x round (data-model, INTEGRATION 4.7).
 * Raw marks live in {@see Mark}; nothing derived is stored. Status moves only through the sheet state machine
 * (version column = optimistic lock). A sheet is never deleted.
 *
 * @property int $id
 * @property int $branch_id
 * @property int $academic_year_id
 * @property int $study_level_id
 * @property int $subject_id
 * @property string $period_key
 * @property ?int $operational_window_id
 * @property string $source
 * @property string $round
 * @property string $component
 * @property ?int $rule_set_version_id
 * @property bool $requires_central
 * @property string $status
 * @property bool $reapproval
 * @property int $version
 */
class MarkSheet extends Model
{
    use BelongsToBranch;
    use HasImportProvenance;
    use HasFactory;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_BRANCH_APPROVED = 'branch_approved';
    public const STATUS_CENTRAL_APPROVED = 'central_approved';
    public const STATUS_RETURNED = 'returned';
    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_BRANCH_APPROVED, self::STATUS_CENTRAL_APPROVED, self::STATUS_RETURNED];

    public const SOURCE_ENTRY = 'ENTRY';
    public const SOURCE_IMPORT = 'IMPORT';
    public const SOURCES = [self::SOURCE_ENTRY, self::SOURCE_IMPORT];

    public const ROUNDS = ['FIRST', 'SECOND', 'SPECIAL', 'SUPPLEMENTARY'];

    public const COMPONENT_COURSEWORK = 'COURSEWORK';
    public const COMPONENT_EXAM = 'EXAM';
    public const COMPONENT_PERIOD = 'PERIOD';
    /** The exam of a periodic assessment of grade 3 (counted inside the year coursework). */
    public const COMPONENT_PERIOD_EXAM = 'PERIOD_EXAM';
    public const COMPONENT_DIPLOMA_EXAM = 'DIPLOMA_EXAM';
    public const COMPONENTS = [self::COMPONENT_COURSEWORK, self::COMPONENT_EXAM, self::COMPONENT_PERIOD, self::COMPONENT_PERIOD_EXAM, self::COMPONENT_DIPLOMA_EXAM];

    protected $table = 'mark_sheets';

    protected $guarded = ['id'];

    protected $casts = [
        'requires_central' => 'boolean',
        'reapproval' => 'boolean',
        'version' => 'integer',
        'branch_approved_at' => 'datetime',
        'central_approved_at' => 'datetime',
        'returned_at' => 'datetime',
    ];

    protected static function newFactory(): MarkSheetFactory
    {
        return MarkSheetFactory::new();
    }

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('كشف الدرجات لا يُحذف.');
        });
    }

    /** What 005 may compute from: branch_approved when no central step is required, central_approved otherwise. */
    public function isApproved(): bool
    {
        return $this->requires_central
            ? $this->status === self::STATUS_CENTRAL_APPROVED
            : in_array($this->status, [self::STATUS_BRANCH_APPROVED, self::STATUS_CENTRAL_APPROVED], true);
    }

    public function marks(): HasMany
    {
        return $this->hasMany(Mark::class, 'mark_sheet_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(MarkApprovalEvent::class, 'mark_sheet_id');
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Subject::class);
    }

    public function level(): BelongsTo
    {
        return $this->belongsTo(\App\Models\StudyYear::class, 'study_level_id');
    }
}
