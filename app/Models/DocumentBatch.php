<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** A batch-issuing request (feature 006 T069). Progress only; the issued documents themselves live in issued_documents. Never deleted. */
class DocumentBatch extends Model
{
    public const STATUS_PENDING = 'PENDING';
    public const STATUS_PROCESSING = 'PROCESSING';
    public const STATUS_DONE = 'DONE';
    public const STATUSES = [self::STATUS_PENDING, self::STATUS_PROCESSING, self::STATUS_DONE];

    protected $guarded = ['id'];

    protected $casts = ['request' => 'array', 'results' => 'array', 'failures' => 'array', 'finished_at' => 'datetime', 'done' => 'integer', 'total' => 'integer'];

    protected static function booted(): void
    {
        static::saving(function (self $batch): void {
            if (! in_array($batch->status, self::STATUSES, true)) {
                throw new LogicException('حالة دفعة غير صالحة: ' . $batch->status);
            }
        });
        static::deleting(fn () => throw new LogicException('دفعات الإصدار لا تُحذف.'));
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class, 'document_type_id');
    }
}
