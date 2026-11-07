<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Name of a subject in one academic year; presence of a row means the subject was offered that year (FR-016). */
class SubjectYearName extends Model
{
    protected $table = 'subject_year_names';

    protected $fillable = ['subject_id', 'academic_year_id', 'name'];

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('أسماء المقررات التاريخية لا تُحذف.');
        });
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }
}
