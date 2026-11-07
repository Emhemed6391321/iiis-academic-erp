<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * The single rule set of one academic year (data-model 2.4); its content lives in versions. Never deleted.
 *
 * @property int $id
 * @property int $academic_year_id
 * @property ?string $notes
 */
class RuleSet extends Model
{
    protected $fillable = ['academic_year_id', 'notes'];

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('حزمة القواعد سجل أكاديمي ولا تُحذف.');
        });
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(RuleSetVersion::class)->orderBy('version_no');
    }
}
