<?php

namespace App\Models\Teachers;

use App\Models\Concerns\NeverDeleted;
use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReserveDuty extends Model
{
    use BelongsToBranch, NeverDeleted;

    protected $table = 'teacher_reserve_duties';

    protected $guarded = ['id'];

    protected $casts = ['weekday' => 'integer', 'started_on' => 'date:Y-m-d', 'ended_on' => 'date:Y-m-d', 'active_slot' => 'integer'];

    /** Not limited by the teacher scope: a row of this branch keeps the name of a teacher who has since moved away. */
    public function teacher(): BelongsTo { return $this->belongsTo(Teacher::class)->withoutGlobalScopes(); }
    public function period(): BelongsTo { return $this->belongsTo(TeachingPeriod::class, 'teaching_period_id'); }
}
