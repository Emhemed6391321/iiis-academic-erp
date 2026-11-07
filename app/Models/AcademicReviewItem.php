<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * An open question for the studies office (feature 003). Items are resolved, never deleted.
 *
 * @property int $id
 * @property string $kind
 * @property ?string $entity_type
 * @property ?int $entity_id
 * @property ?array $detail
 * @property ?\Illuminate\Support\Carbon $resolved_at
 * @property ?int $resolved_by
 * @property ?string $resolution_note
 */
class AcademicReviewItem extends Model
{
    public const KINDS = [
        'YEAR_LABEL_INVALID', 'AMBIGUOUS_YEAR_STATE', 'COURSE_SUBJECT_UNMATCHED', 'COURSE_SUBJECT_AMBIGUOUS',
        'BRANCH_CODE_UNMATCHED', 'BACKFILL_EXCEPTION', 'SEED_ASSUMPTION', 'WINDOW_KEY_CONFLICT',
    ];

    protected $table = 'academic_review_items';

    public $timestamps = false;

    protected $fillable = ['kind', 'entity_type', 'entity_id', 'detail', 'created_at'];

    protected $casts = [
        'detail' => 'array',
        'resolved_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::deleting(function () {
            throw new LogicException('عناصر المراجعة لا تُحذف؛ تُغلق بالتسوية فقط.');
        });
    }

    public function resolve(?int $userId, string $note): void
    {
        $this->forceFill([
            'resolved_at' => now(),
            'resolved_by' => $userId,
            'resolution_note' => $note,
        ])->save();
    }
}
