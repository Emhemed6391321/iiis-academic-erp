<?php

namespace App\Models\Marks;

use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

/** The hall and place of one enrollment in one exam season; an empty hall means the place was cancelled. */
class ExamSeating extends Model
{
    use BelongsToBranch;

    protected $table = 'exam_seatings';

    protected $guarded = ['id'];

    protected $casts = ['place' => 'integer'];
}
