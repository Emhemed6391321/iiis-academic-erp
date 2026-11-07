<?php

namespace App\Services\Academic;

use App\Services\Audit\AuditLedger;

/**
 * Domain facade over the 001 AuditLedger for feature 003 (INTEGRATION.md section 2).
 * It owns no writer: every entry goes through AuditLedger, which throws when the entry cannot be stored,
 * so the surrounding business transaction is rolled back (Constitution IV).
 */
final class AcademicAudit
{
    public function __construct(private readonly AuditLedger $ledger) {}

    public function record(AcademicAuditEvent $event): void
    {
        $this->ledger->record($event->toRecord());
    }
}
