<?php

namespace App\Models\Import;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;
use LogicException;

/** One validation finding (blocker or warning) against a staged row; codes are listed in contracts/validation-codes.md. */
class ImportIssue extends Model
{
    public const BLOCKER = 'blocker';

    public const WARNING = 'warning';

    protected $table = 'import_issues';

    protected $guarded = ['id'];

    protected $casts = ['resolved_at' => 'datetime'];

    protected static function booted(): void
    {
        static::saving(function (self $issue): void {
            if (! in_array($issue->severity, [self::BLOCKER, self::WARNING], true)) {
                throw new InvalidArgumentException("درجة ملاحظة التحقق غير معروفة: {$issue->severity}");
            }
        });
        static::deleting(function (): void {
            throw new LogicException('ملاحظة التحقق لا تُحذف.');
        });
    }

    public function row(): BelongsTo
    {
        return $this->belongsTo(ImportRow::class, 'import_row_id');
    }
}
