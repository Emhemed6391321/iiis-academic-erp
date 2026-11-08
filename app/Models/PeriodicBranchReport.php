<?php

namespace App\Models;

use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** The branch's own periodic report (feature 008 US7). Updates are audited; the row is never deleted. */
class PeriodicBranchReport extends Model
{
    use BelongsToBranch;

    protected $table = 'periodic_branch_reports';

    protected $guarded = ['id'];

    protected $casts = ['actual_start_date' => 'date:Y-m-d', 'partial_exams' => 'array', 'classes_per_stage' => 'array', 'submitted_at' => 'datetime'];

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('التقرير الدوري للفرع لا يُحذف.');
        });
    }
}
