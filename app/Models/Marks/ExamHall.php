<?php

namespace App\Models\Marks;

use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

/** An exam hall of a branch; switched off, never deleted. */
class ExamHall extends Model
{
    use BelongsToBranch;

    protected $table = 'exam_halls';

    protected $guarded = ['id'];

    protected $casts = ['capacity' => 'integer', 'is_active' => 'boolean'];
}
