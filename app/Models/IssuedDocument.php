<?php

namespace App\Models;

use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * An archived official document (feature 006). No SoftDeletes and no delete: revoking or re-issuing is the only way out.
 *
 * Immutability (data-model): once the row leaves ISSUING only the columns in LIFECYCLE_COLUMNS may change; while ISSUING the
 * archive columns are filled in once (file, hash, status) by the issuance service. The status follows TRANSITIONS.
 */
class IssuedDocument extends Model
{
    use BelongsToBranch;

    public const STATUS_ISSUING = 'ISSUING';
    public const STATUS_PENDING_CENTRAL = 'PENDING_CENTRAL';
    public const STATUS_VALID = 'VALID';
    public const STATUS_REVOKED = 'REVOKED';
    public const STATUS_REISSUED = 'REISSUED';
    public const STATUS_VOID = 'VOID';
    public const STATUSES = [self::STATUS_ISSUING, self::STATUS_PENDING_CENTRAL, self::STATUS_VALID, self::STATUS_REVOKED, self::STATUS_REISSUED, self::STATUS_VOID];

    public const TRANSITIONS = [
        self::STATUS_ISSUING => [self::STATUS_VALID, self::STATUS_PENDING_CENTRAL, self::STATUS_VOID],
        self::STATUS_PENDING_CENTRAL => [self::STATUS_VALID, self::STATUS_REVOKED],
        self::STATUS_VALID => [self::STATUS_REVOKED, self::STATUS_REISSUED],
        self::STATUS_REVOKED => [],
        self::STATUS_REISSUED => [],
        self::STATUS_VOID => [],
    ];

    /** Columns that may change after the document left ISSUING. */
    public const LIFECYCLE_COLUMNS = [
        'status', 'revoked_by', 'revoked_at', 'revoke_reason', 'approved_central_by', 'approved_central_at',
        'source_changed_at', 'print_count', 'updated_at',
    ];

    /** Columns filled in exactly once while the row is ISSUING. */
    public const ARCHIVE_COLUMNS = ['file_path', 'file_sha256', 'file_size', 'hash_signature', 'result_label'];

    protected $guarded = ['id'];

    protected $casts = [
        'issued_at' => 'datetime',
        'approved_central_at' => 'datetime',
        'revoked_at' => 'datetime',
        'source_changed_at' => 'datetime',
        'print_count' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $doc): void {
            if ($doc->status !== self::STATUS_ISSUING) {
                throw new LogicException('الوثيقة تُنشأ بحالة ISSUING فقط.');
            }
        });

        static::updating(function (self $doc): void {
            $original = (string) $doc->getOriginal('status');
            $dirty = array_keys($doc->getDirty());

            $status = (string) $doc->status;
            if (! in_array($status, self::STATUSES, true)) {
                throw new LogicException("حالة وثيقة غير صالحة: {$status}");
            }
            if ($status !== $original && ! in_array($status, self::TRANSITIONS[$original] ?? [], true)) {
                throw new LogicException("انتقال حالة غير مسموح: {$original} إلى {$status}");
            }

            $allowed = self::LIFECYCLE_COLUMNS;
            if ($original === self::STATUS_ISSUING) {
                $allowed = array_merge($allowed, self::ARCHIVE_COLUMNS);
            }
            if ($illegal = array_diff($dirty, $allowed)) {
                throw new LogicException('الوثيقة الصادرة لا تُعدَّل بعد إصدارها؛ الأعمدة الممنوعة: ' . implode(',', $illegal));
            }
        });

        static::deleting(fn () => throw new LogicException('الوثائق الصادرة لا تُحذف؛ تُلغى أو يُعاد إصدارها.'));
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class, 'document_type_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class)->withoutGlobalScopes();
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(StudentEnrollment::class, 'enrollment_id');
    }

    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_id');
    }

    public function snapshot(): HasOne
    {
        return $this->hasOne(IssuedDocumentSnapshot::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(IssuedDocumentEvent::class);
    }
}
