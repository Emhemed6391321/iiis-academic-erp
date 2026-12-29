<?php

namespace App\Models;

use App\Exceptions\Academic\RuleSetException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One version of a year's rule set (data-model 2.5, research R5).
 *
 * Immutability guard (constitution II, SC-005): only a DRAFT row can be written. The service performs the sanctioned
 * transitions (publish, withdraw, freeze, first use) inside {@see self::transition()}; a FROZEN row accepts no write at
 * all, not even from the service. Versions are never deleted.
 *
 * @property int $id
 * @property int $rule_set_id
 * @property int $version_no
 * @property string $status
 * @property array $policy
 * @property ?array $snapshot
 * @property ?string $content_hash
 * @property int $row_version
 */
class RuleSetVersion extends Model
{
    public const DRAFT = 'DRAFT';
    public const PUBLISHED = 'PUBLISHED';
    public const FROZEN = 'FROZEN';

    private static int $transitionDepth = 0;

    protected $fillable = [
        'rule_set_id', 'version_no', 'status', 'policy', 'policy_schema_version', 'snapshot', 'content_hash', 'row_version',
        'copied_from_version_id', 'change_reason', 'created_by', 'published_by', 'frozen_by', 'published_at', 'frozen_at',
        'superseded_at', 'first_used_at', 'freeze_ref', 'notes',
    ];

    protected $casts = [
        'policy' => 'array',
        'snapshot' => 'array',
        'policy_schema_version' => 'integer',
        'row_version' => 'integer',
        'version_no' => 'integer',
        'published_at' => 'datetime',
        'frozen_at' => 'datetime',
        'superseded_at' => 'datetime',
        'first_used_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $version): void {
            if (! $version->exists) {
                return;
            }
            $original = (string) $version->getOriginal('status');
            if ($original === self::FROZEN) {
                throw new RuleSetException('FROZEN_IMMUTABLE', 'الإصدار مجمّد بعد الاعتماد المركزي ولا يقبل أي تعديل.');
            }
            if ($original !== self::DRAFT && self::$transitionDepth === 0) {
                throw new RuleSetException('VERSION_NOT_EDITABLE', 'الإصدار منشور ولا يُعدَّل مباشرة؛ اسحبه إلى مسودة أو أنشئ إصداراً جديداً.');
            }
        });

        static::deleting(function (): void {
            throw new RuleSetException('VERSION_NOT_EDITABLE', 'إصدارات القواعد سجلات أكاديمية ولا تُحذف.');
        });
    }

    /**
     * Runs a sanctioned state transition (used by RuleSetVersionService only). The depth counter is restored even when
     * the callback throws.
     *
     * @template T
     *
     * @param  callable():T  $callback
     * @return T
     */
    public static function transition(callable $callback): mixed
    {
        self::$transitionDepth++;
        try {
            return $callback();
        } finally {
            self::$transitionDepth--;
        }
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    public function ruleSet(): BelongsTo
    {
        return $this->belongsTo(RuleSet::class);
    }

    public function rules(): HasMany
    {
        return $this->hasMany(SubjectRule::class, 'rule_set_version_id');
    }
}
