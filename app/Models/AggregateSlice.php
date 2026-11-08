<?php

namespace App\Models;

use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One (year, branch, level, round) slice of derived report aggregates (feature 008). Derived and rebuildable from
 * ResultsReadModel, never an academic record; rebuilds upsert and zero stale keys, nothing is deleted.
 */
class AggregateSlice extends Model
{
    use BelongsToBranch;

    public const STATUS_OK = 'OK';
    public const STATUS_STALE = 'STALE';
    public const STATUS_BUILDING = 'BUILDING';
    public const STATUS_FAILED = 'FAILED';
    public const APPROVED = 'APPROVED';
    public const PRELIMINARY = 'PRELIMINARY';
    public const NONE = 'NONE';

    protected $table = 'aggregate_slices';

    protected $guarded = ['id'];

    protected $casts = ['is_partial' => 'boolean', 'built_at' => 'datetime', 'generation' => 'integer'];

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('شرائح التقارير المشتقة لا تُحذف؛ تُصفَّر وتُعاد بناؤها.');
        });
    }
}
