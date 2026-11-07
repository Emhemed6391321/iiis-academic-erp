<?php

namespace App\Models\Results;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One appealed subject with the three compared values (inside paper, outside paper, teacher sheet).
 */
class AppealSubject extends Model
{
    public const REVIEW_PENDING = 'PENDING';
    public const REVIEW_CONFIRMED = 'CONFIRMED';
    public const REVIEW_CORRECTION = 'CORRECTION';
    public const REVIEW_OUTCOMES = [self::REVIEW_PENDING, self::REVIEW_CONFIRMED, self::REVIEW_CORRECTION];

    protected $table = 'appeal_subjects';

    protected $guarded = ['id'];

    protected $casts = ['recorded_mark_snapshot' => 'decimal:2', 'inside_paper_value' => 'decimal:2', 'outside_paper_value' => 'decimal:2', 'teacher_sheet_value' => 'decimal:2', 'corrected_value' => 'decimal:2'];

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('سجلات النتائج والترحيل لا تُحذف؛ تُلغى أو تُعاد حسابها.');
        });
    }

    public function appeal(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Results\Appeal::class, 'appeal_id');
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Subject::class, 'subject_id');
    }
}
