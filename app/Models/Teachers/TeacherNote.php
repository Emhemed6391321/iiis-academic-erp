<?php

namespace App\Models\Teachers;

use App\Models\Concerns\NeverDeleted;
use App\Models\Scopes\TeacherVisibilityScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TeacherNote extends Model
{
    use NeverDeleted;

    protected $guarded = ['id'];

    protected $casts = ['cancelled_at' => 'datetime'];

    protected static function booted(): void
    {
        static::addGlobalScope(new TeacherVisibilityScope());
    }

    public function teacher(): BelongsTo { return $this->belongsTo(Teacher::class); }
    public function author(): BelongsTo { return $this->belongsTo(User::class, 'author_id'); }
}
