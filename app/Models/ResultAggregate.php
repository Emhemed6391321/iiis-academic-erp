<?php

namespace App\Models;

use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Student-level aggregate row of a slice (feature 008). Derived; never deleted, stale keys are zeroed. */
class ResultAggregate extends Model
{
    use BelongsToBranch;

    protected $table = 'result_aggregates';

    protected $guarded = ['id'];

    protected $casts = ['is_blind' => 'boolean', 'students_count' => 'integer'];

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('المجاميع المشتقة لا تُحذف؛ تُصفَّر وتُعاد بناؤها.');
        });
    }
}
