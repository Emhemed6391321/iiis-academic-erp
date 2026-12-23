<?php

namespace App\Models\Teachers;

use App\Models\Branch;
use App\Models\Concerns\NeverDeleted;
use App\Models\Scopes\TeacherVisibilityScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The teacher's work in one branch: one open primary posting, plus open additional postings. Written by TeacherPostingService only. */
class TeacherPosting extends Model
{
    use NeverDeleted;

    protected $guarded = ['id'];

    protected $casts = ['start_date' => 'date:Y-m-d', 'end_date' => 'date:Y-m-d', 'is_primary' => 'boolean', 'active_slot' => 'integer', 'primary_slot' => 'integer'];

    protected static function booted(): void
    {
        static::addGlobalScope(new TeacherVisibilityScope());
    }

    public function teacher(): BelongsTo { return $this->belongsTo(Teacher::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
}
