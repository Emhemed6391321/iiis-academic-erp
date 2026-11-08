<?php

namespace App\Console\Commands;

use App\Models\IssuedDocument;
use App\Models\IssuedDocumentEvent;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Documents\VerificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * documents:verify-archive {--year=} (feature 006 T052, scheduled weekly; no queue worker needed). Recomputes the SHA-256 of every
 * archived file (and checks the snapshot hash and HMAC), records INTEGRITY_FAILED once per damaged document and exits 1 on any
 * mismatch. A document stuck in ISSUING for more than 10 minutes (the process died between transaction 1 and 2) becomes VOID with a
 * reason; its serial stays consumed and visible. Read-only for healthy documents.
 */
class DocumentsVerifyArchive extends Command
{
    protected $signature = 'documents:verify-archive {--year= : only documents of this serial year}';

    protected $description = 'Verify the integrity of archived official documents and void documents stuck in ISSUING';

    public function handle(VerificationService $verification, AuditLedger $audit): int
    {
        $year = $this->option('year') !== null && $this->option('year') !== '' ? (int) $this->option('year') : null;
        $checked = 0;
        $damaged = [];

        IssuedDocument::withoutGlobalScopes()
            ->whereNotNull('file_path')
            ->whereIn('status', [IssuedDocument::STATUS_VALID, IssuedDocument::STATUS_PENDING_CENTRAL, IssuedDocument::STATUS_REVOKED, IssuedDocument::STATUS_REISSUED])
            ->when($year !== null, fn ($q) => $q->where('serial_year', $year))
            ->orderBy('id')
            ->chunkById(200, function ($documents) use ($verification, $audit, &$checked, &$damaged): void {
                foreach ($documents as $document) {
                    $checked++;
                    if ($verification->intact($document)) {
                        continue;
                    }
                    $damaged[] = $document->serial_label;
                    if (IssuedDocumentEvent::where('issued_document_id', $document->id)->where('event', 'INTEGRITY_FAILED')->exists()) {
                        continue; // already reported; the report below still lists it and the exit code stays 1
                    }
                    DB::transaction(function () use ($document, $audit): void {
                        $auditId = $audit->record(new AuditRecord(
                            eventType: 'DOCUMENT_INTEGRITY_FAILED', entityType: 'issued_document', entityId: $document->id,
                            new: ['serial_label' => $document->serial_label], description: 'فحص الأرشيف: فشل سلامة الوثيقة ' . $document->serial_label,
                            branchId: $document->branch_id ? (int) $document->branch_id : null,
                        ), true);
                        IssuedDocumentEvent::create(['issued_document_id' => $document->id, 'event' => 'INTEGRITY_FAILED', 'meta' => ['source' => 'documents:verify-archive'], 'audit_entry_id' => $auditId]);
                    });
                }
            });

        $voided = $this->voidStuck($year);

        $this->info("فُحصت {$checked} وثيقة؛ تالفة: " . count($damaged) . '؛ أُبطلت لعلوقها في الإصدار: ' . count($voided));
        foreach ($damaged as $serial) {
            $this->error('تالفة: ' . $serial);
        }
        foreach ($voided as $serial) {
            $this->warn('أُبطلت (علقت في ISSUING): ' . $serial);
        }

        return $damaged === [] ? self::SUCCESS : self::FAILURE;
    }

    /** @return string[] serial labels */
    private function voidStuck(?int $year): array
    {
        $out = [];
        $stuck = IssuedDocument::withoutGlobalScopes()->where('status', IssuedDocument::STATUS_ISSUING)
            ->where('created_at', '<', now()->subMinutes(10))
            ->when($year !== null, fn ($q) => $q->where('serial_year', $year))->get();

        foreach ($stuck as $document) {
            DB::transaction(function () use ($document, &$out): void {
                $document->forceFill(['status' => IssuedDocument::STATUS_VOID])->save();
                IssuedDocumentEvent::create([
                    'issued_document_id' => $document->id, 'event' => 'VOIDED',
                    'reason' => 'علقت الوثيقة في حالة الإصدار أكثر من 10 دقائق (توقفت العملية قبل الحفظ)؛ الرقم يبقى مستهلكاً ومرئياً.',
                ]);
            });
            $out[] = $document->serial_label;
        }

        return $out;
    }
}
