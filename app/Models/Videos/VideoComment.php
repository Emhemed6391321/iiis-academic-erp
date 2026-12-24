<?php

namespace App\Models\Videos;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A comment under a video. The administration hides it; it is never deleted. */
class VideoComment extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['hidden_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function video(): BelongsTo
    {
        return $this->belongsTo(Video::class);
    }
}
