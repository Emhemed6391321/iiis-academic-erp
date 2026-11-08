<?php

namespace App\Services\Import;

use App\Models\Import\ImportBatch;
use App\Models\Import\ImportCodeMap;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;

/**
 * Import audit facade over the protected AuditLedger (no writer of its own). Batch events carry the batch number;
 * a CHUNK entry carries the file-row range, the count and a sha256 of the ids it created (client decision C-1:
 * one hash-chained entry per chunk instead of one per row; per-row provenance and import:verify compensate).
 * A failed ledger write throws, so the caller's transaction rolls the chunk back (Constitution IV). The console may
 * run without a signed-in user, so the system actor is allowed here.
 */
class ImportAuditor
{
    public function __construct(private readonly AuditLedger $ledger) {}

    /** @param  array<string, mixed>  $payload */
    public function batchEvent(string $event, ImportBatch $batch, array $payload = [], ?string $reason = null, ?int $approverId = null, ?string $oldStatus = null): int
    {
        return $this->ledger->record(new AuditRecord(
            eventType: $event,
            entityType: 'import_batch',
            entityId: $batch->id,
            old: $oldStatus === null ? null : ['status' => $oldStatus],
            new: ['status' => $batch->status, 'phase' => $batch->phase],
            reason: $reason,
            approverId: $approverId,
            description: "{$event} {$batch->public_no}",
            payload: ['public_no' => $batch->public_no, 'template_type' => $batch->template_type] + $payload,
        ), allowSystemActor: true);
    }

    /** A code-table line was added, edited or deactivated: old/new values and the mandatory reason (length enforced by the ledger). */
    public function codeChanged(ImportCodeMap $map, ?array $old, array $new, string $reason): int
    {
        return $this->ledger->record(new AuditRecord(
            eventType: 'IMPORT_CODE_CHANGED',
            entityType: 'import_code_map',
            entityId: $map->id,
            old: $old,
            new: $new,
            reason: $reason,
            description: "IMPORT_CODE_CHANGED {$map->map_type} {$map->external_code}",
            payload: ['map_type' => $map->map_type, 'external_code' => $map->external_code, 'historical_name' => $map->historical_name],
        ), allowSystemActor: true);
    }

    /** @param  int[]  $ids ids of the live records the chunk created, in creation order */
    public function chunkCommitted(ImportBatch $batch, string $phase, int $firstRowNo, int $lastRowNo, array $ids): int
    {
        return $this->batchEvent('IMPORT_CHUNK_COMMITTED', $batch, [
            'phase' => $phase, 'first_row_no' => $firstRowNo, 'last_row_no' => $lastRowNo, 'count' => count($ids), 'ids_sha256' => self::idsHash($ids),
        ]);
    }

    public function chunkFailed(ImportBatch $batch, string $phase, int $firstRowNo, int $lastRowNo, string $error): int
    {
        return $this->batchEvent('IMPORT_CHUNK_FAILED', $batch, [
            'phase' => $phase, 'first_row_no' => $firstRowNo, 'last_row_no' => $lastRowNo, 'error' => mb_substr($error, 0, 500),
        ]);
    }

    /** @param  int[]  $ids */
    public static function idsHash(array $ids): string
    {
        return hash('sha256', implode(',', $ids));
    }
}
