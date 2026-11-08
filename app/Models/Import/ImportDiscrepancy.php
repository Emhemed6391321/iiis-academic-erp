<?php

namespace App\Models\Import;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;
use LogicException;

/** Official (as issued) versus computed (rule engine) difference for an imported year; review never changes the official result. */
class ImportDiscrepancy extends Model
{
    public const REVIEW_STATUSES = ['open', 'accepted_official', 'escalated'];

    protected $table = 'import_discrepancies';

    protected $guarded = ['id'];

    protected $casts = ['reviewed_at' => 'datetime'];

    protected static function booted(): void
    {
        static::saving(function (self $d): void {
            if (! in_array($d->review_status, self::REVIEW_STATUSES, true)) {
                throw new InvalidArgumentException("حالة مراجعة الفرق غير معروفة: {$d->review_status}");
            }
        });
        static::deleting(function (): void {
            throw new LogicException('فرق النتائج لا يُحذف.');
        });
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class, 'import_batch_id');
    }
}
