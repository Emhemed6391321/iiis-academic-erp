<?php

namespace App\Models\Teachers;

use App\Models\Concerns\NeverDeleted;
use App\Models\Scopes\TeacherVisibilityScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TeacherDocument extends Model
{
    use NeverDeleted;

    protected $guarded = ['id'];

    protected $hidden = ['vault_path', 'file_hash'];

    protected static function booted(): void
    {
        static::addGlobalScope(new TeacherVisibilityScope());
    }

    public function teacher(): BelongsTo { return $this->belongsTo(Teacher::class); }
    public function uploader(): BelongsTo { return $this->belongsTo(User::class, 'uploaded_by'); }
}
