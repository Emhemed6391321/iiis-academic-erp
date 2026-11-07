<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Stable subject identity (feature 003, FR-014..019). Official subjects have official_code 1101..3112; legacy
 * subjects have kind LEGACY and an internal code. Subjects are never deleted: they are deactivated.
 *
 * @property int $id
 * @property ?int $official_code
 * @property string $internal_code
 * @property int $study_year_id
 * @property ?int $department_id
 * @property string $kind
 * @property string $default_name
 * @property ?int $equivalent_subject_id
 * @property bool $is_active
 */
class Subject extends Model
{
    public const KIND_CURRENT = 'CURRENT';
    public const KIND_LEGACY = 'LEGACY';

    protected $fillable = [
        'official_code', 'internal_code', 'study_year_id', 'department_id', 'kind',
        'default_name', 'equivalent_subject_id', 'is_active', 'notes',
    ];

    protected $casts = [
        'official_code' => 'integer',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('المقررات لا تُحذف؛ يمكن تعطيلها فقط.');
        });
    }

    public function studyYear(): BelongsTo
    {
        return $this->belongsTo(StudyYear::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function equivalent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'equivalent_subject_id');
    }

    public function yearNames(): HasMany
    {
        return $this->hasMany(SubjectYearName::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /** Name of the subject in a given academic year (falls back to the current default name). */
    public function nameIn(int $academicYearId): string
    {
        return $this->yearNames()->where('academic_year_id', $academicYearId)->value('name') ?? $this->default_name;
    }
}
