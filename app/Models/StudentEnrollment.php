<?php

namespace App\Models;

use App\Models\Builders\StudentEnrollmentBuilder;
use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Builder;
use App\Models\Concerns\HasImportProvenance;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * One row of the yearly enrollment ledger (feature 003, data-model 2.7, INTEGRATION 4.1). The identity of a row
 * (student, academic year, level, branch, enrollment type) never changes and a row is never deleted: a wrong row is
 * voided and recreated. All writes go through App\Services\Academic\EnrollmentLedger.
 *
 * @property int $id
 * @property int $student_id
 * @property int $academic_year_id
 * @property int $study_year_id
 * @property int $branch_id
 * @property string $enrollment_type
 * @property ?int $department_id
 * @property ?string $seat_number
 * @property string $annual_status
 * @property string $source
 * @property ?int $previous_enrollment_id
 * @property ?int $active_slot
 * @property ?\Illuminate\Support\Carbon $voided_at
 * @property bool $is_exceptional_year
 */
class StudentEnrollment extends Model
{
    use BelongsToBranch;
    use HasImportProvenance;

    public const STATUSES = ['ENROLLED', 'PROVISIONAL', 'SUSPENDED', 'DISCONTINUED', 'TRANSFERRED', 'PROMOTED', 'HELD_BACK', 'FAILED', 'GRADUATED'];

    public const SOURCES = ['BACKFILL', 'PROMOTION', 'MANUAL', 'REGISTRATION', 'IMPORT'];

    public const TYPES = ['REGULAR', 'INTISAB'];

    /** Columns that can never change after creation (data-model section 5). */
    public const IMMUTABLE = ['student_id', 'academic_year_id', 'study_year_id', 'branch_id', 'enrollment_type'];

    protected $table = 'student_enrollments';

    protected $fillable = [
        'student_id', 'academic_year_id', 'study_year_id', 'branch_id', 'enrollment_type', 'department_id', 'seat_number',
        'annual_status', 'source', 'previous_enrollment_id', 'active_slot', 'voided_at', 'voided_by', 'void_reason',
        'status_changed_at', 'is_exceptional_year', 'created_by_decision_id',
    ];

    protected $casts = [
        'voided_at' => 'datetime',
        'status_changed_at' => 'datetime',
        'is_exceptional_year' => 'boolean',
        'active_slot' => 'integer',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $enrollment): void {
            foreach (self::IMMUTABLE as $column) {
                if ($enrollment->isDirty($column)) {
                    throw new LogicException("لا يمكن تعديل الحقل ({$column}) في سجل القيد السنوي؛ يُلغى السجل ويُنشأ سجل جديد. [{$column}]");
                }
            }
        });
        static::deleting(function (): void {
            throw new LogicException('سجلات القيد السنوي لا تُحذف؛ تُلغى فقط (إلغاء مع سبب).');
        });
    }

    public function newEloquentBuilder($query): StudentEnrollmentBuilder
    {
        return new StudentEnrollmentBuilder($query);
    }

    /** The active roster: ENROLLED and not voided (INTEGRATION 4.1). PROVISIONAL rows are not on it. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where($this->getTable() . '.annual_status', 'ENROLLED')->whereNull($this->getTable() . '.voided_at');
    }

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function studyYear(): BelongsTo
    {
        return $this->belongsTo(StudyYear::class);
    }

    public function previous(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_enrollment_id');
    }

    public function statusChanges(): HasMany
    {
        return $this->hasMany(EnrollmentStatusChange::class, 'enrollment_id');
    }
}
