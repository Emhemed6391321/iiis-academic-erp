<?php

namespace App\Models\Teachers;

use App\Models\Concerns\NeverDeleted;
use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class TimetableEntry extends Model
{
    use BelongsToBranch, NeverDeleted;

    protected $table = 'timetable_entries';

    protected $guarded = ['id'];

    protected $casts = ['weekday' => 'integer', 'valid_from' => 'date:Y-m-d', 'valid_to' => 'date:Y-m-d', 'active_slot' => 'integer'];

    /** Not limited by the teacher scope: a row of this branch keeps the name of a teacher who has since moved away. */
    public function teacher(): BelongsTo { return $this->belongsTo(Teacher::class)->withoutGlobalScopes(); }
    public function teachingClass(): BelongsTo { return $this->belongsTo(TeachingClass::class); }
    public function assignment(): BelongsTo { return $this->belongsTo(TeachingAssignment::class, 'teaching_assignment_id'); }
    public function period(): BelongsTo { return $this->belongsTo(TeachingPeriod::class, 'teaching_period_id'); }

    /** The lessons in force on a date (Y-m-d). */
    public function scopeOnDate(Builder $q, string $date): Builder
    {
        return $q->where('timetable_entries.weekday', Carbon::parse($date)->dayOfWeek)
            ->whereDate('timetable_entries.valid_from', '<=', $date)
            ->where(fn (Builder $w) => $w->whereNull('timetable_entries.valid_to')->orWhereDate('timetable_entries.valid_to', '>=', $date));
    }
}
