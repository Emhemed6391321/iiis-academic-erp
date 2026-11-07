<?php

namespace App\Services\Marks;

use App\Contracts\Marks\MarksAuditor;
use App\Models\Marks\Mark;
use App\Models\Marks\UnlockRequest;
use App\Models\User;
use App\Services\Academic\PeriodAvailabilityService;
use App\Services\Audit\AuditRecord;

/**
 * The one place 004 asks "is this assessment period open for this branch?" (FR-023, INTEGRATION 2).
 * It wraps PeriodAvailabilityService::isOpen (branch extensions included); there is no AssessmentPeriod class.
 * A super_admin may override a closed period for an emergency fix; the override is always audited (PERIOD_OVERRIDE_USED).
 */
class MarksPeriodGate
{
    public function __construct(
        private readonly PeriodAvailabilityService $periods,
        private readonly MarksAuditor $auditor,
    ) {}

    public function isOpen(string $periodKey, int $branchId, int $academicYearId, ?int $levelOrder = null): bool
    {
        return $this->periods->isOpen($periodKey, $branchId, $academicYearId, $levelOrder);
    }

    /** @return array{open: bool, reason_code: string, until: ?string} */
    public function status(string $periodKey, int $branchId, int $academicYearId, ?int $levelOrder = null): array
    {
        $open = $this->periods->isOpen($periodKey, $branchId, $academicYearId, $levelOrder);
        $detail = $this->periods->check($periodKey, $branchId, $academicYearId, $levelOrder);

        return ['open' => $open, 'reason_code' => $detail['reason_code'], 'until' => $detail['until']];
    }

    /**
     * M-7: the unlock requests that let a non-admin edit cells of a CLOSED period, or null when this save does not
     * qualify. Qualifies only when every given mark id carries an approved unlock request (marks.unlock_request_id is set
     * on approval and cleared on re-lock); one locked cell in the batch means the whole batch stays gated.
     *
     * @param  int[]  $markIds
     * @return int[]|null  the distinct unlock request ids
     */
    public function unlockBypassFor(int $sheetId, array $markIds): ?array
    {
        $markIds = array_values(array_unique(array_filter($markIds)));
        if ($markIds === []) {
            return null;
        }
        $requests = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheetId)->whereIn('id', $markIds)->pluck('unlock_request_id', 'id');
        if ($requests->count() !== count($markIds) || $requests->contains(null)) {
            return null;
        }

        return $requests->unique()->values()->map(fn ($id) => (int) $id)->all();
    }

    /**
     * M-7: the sheet-level variant used by re-approval: every unlock request currently open on the sheet, or null.
     *
     * @return int[]|null
     */
    public function unlockBypassForSheet(int $sheetId): ?array
    {
        $ids = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheetId)->whereNotNull('unlock_request_id')->pluck('unlock_request_id')->unique()->values()->map(fn ($id) => (int) $id)->all();

        return $ids === [] ? null : $ids;
    }

    /**
     * Audits the use of approved unlock requests after the period closed. Reuses PERIOD_OVERRIDE_USED (same meaning: a
     * closed period was passed) and tells the two apart by the payload flag via=UNLOCK_REQUEST plus the request number
     * and the approver, so the audit viewer and the existing event registry keep working unchanged.
     *
     * @param  int[]  $unlockRequestIds
     */
    public function recordUnlockBypass(string $periodKey, int $branchId, int $academicYearId, ?int $levelOrder, array $unlockRequestIds, User $actor): void
    {
        $status = $this->status($periodKey, $branchId, $academicYearId, $levelOrder);
        foreach (UnlockRequest::withoutGlobalScopes()->whereIn('id', $unlockRequestIds)->get() as $unlock) {
            $this->auditor->record(new AuditRecord(
                eventType: 'PERIOD_OVERRIDE_USED',
                entityType: 'assessment_period',
                entityId: "{$academicYearId}:{$periodKey}",
                new: ['period_key' => $periodKey, 'branch_id' => $branchId, 'reason_code' => $status['reason_code'], 'via' => 'UNLOCK_REQUEST', 'unlock_request_id' => $unlock->id],
                reason: 'تعديل خانة مفتوحة بطلب فك اعتماد معتمد بعد إغلاق الفترة: ' . $unlock->reason,
                requestNo: $unlock->request_number,
                approverId: $unlock->decided_by,
                actorId: $actor->id,
                branchId: $branchId,
            ));
        }
    }

    /**
     * Passes silently when the period is open. A closed period throws PeriodClosedException unless the actor is a
     * super_admin, in which case the override is recorded in the protected audit and the call returns true.
     *
     * @return bool true when the period was closed and a super_admin override was used
     *
     * @throws PeriodClosedException
     */
    public function assertOpen(string $periodKey, int $branchId, int $academicYearId, ?int $levelOrder = null, ?User $actor = null, ?string $reason = null): bool
    {
        $status = $this->status($periodKey, $branchId, $academicYearId, $levelOrder);
        if ($status['open']) {
            return false;
        }
        if ($actor === null || ! $actor->isSuperAdmin()) {
            throw new PeriodClosedException($periodKey, $status['reason_code'], $status['until']);
        }

        $this->auditor->record(new AuditRecord(
            eventType: 'PERIOD_OVERRIDE_USED',
            entityType: 'assessment_period',
            entityId: "{$academicYearId}:{$periodKey}",
            new: ['period_key' => $periodKey, 'branch_id' => $branchId, 'reason_code' => $status['reason_code']],
            reason: $reason !== null && trim($reason) !== '' ? $reason : 'تجاوز طارئ لفترة مغلقة بواسطة المدير العام',
            actorId: $actor->id,
            branchId: $branchId,
        ));

        return true;
    }
}
