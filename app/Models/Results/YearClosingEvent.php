<?php

namespace App\Models\Results;

use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only record of closing or reopening an academic year. Append-only at three layers: model hooks, AppendOnlyBuilder and the database trigger.
 */
class YearClosingEvent extends Model
{
    use AppendOnly;

    public const ACTION_CLOSE = 'CLOSE';
    public const ACTION_REOPEN = 'REOPEN';
    public const ACTIONS = [self::ACTION_CLOSE, self::ACTION_REOPEN];
    public const BASIS_ALL_ROLLED = 'ALL_ROLLED';
    public const BASIS_CENTRAL_DECISION = 'CENTRAL_DECISION';
    public const BASES = [self::BASIS_ALL_ROLLED, self::BASIS_CENTRAL_DECISION];

    public $timestamps = false;

    protected $table = 'year_closing_events';

    protected $guarded = ['id'];

    protected $casts = ['created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(function (self $event): void {
            $event->created_at ??= now();
        });
        $refuse = function (): void {
            throw new LogicException('أحداث إغلاق العام للإضافة فقط ولا تُعدَّل ولا تُحذف.');
        };
        static::updating($refuse);
        static::deleting($refuse);
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(\App\Models\AcademicYear::class, 'academic_year_id');
    }
}
