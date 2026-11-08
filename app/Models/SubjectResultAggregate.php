<?php

namespace App\Models;

use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Subject-level aggregate row of a slice (feature 008). Derived; never deleted, stale keys are zeroed. */
class SubjectResultAggregate extends Model
{
    use BelongsToBranch;

    protected $table = 'subject_result_aggregates';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('المجاميع المشتقة لا تُحذف؛ تُصفَّر وتُعاد بناؤها.');
        });
    }
}
