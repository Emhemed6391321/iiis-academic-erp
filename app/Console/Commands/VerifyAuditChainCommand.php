<?php

namespace App\Console\Commands;

use App\Models\SystemErrorLog;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * audit:verify-chain - read-only verification of the hash-chained audit trail.
 *
 * Output lines (stable, grep-able):
 *   LEGACY_BREAK id=<n> created_at=<ts> reason=<R>   informational (v1 rows; exit 0 unless --strict)
 *   V2_BREAK id=<n> seq=<n> created_at=<ts> reason=<R>   exit 1
 * Exit codes: 0 intact (legacy breaks allowed), 1 v2 break (or any break with --strict).
 */
class VerifyAuditChainCommand extends Command
{
    protected $signature = 'audit:verify-chain {--connection= : اسم الاتصال} {--from-seq= : بدء التحقق من رقم تسلسلي} {--chunk=2000 : حجم الدفعة} {--strict : اعتبار الانقطاعات القديمة (LEGACY_BREAK) فشلاً} {--json : مخرجات JSON}';
    protected $description = 'التحقق من سلامة سلسلة سجل التدقيق (للقراءة فقط)';

    public function handle(AuditLedger $ledger): int
    {
        $from = $this->option('from-seq');
        $report = $ledger->verify(
            $this->option('connection') ?: null,
            $from === null || $from === '' ? null : (int) $from,
            (int) $this->option('chunk'),
        );

        $failed = ! $report->intact || ($this->option('strict') && $report->legacyBreaks !== []);

        if ($this->option('json')) {
            $this->line(json_encode([
                'intact' => $report->intact,
                'legacy_count' => $report->legacyCount,
                'v2_count' => $report->v2Count,
                'legacy_breaks' => $report->legacyBreaks,
                'v2_break' => $report->intact ? null : [
                    'id' => $report->brokenId, 'seq' => $report->brokenSeq,
                    'created_at' => $report->brokenCreatedAt, 'reason' => $report->reason,
                ],
            ], JSON_UNESCAPED_UNICODE));
        } else {
            foreach ($report->legacyBreaks as $b) {
                $this->warn("LEGACY_BREAK id={$b['id']} created_at={$b['created_at']} reason={$b['reason']}");
            }
            if ($report->intact) {
                $this->info("السلسلة سليمة: {$report->total()} سجل (legacy={$report->legacyCount} v2={$report->v2Count})");
                if ($report->legacyBreaks !== []) {
                    $this->line('ملاحظة: انقطاعات السلسلة القديمة معلوماتية (استعادة سابقة) ولا تؤثر على السلسلة الجديدة.');
                }
            } else {
                $this->error("V2_BREAK id={$report->brokenId} seq={$report->brokenSeq} created_at={$report->brokenCreatedAt} reason={$report->reason}");
                $this->error("السلسلة مكسورة عند السجل #{$report->brokenId} ({$report->reason})");
            }
        }

        if (! $report->intact) {
            $this->raiseAlarm($ledger, $report);
        }

        return $failed ? 1 : 0;
    }

    /** Log::critical + SystemErrorLog + ledger event; never a BranchNotice (research section 12). */
    protected function raiseAlarm(AuditLedger $ledger, \App\Services\Audit\VerifyReport $r): void
    {
        $msg = "AUDIT CHAIN BROKEN at id={$r->brokenId} seq={$r->brokenSeq} reason={$r->reason}";
        Log::critical($msg);

        try {
            SystemErrorLog::create([
                'error_id' => 'ERR-' . strtoupper(Str::random(10)),
                'error_hash' => hash('sha256', 'AUDIT_CHAIN_BROKEN|' . $r->brokenId . '|' . $r->reason),
                'error_type' => 'AUDIT_CHAIN_BROKEN',
                'severity' => 'CRITICAL',
                'message' => $msg,
                'status' => 'NEW',
                'occurrences_count' => 1,
                'first_seen_at' => now(),
                'last_seen_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::critical('Could not persist SystemErrorLog for broken audit chain: ' . $e->getMessage());
        }

        try {
            $ledger->record(new AuditRecord(
                eventType: 'AUDIT_CHAIN_BROKEN',
                entityType: 'audit_chain',
                entityId: $r->brokenId,
                description: 'اكتشاف انقطاع في سلسلة سجل التدقيق: ' . $r->reason,
                payload: ['severity' => 'CRITICAL', 'broken_id' => $r->brokenId, 'broken_seq' => $r->brokenSeq, 'reason' => $r->reason],
            ), allowSystemActor: true);
        } catch (\Throwable $e) {
            Log::critical('Could not append AUDIT_CHAIN_BROKEN to the ledger: ' . $e->getMessage());
        }
    }
}
