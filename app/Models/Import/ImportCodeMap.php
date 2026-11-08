<?php

namespace App\Models\Import;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;

/** A line of a code table (old file code -> this system's record). Deactivated, never deleted; every edit is audited by its service. */
class ImportCodeMap extends Model
{
    public const TYPES = ['branch', 'subject', 'enrollment_type', 'gender', 'section', 'year'];

    protected $table = 'import_code_maps';

    protected $guarded = ['id'];

    protected $casts = ['is_active' => 'boolean'];

    protected static function booted(): void
    {
        static::saving(function (self $map): void {
            if (! in_array($map->map_type, self::TYPES, true)) {
                throw new InvalidArgumentException("نوع جدول الرموز غير معروف: {$map->map_type}");
            }
        });
        static::deleting(function (): void {
            throw new LogicException('سطر جدول الرموز لا يُحذف؛ يُعطَّل فقط.');
        });
    }
}
