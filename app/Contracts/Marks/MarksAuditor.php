<?php

namespace App\Contracts\Marks;

use App\Services\Audit\AuditRecord;

/**
 * Test seam over the 001 audit ledger (INTEGRATION 2). Production binding: LedgerMarksAuditor -> AuditLedger.
 * Both methods throw AuditWriteFailedException when the entry cannot be stored, which rolls back the caller's transaction.
 */
interface MarksAuditor
{
    public function record(AuditRecord $record): int;

    /**
     * @param  AuditRecord[]  $records  1..500, one chain-head read, all-or-nothing
     * @return int[] ids in order
     */
    public function recordMany(array $records): array;
}
