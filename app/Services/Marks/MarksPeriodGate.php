<?php

namespace App\Services\Marks;

use App\Contracts\Marks\MarksAuditor;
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
