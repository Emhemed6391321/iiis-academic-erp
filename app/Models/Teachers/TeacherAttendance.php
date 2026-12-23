<?php

namespace App\Models\Teachers;

use App\Models\Concerns\NeverDeleted;
use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TeacherAttendance extends Model
{
    use BelongsToBranch, NeverDeleted;

    protected $table = 'teacher_attendance';

    protected $guarded = ['id'];

    protected $casts = ['record_date' => 'date:Y-m-d', 'late_minutes' => 'integer'];

    /** Not limited by the teacher scope: a row of this branch keeps the name of a teacher who has since moved away. */
    public function teacher(): BelongsTo { return $this->belongsTo(Teacher::class)->withoutGlobalScopes(); }
}
