<?php

namespace App\Models;

use App\Services\Academic\SubjectNameNormalizer;
use App\Services\Teachers\TeacherFileService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A document of the library (PDF). Read by the staff once approved; stopped, never deleted. */
class DigitalBook extends Model
{
    public const KINDS = ['book' => 'كتاب', 'note' => 'مذكرة', 'curriculum' => 'منهج', 'decision' => 'قرار', 'regulation' => 'لائحة'];

    /** These belong to a subject; the others may name a study year or none. */
    public const OF_SUBJECT = ['book', 'note'];

    public const WAITING = 'waiting';

    public const APPROVED = 'approved';

    public const STOPPED = 'stopped';

    protected $guarded = ['id'];

    protected $casts = ['subject_id' => 'integer', 'study_year_id' => 'integer', 'category_id' => 'integer', 'hq_only' => 'boolean', 'issued_on' => 'date', 'downloads' => 'integer', 'version' => 'integer', 'file_size' => 'integer', 'opens' => 'integer', 'approved_at' => 'datetime'];

    /** The form both the stored text and the searched words are compared in: no hamza, diacritics or case, Latin digits. */
    public static function fold(string $text): string
    {
        return mb_strtolower(SubjectNameNormalizer::normalize(TeacherFileService::latinDigits($text)));
    }

    protected static function booted(): void
    {
        static::saving(fn (self $b) => $b->search_text = self::fold(implode(' ', [$b->title, $b->author, $b->reference_no, $b->description])));
    }

    /** Those who upload or approve see everything; the rest what is approved, and what is kept to the administration only from there. */
    public static function seesAll(User $user): bool
    {
        return $user->hasPermission('digital_books.manage|digital_books.approve');
    }

    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! self::seesAll($user)) {
            $query->where('status', self::APPROVED)->when(! $user->hasGlobalAccessScope(), fn ($q) => $q->where('hq_only', false));
        }
    }

    public function studyYear(): BelongsTo
    {
        return $this->belongsTo(StudyYear::class);
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
