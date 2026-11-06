<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdministrativeRequestFile extends Model
{
    protected $fillable = [
        'request_id', 'slot', 'label', 'original_name', 'vault_path', 'mime_type', 'file_size', 'file_hash', 'uploaded_by',
    ];

    public function request(): BelongsTo
    {
        return $this->belongsTo(AdministrativeRequest::class, 'request_id');
    }
}
