<?php

namespace App\Models\Import;

use App\Models\Student;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;
use LogicException;

/**
 * A student's old study number, kept forever as text with its leading zeros (client decision). A rollback sets
 * import_voided_at; a row is never deleted. A student may hold several (a number changes between institutes).
 */
class LegacyStudyNumber extends Model
{
    public const SOURCES = ['import', 'manual'];

    protected $table = 'legacy_study_numbers';

    protected $guarded = ['id'];

    protected $casts = ['import_voided_at' => 'datetime'];

    protected static function booted(): void
    {
        static::saving(function (self $n): void {
            if (! in_array($n->source, self::SOURCES, true)) {
                throw new InvalidArgumentException("مصدر رقم القيد القديم غير معروف: {$n->source}");
            }
            if (! is_string($n->number) || trim($n->number) === '') {
                throw new InvalidArgumentException('رقم القيد القديم يُخزَّن نصاً غير فارغ.');
            }
        });
        static::deleting(function (): void {
            throw new LogicException('رقم القيد القديم لا يُحذف.');
        });
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class)->withoutGlobalScopes();
    }
}
