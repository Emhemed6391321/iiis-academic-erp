<?php

namespace App\Models\Teachers;

use App\Models\Concerns\NeverDeleted;
use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TeacherSubstitution extends Model
{
    use BelongsToBranch, NeverDeleted;

    protected $table = 'teacher_substitutions';

    protected $guarded = ['id'];

    protected $casts = ['record_date' => 'date:Y-m-d', 'active_slot' => 'integer'];

    /** Not limited by the teacher scope: the row keeps both names after either teacher moves away. */
    public function absentTeacher(): BelongsTo { return $this->belongsTo(Teacher::class, 'absent_teacher_id')->withoutGlobalScopes(); }
    public function substitute(): BelongsTo { return $this->belongsTo(Teacher::class, 'substitute_teacher_id')->withoutGlobalScopes(); }
    public function entry(): BelongsTo { return $this->belongsTo(TimetableEntry::class, 'timetable_entry_id'); }
    public function period(): BelongsTo { return $this->belongsTo(TeachingPeriod::class, 'teaching_period_id'); }
}
