<?php

namespace App\Models\Results;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One subject the student sits in the assigned round (used by 005's sheet roster resolver).
 */
class RoundAssignmentSubject extends Model
{
    protected $table = 'round_assignment_subjects';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('سجلات النتائج والترحيل لا تُحذف؛ تُلغى أو تُعاد حسابها.');
        });
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Results\RoundAssignment::class, 'round_assignment_id');
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Subject::class, 'subject_id');
    }
}
