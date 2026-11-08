<?php

namespace App\Models\Import;

use App\Services\Safety\SerialNumberAllocator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;
use LogicException;

/**
 * One uploaded file and its life: uploaded -> parsing -> parsed -> validating -> validated -> (needs_review) -> approved
 * -> executing <-> failed -> executed -> rolling_back -> rolled_back; rejected from any state before approved.
 * The vocabulary lives here, not in the database (Constitution VIII). A batch is never deleted.
 */
class ImportBatch extends Model
{
    public const STATUSES = [
        'uploaded', 'parsing', 'parsed', 'validating', 'validated', 'needs_review', 'approved', 'executing', 'executed',
        'failed', 'rejected', 'rolling_back', 'rolled_back',
    ];

    /** convert/parse/validate/completeness are the staging phases (no live write); the rest are the execution phases. */
    public const STAGING_PHASES = ['convert', 'parse', 'validate', 'completeness'];

    public const PHASES = ['convert', 'parse', 'validate', 'completeness', 'students', 'legacy', 'enrollments', 'marks', 'results', 'numbering', 'discrepancy', 'done'];

    public const TEMPLATE_TYPES = ['students', 'enrollments', 'marks'];

    /** from => allowed next states */
    public const TRANSITIONS = [
        'uploaded' => ['parsing', 'rejected'],
        'parsing' => ['parsed', 'failed', 'rejected'],
        'parsed' => ['validating', 'rejected'],
        'validating' => ['validated', 'failed', 'rejected'],
        'validated' => ['needs_review', 'approved', 'rejected'],
        'needs_review' => ['validating', 'approved', 'rejected'],
        'approved' => ['executing'],
        'executing' => ['executed', 'failed'],
        'failed' => ['executing', 'rolling_back'],
        'executed' => ['rolling_back'],
        'rolling_back' => ['rolled_back', 'failed'],
        'rejected' => [],
        'rolled_back' => [],
    ];

    protected $table = 'import_batches';

    protected $guarded = ['id'];

    protected $casts = [
        'approved_at' => 'datetime',
        'warnings_ack_at' => 'datetime',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'rolled_back_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $batch): void {
            if (! in_array($batch->status, self::STATUSES, true)) {
                throw new InvalidArgumentException("حالة دفعة الاستيراد غير معروفة: {$batch->status}");
            }
            if ($batch->phase !== null && ! in_array($batch->phase, self::PHASES, true)) {
                throw new InvalidArgumentException("مرحلة دفعة الاستيراد غير معروفة: {$batch->phase}");
            }
            if (! in_array($batch->template_type, self::TEMPLATE_TYPES, true)) {
                throw new InvalidArgumentException("نوع قالب الاستيراد غير معروف: {$batch->template_type}");
            }
        });
        static::deleting(function (): void {
            throw new LogicException('دفعة الاستيراد لا تُحذف؛ يُتراجع عنها بسبب مكتوب.');
        });
    }

    /**
     * Creates a batch with the next IMP-YYYY-NNNN number (001 SerialNumberAllocator: unique index + retry).
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function createWithNumber(array $attributes): self
    {
        $attributes += ['status' => 'uploaded'];
        $prefix = 'IMP-' . now()->format('Y') . '-';

        return app(SerialNumberAllocator::class)->issue('import_batches', 'public_no', $prefix, 4, function (string $number) use ($attributes) {
            return self::query()->create($attributes + ['public_no' => $number]);
        });
    }

    public function canTransitionTo(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }

    /** Moves to $status or throws; the caller audits the event that matches the move. */
    public function transitionTo(string $status): self
    {
        if (! $this->canTransitionTo($status)) {
            throw new LogicException("انتقال غير مسموح لدفعة الاستيراد {$this->public_no}: {$this->status} إلى {$status}.");
        }
        $this->status = $status;
        $this->save();

        return $this;
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_batch_id');
    }

    public function rows(): HasMany
    {
        return $this->hasMany(ImportRow::class, 'import_batch_id');
    }

    public function issues(): HasMany
    {
        return $this->hasMany(ImportIssue::class, 'import_batch_id');
    }
}
