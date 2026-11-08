<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Append-only log of exports and named-list runs (feature 008, FR-022). */
class ReportRun extends Model
{
    use AppendOnly;

    public const UPDATED_AT = null;

    protected $table = 'report_runs';

    protected $guarded = ['id'];

    protected $casts = ['filters' => 'array', 'is_named_list' => 'boolean'];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('سجل تشغيل التقارير للإضافة فقط.');
        });
        static::deleting(function (): void {
            throw new LogicException('سجل تشغيل التقارير للإضافة فقط.');
        });
    }
}
