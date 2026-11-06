<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RegistrationDraftFile extends Model
{
    protected $fillable = [
        'draft_id', 'slot', 'label', 'original_name', 'vault_path', 'mime_type', 'file_size', 'file_hash', 'uploaded_by',
    ];

    public function draft(): BelongsTo
    {
        return $this->belongsTo(RegistrationDraft::class, 'draft_id');
    }
}
