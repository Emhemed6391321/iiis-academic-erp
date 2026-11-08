<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** The immutable archive snapshot of an issued document (feature 006). Append-only at three layers: model hooks, builder, trigger. */
class IssuedDocumentSnapshot extends Model
{
    use AppendOnly;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['signatories' => 'array', 'template_config' => 'array', 'created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(function (self $snapshot): void {
            $snapshot->created_at ??= now();
        });
        $refuse = function (): void {
            throw new LogicException('اللقطة الأرشيفية للوثيقة للإضافة فقط ولا تُعدَّل ولا تُحذف.');
        };
        static::updating($refuse);
        static::deleting($refuse);
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(IssuedDocument::class, 'issued_document_id');
    }
}
