<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Append-only local trail of an issued document's life (the protected audit ledger stays the 001 table). */
class IssuedDocumentEvent extends Model
{
    use AppendOnly;

    public const EVENTS = ['ISSUED', 'PRINTED', 'DOWNLOADED', 'CENTRAL_APPROVED', 'REISSUED', 'REVOKED', 'VOIDED', 'SOURCE_CHANGED', 'INTEGRITY_FAILED'];

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['meta' => 'array', 'created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(function (self $event): void {
            if (! in_array($event->event, self::EVENTS, true)) {
                throw new LogicException('حدث وثيقة غير معرّف: ' . $event->event);
            }
            $event->created_at ??= now();
        });
        $refuse = function (): void {
            throw new LogicException('أحداث الوثيقة للإضافة فقط ولا تُعدَّل ولا تُحذف.');
        };
        static::updating($refuse);
        static::deleting($refuse);
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(IssuedDocument::class, 'issued_document_id');
    }
}
