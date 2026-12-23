<?php

namespace App\Models\Teachers;

use App\Models\Course;
use App\Models\Concerns\NeverDeleted;
use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TeachingAssignment extends Model
{
    use BelongsToBranch, NeverDeleted;

    protected $table = 'teaching_assignments';

    protected $guarded = ['id'];

    protected $casts = ['weekly_periods' => 'integer', 'started_on' => 'date:Y-m-d', 'ended_on' => 'date:Y-m-d', 'active_slot' => 'integer'];

    /** Not limited by the teacher scope: a row of this branch keeps the name of a teacher who has since moved away. */
    public function teacher(): BelongsTo { return $this->belongsTo(Teacher::class)->withoutGlobalScopes(); }
    public function teachingClass(): BelongsTo { return $this->belongsTo(TeachingClass::class); }
    public function course(): BelongsTo { return $this->belongsTo(Course::class); }
    public function entries(): HasMany { return $this->hasMany(TimetableEntry::class); }
    public function openEntries(): HasMany { return $this->hasMany(TimetableEntry::class)->where('active_slot', 1); }
}
