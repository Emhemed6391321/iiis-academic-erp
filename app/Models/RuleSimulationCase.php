<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A named simulation case (data-model 2.9): marks and flags only, never linked to a real student.
 * The golden reference case cannot be deleted.
 */
class RuleSimulationCase extends Model
{
    protected $fillable = ['name', 'study_year_id', 'enrollment_type', 'round', 'marks', 'flags', 'expected', 'is_golden', 'created_by'];

    protected $casts = [
        'marks' => 'array',
        'flags' => 'array',
        'expected' => 'array',
        'is_golden' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::deleting(function (self $case): void {
            if ($case->is_golden) {
                throw new LogicException('حالة الاختبار المرجعية لا تُحذف.');
            }
        });
    }

    public function studyYear(): BelongsTo
    {
        return $this->belongsTo(StudyYear::class);
    }
}
