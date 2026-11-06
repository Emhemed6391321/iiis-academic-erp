<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Traits\BelongsToBranch;
use App\Models\Concerns\AppendOnly;
use App\Services\Audit\AuditLedger;
use Illuminate\Database\UniqueConstraintViolationException;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class SystemAuditTrail extends Model
{
    use HasFactory, BelongsToBranch, AppendOnly;

    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'branch_id',
        'event_type',
        'description',
        'ip_address',
        'payload',
        'previous_hash',
        'record_hash',
        'staging_offline_hash',
        'canonical_ledger_hash',
        'is_offline_staged',
        'staged_at',
        'client_uuid',
        'created_at',
        'chain_version',
        'chain_seq',
        'entity_type',
        'entity_id',
        'old_values',
        'new_values',
        'reason',
        'request_no',
        'approver_id',
    ];

    protected $casts = [
        'payload' => 'array',
        'is_offline_staged' => 'boolean',
        'staged_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // 1. Calculate tamper-evident hash chain on record creation
        static::creating(function (self $model) {
            if (empty($model->created_at)) {
                $model->created_at = Carbon::now();
            }

            // Staging offline record logic:
            if ($model->is_offline_staged) {
                if (empty($model->staged_at)) {
                    $model->staged_at = $model->created_at;
                }
                $payloadString = is_array($model->payload) 
                    ? json_encode($model->payload, JSON_UNESCAPED_UNICODE) 
                    : (string) $model->payload;

                $stagingMaterial = implode('|', [
                    'STAGING_OFFLINE',
                    (string) ($model->client_uuid ?? ''),
                    $model->event_type,
                    (string) ($model->user_id ?? 0),
                    (string) ($model->branch_id ?? 0),
                    $model->description,
                    $model->ip_address,
                    $payloadString,
                    $model->staged_at->format('Y-m-d H:i:s'),
                ]);

                $model->staging_offline_hash = hash('sha256', $stagingMaterial);
                $model->previous_hash = null;
                $model->record_hash = null;
                $model->canonical_ledger_hash = null;
                return;
            }

            // Canonical Ledger Logic: every new canonical row joins the v2 chain (chain_seq + unique index).
            // created_at is kept at second precision exactly as it is hashed.
            $model->created_at = Carbon::parse($model->created_at)->startOfSecond();

            foreach (app(AuditLedger::class)->stampAttributes($model->getAttributes()) as $key => $value) {
                $model->setAttribute($key, $value);
            }
        });

        // 2. Append-only enforcement: Prevent updates (except for promoting staged records to canonical chain)
        static::updating(function (self $model) {
            $dirty = $model->getDirty();
            $allowedPromotionKeys = ['canonical_ledger_hash', 'record_hash', 'previous_hash', 'is_offline_staged', 'created_at'];
            $otherChanges = array_diff(array_keys($dirty), $allowedPromotionKeys);

            if (!empty($otherChanges)) {
                throw new \RuntimeException('SECURITY VIOLATION: System audit trails are immutable and cannot be updated.');
            }
        });

        // 3. Strict append-only enforcement: Prevent deletions
        static::deleting(function () {
            throw new \RuntimeException('SECURITY VIOLATION: System audit trails are append-only and cannot be deleted.');
        });
    }

    /**
     * A concurrent writer may take the same chain_seq (UNIQUE index = fork guard): re-run the creating hooks
     * (which re-read the chain head) and retry, up to AuditLedger::MAX_ATTEMPTS.
     */
    protected function performInsert(\Illuminate\Database\Eloquent\Builder $query)
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return parent::performInsert($query);
            } catch (UniqueConstraintViolationException $ex) {
                if ($attempt >= AuditLedger::MAX_ATTEMPTS || ! array_key_exists('chain_seq', $this->getAttributes())) {
                    throw $ex;
                }
            }
        }
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function log(
        string $eventType,
        string $description,
        array $payload = [],
        ?int $userId = null,
        ?int $branchId = null,
        ?string $modelType = null,
        ?int $modelId = null,
        array $oldValues = [],
        array $newValues = [],
        string $severity = 'INFO',
        $request = null
    ): ?self {
        try {
            $extraPayload = array_filter([
                'model_type' => $modelType,
                'model_id'   => $modelId,
                'old_values' => !empty($oldValues) ? $oldValues : null,
                'new_values' => !empty($newValues) ? $newValues : null,
                'severity'   => $severity,
            ]);

            $finalPayload = array_merge($payload, $extraPayload);
            $req = $request instanceof \Illuminate\Http\Request ? $request : request();

            return static::create([
                'user_id'     => $userId ?? auth()->id(),
                'branch_id'   => $branchId ?? (auth()->check() ? auth()->user()->branch_id : null),
                'event_type'  => $eventType,
                'description' => $description,
                'ip_address'  => $req ? $req->ip() : '127.0.0.1',
                'payload'     => $finalPayload,
                'entity_type' => $modelType,
                'entity_id'   => $modelId === null ? null : (string) $modelId,
                'old_values'  => !empty($oldValues) ? json_encode($oldValues, JSON_UNESCAPED_UNICODE) : null,
                'new_values'  => !empty($newValues) ? json_encode($newValues, JSON_UNESCAPED_UNICODE) : null,
                'created_at'  => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Stage an offline audit trail record without breaking canonical hash chain.
     */
    public static function stageOffline(
        string $eventType,
        string $description,
        array $payload = [],
        string $clientUuid = '',
        ?Carbon $clientRecordedAt = null,
        ?int $userId = null,
        ?int $branchId = null
    ): self {
        return static::create([
            'user_id'           => $userId ?? auth()->id(),
            'branch_id'         => $branchId ?? (auth()->check() ? auth()->user()->branch_id : null),
            'event_type'        => $eventType,
            'description'       => $description,
            'ip_address'        => request() ? request()->ip() : '127.0.0.1',
            'payload'           => $payload,
            'client_uuid'       => $clientUuid,
            'is_offline_staged' => true,
            'staged_at'         => $clientRecordedAt ?? Carbon::now(),
            'created_at'        => Carbon::now(),
        ]);
    }

    /**
     * Atomically promote a staged record into the canonical ledger.
     */
    public function promoteToCanonical(): void
    {
        if (!$this->is_offline_staged) {
            return;
        }

        app(AuditLedger::class)->promoteStaged((int) $this->id);

        $fresh = DB::table('system_audit_trails')->where('id', $this->id)->first();
        if ($fresh) {
            $this->chain_version = $fresh->chain_version;
            $this->chain_seq = $fresh->chain_seq;
            $this->previous_hash = $fresh->previous_hash;
            $this->record_hash = $fresh->record_hash;
            $this->canonical_ledger_hash = $fresh->canonical_ledger_hash;
            $this->is_offline_staged = false;
            $this->created_at = Carbon::parse($fresh->created_at);
            $this->syncOriginal();
        }
    }

    /**
     * Verify the entire cryptographic hash chain for integrity.
     * 
     * @return array{intact: bool, broken_id: int|null, count: int}
     */
    public static function verifyChainIntegrity(): array
    {
        $report = app(AuditLedger::class)->verify();

        return ['intact' => $report->intact, 'broken_id' => $report->brokenId, 'count' => $report->total()];
    }
}
