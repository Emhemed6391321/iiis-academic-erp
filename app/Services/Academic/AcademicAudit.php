<?php

namespace App\Services\Academic;

use App\Services\Audit\AuditLedger;

/**
 * Domain facade over the 001 AuditLedger for feature 003 (INTEGRATION.md section 2).
 * It owns no writer: every entry goes through AuditLedger, which throws when the entry cannot be stored,
 * so the surrounding business transaction is rolled back (Constitution IV).
 */
class AcademicAudit
{
    public function __construct(private readonly AuditLedger $ledger) {}

    /** @param  bool  $allowSystemActor  scheduled/console jobs (the nightly backfill) have no signed-in user */
    public function record(AcademicAuditEvent $event, bool $allowSystemActor = false): void
    {
        $this->ledger->record($event->toRecord(), $allowSystemActor);
    }
}
