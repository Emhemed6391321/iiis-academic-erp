<?php

namespace App\Models\Marks;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Central-only confidential (blind-marking) number of an enrollment. Deliberately WITHOUT the branch scope: access is
 * decided by the marks.confidential_manage permission alone, and branch endpoints never select it.
 */
class ConfidentialNumber extends Model
{
    protected $table = 'confidential_numbers';

    protected $guarded = ['id'];

    protected $casts = ['entered_at' => 'datetime'];

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('الرقم السري لا يُحذف.');
        });
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(\App\Models\StudentEnrollment::class, 'enrollment_id');
    }
}
