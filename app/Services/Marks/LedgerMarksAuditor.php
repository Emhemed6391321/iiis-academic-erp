<?php

namespace App\Services\Marks;

use App\Contracts\Marks\MarksAuditor;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;

/** Thin facade over AuditLedger: no writer of its own and no per-entry fallback loop (INTEGRATION 2.1). */
final class LedgerMarksAuditor implements MarksAuditor
{
    public function __construct(private readonly AuditLedger $ledger) {}

    public function record(AuditRecord $record): int
    {
        return $this->ledger->record($record);
    }

    public function recordMany(array $records): array
    {
        return $this->ledger->recordMany($records);
    }
}
