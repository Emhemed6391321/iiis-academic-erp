<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One transition in the annual-status chain of an enrollment (data-model 2.8). Append-only at three layers:
 * model hooks, AppendOnlyBuilder and the database trigger installed by migration 2026_11_20_000010.
 */
class EnrollmentStatusChange extends Model
{
    use AppendOnly;

    public $timestamps = false;

    protected $table = 'enrollment_status_changes';

    protected $fillable = ['enrollment_id', 'from_status', 'to_status', 'reason', 'changed_by', 'created_at'];

    protected $casts = ['created_at' => 'datetime'];

    protected static function booted(): void
    {
        $refuse = function (): void {
            throw new LogicException('سلسلة تغيير حالة القيد للإضافة فقط ولا تُعدَّل ولا تُحذف.');
        };
        static::updating($refuse);
        static::deleting($refuse);
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(StudentEnrollment::class, 'enrollment_id');
    }
}
