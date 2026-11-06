<?php

namespace App\Models;

use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RegistrationDraft extends Model
{
    use BelongsToBranch;

    public const STATUS_DRAFT = 'DRAFT';
    public const STATUS_CONVERTED = 'CONVERTED';
    public const STATUS_DISCARDED = 'DISCARDED';

    protected $fillable = [
        'branch_id', 'created_by', 'status', 'current_step', 'title', 'payload', 'identity_key', 'student_id', 'last_saved_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'last_saved_at' => 'datetime',
    ];

    public function files(): HasMany
    {
        return $this->hasMany(RegistrationDraftFile::class, 'draft_id');
    }
}
