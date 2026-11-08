<?php

namespace App\Services\Import;

use App\Models\Import\ImportBatch;
use App\Models\Import\ImportDiscrepancy;
use App\Models\User;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Illuminate\Support\Facades\DB;

/**
 * Records a reviewer's decision on one discrepancy: open / accepted_official / escalated, with a written note. It changes ONLY the
 * discrepancy line; the official (as issued) result is never touched by a review, and the decision is audited.
 */
class DiscrepancyReviewService
{
    public function __construct(private readonly AuditLedger $ledger) {}

    /** @throws ImportException */
    public function review(int $id, User $actor, string $status, string $note): ImportDiscrepancy
    {
        $d = ImportDiscrepancy::query()->find($id) ?? throw new ImportException('NOT_FOUND', 'الفرق المطلوب غير موجود.', 404);
        $note = trim($note);
        if (! in_array($status, ImportDiscrepancy::REVIEW_STATUSES, true)) {
            throw new ImportException('REVIEW_STATUS_INVALID', 'حالة المراجعة غير صالحة.', 422, ['review_status' => [$status]]);
        }
        if (mb_strlen($note) < 5) {
            throw new ImportException('NOTE_REQUIRED', 'ملاحظة المراجعة مطلوبة (5 أحرف على الأقل).', 422, ['note' => ['required']]);
        }
        $batch = ImportBatch::query()->findOrFail($d->import_batch_id);
        $old = ['review_status' => $d->review_status, 'note' => $d->note];
        DB::transaction(function () use ($d, $actor, $status, $note, $batch, $old): void {
            $d->forceFill(['review_status' => $status, 'note' => $note, 'reviewed_by' => $actor->id, 'reviewed_at' => now()])->save();
            $this->ledger->record(new AuditRecord(
                eventType: 'IMPORT_DISCREPANCY_REVIEWED', entityType: 'import_discrepancy', entityId: $d->id, old: $old, new: ['review_status' => $status, 'note' => $note],
                reason: $note, description: "IMPORT_DISCREPANCY_REVIEWED {$batch->public_no} {$d->kind}",
                payload: ['public_no' => $batch->public_no, 'kind' => $d->kind, 'student_enrollment_id' => $d->student_enrollment_id],
            ), allowSystemActor: true);
        });

        return $d->refresh();
    }
}
