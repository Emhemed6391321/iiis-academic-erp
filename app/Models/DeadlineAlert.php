<?php

namespace App\Models;

use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class DeadlineAlert extends Model
{
    use BelongsToBranch;

    protected $fillable = [
        'window_id', 'branch_id', 'threshold_days', 'effective_end_at', 'status', 'notice_id', 'sent_at',
    ];

    protected $casts = [
        'effective_end_at' => 'datetime',
        'sent_at' => 'datetime',
    ];
}
