<?php

namespace App\Models\Import;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;
use LogicException;

/** One staged file row: raw values as read, its validation status and the live record it produced. Never deleted. */
class ImportRow extends Model
{
    public const ROW_TYPES = ['student', 'legacy_number', 'enrollment', 'mark', 'result'];

    public const STATUSES = ['pending', 'valid', 'invalid', 'held', 'skipped', 'committed', 'voided'];

    public const ACTIONS = ['create', 'link', 'skip', 'hold'];

    public const MATCH_STATUSES = ['none', 'exact', 'needs_review', 'conflict', 'resolved'];

    protected $table = 'import_rows';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::saving(function (self $row): void {
            foreach ([['row_type', self::ROW_TYPES], ['status', self::STATUSES], ['planned_action', self::ACTIONS], ['match_status', self::MATCH_STATUSES]] as [$field, $allowed]) {
                if ($row->{$field} !== null && ! in_array($row->{$field}, $allowed, true)) {
                    throw new InvalidArgumentException("قيمة غير معروفة في صف الاستيراد ({$field}): {$row->{$field}}");
                }
            }
        });
        static::deleting(function (): void {
            throw new LogicException('صف الاستيراد لا يُحذف.');
        });
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class, 'import_batch_id');
    }
}
