<?php

namespace App\Models\Import;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** A decided overwrite of an existing student's field by an import (old value kept so a rollback can restore it). */
class ImportFieldChange extends Model
{
    protected $table = 'import_field_changes';

    protected $guarded = ['id'];

    protected $casts = ['reverted_at' => 'datetime', 'revert_conflict' => 'boolean'];

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('سجل تعديل الحقل لا يُحذف.');
        });
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class, 'import_batch_id');
    }
}
