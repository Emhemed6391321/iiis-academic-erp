<?php

namespace App\Models\Videos;

use App\Models\Subject;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A video of a subject, or of staff training when it has no subject. Switched off, never deleted. */
class Video extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['is_active' => true, 'file_size' => 0, 'duration' => 0];

    protected $casts = ['subject_id' => 'integer', 'is_active' => 'boolean', 'file_size' => 'integer', 'duration' => 'integer', 'ready_at' => 'datetime'];

    /** Uploaded in full and switched on. */
    public function scopeShown(Builder $query): void
    {
        $query->where('is_active', true)->whereNotNull('ready_at');
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function likes(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'video_likes')->withTimestamps();
    }

    public function comments(): HasMany
    {
        return $this->hasMany(VideoComment::class);
    }

    public function views(): HasMany
    {
        return $this->hasMany(VideoView::class);
    }

    public function classLabel(): string
    {
        return $this->subject === null ? 'تدريب للموظفين' : $this->subject->default_name . ' - ' . $this->subject->studyYear->name;
    }

    /** 40 => 0:40, 75 => 1:15, 3700 => 1:01:40 */
    public function length(): string
    {
        return $this->duration >= 3600 ? gmdate('G:i:s', $this->duration) : intdiv($this->duration, 60) . gmdate(':s', $this->duration);
    }
}
