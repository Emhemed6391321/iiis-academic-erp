<?php

namespace App\Models\Books;

use App\Models\Subject;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A paper textbook of a subject (the study year is the subject's). Switched off, never deleted. */
class Textbook extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['is_active' => true];

    protected $casts = ['subject_id' => 'integer', 'is_active' => 'boolean'];

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }
}
