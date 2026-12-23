<?php

namespace App\Models\Marks;

use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

/** An invigilation or grading committee of a branch for one exam season; members are [{name, role, hall_id}]. */
class ExamCommittee extends Model
{
    use BelongsToBranch;

    protected $table = 'exam_committees';

    protected $guarded = ['id'];

    protected $casts = ['members' => 'array', 'is_active' => 'boolean'];
}
