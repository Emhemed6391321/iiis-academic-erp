<?php

namespace App\Http\Concerns;

use App\Exceptions\DeletionBlockedException;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Illuminate\Http\JsonResponse;

/**
 * Shared 409 DELETION_BLOCKED envelope (contracts/http-endpoints.md section 0).
 * Writes the DELETION_BLOCKED ledger row; call it OUTSIDE any DB transaction that is rolled back,
 * otherwise the ledger row would be rolled back with it.
 */
trait RespondsToBlockedDeletion
{
    protected function blockedDeletionResponse(DeletionBlockedException $e): JsonResponse
    {
        $r = $e->result;

        app(AuditLedger::class)->record(new AuditRecord(
            eventType: 'DELETION_BLOCKED',
            entityType: $r->entity,
            entityId: $r->id,
            description: $e->getMessage(),
            payload: ['blockers' => $r->blockers, 'alternative' => $r->alternative],
        ));

        return response()->json([
            'success' => false,
            'status' => 'error',
            'code' => 'DELETION_BLOCKED',
            'message' => $e->getMessage(),
            'blockers' => array_map(fn ($b) => ['key' => $b['key'] ?? $b['table'] ?? null, 'label' => $b['label'], 'count' => $b['count']], $r->blockers),
            'alternative' => $r->alternative,
        ], 409);
    }
}
