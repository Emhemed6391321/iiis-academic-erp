<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A digital book or a note of a subject (PDF). Read by the staff once approved; stopped, never deleted. */
class DigitalBook extends Model
{
    public const KINDS = ['book' => 'كتاب', 'note' => 'مذكرة'];

    public const WAITING = 'waiting';

    public const APPROVED = 'approved';

    public const STOPPED = 'stopped';

    protected $guarded = ['id'];

    protected $casts = ['subject_id' => 'integer', 'version' => 'integer', 'file_size' => 'integer', 'opens' => 'integer', 'approved_at' => 'datetime'];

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
