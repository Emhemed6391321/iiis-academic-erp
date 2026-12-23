<?php

namespace App\Models\Teachers;

use App\Models\Concerns\NeverDeleted;
use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class TeachingPeriod extends Model
{
    use BelongsToBranch, NeverDeleted;

    protected $table = 'teaching_periods';

    protected $guarded = ['id'];

    protected $casts = ['period_no' => 'integer', 'is_active' => 'boolean'];
}
