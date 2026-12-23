<?php

namespace App\Models\Teachers;

use App\Models\Concerns\NeverDeleted;
use App\Models\Scopes\TeacherVisibilityScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TeacherQualification extends Model
{
    use NeverDeleted;

    protected $guarded = ['id'];

    protected $casts = ['cancelled_at' => 'datetime', 'year' => 'integer', 'hours' => 'integer'];

    protected static function booted(): void
    {
        static::addGlobalScope(new TeacherVisibilityScope());
    }

    public function teacher(): BelongsTo { return $this->belongsTo(Teacher::class); }
}
