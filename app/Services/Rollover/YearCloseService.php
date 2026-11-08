<?php

namespace App\Services\Rollover;

use App\Events\YearClosed;
use App\Exceptions\Results\ResultsException;
use App\Models\AcademicYear;
use App\Models\AdministrativeRequest;
use App\Models\Results\YearClosingEvent;
use App\Models\RuleSetVersion;
use App\Models\User;
use App\Services\Academic\AcademicYearLifecycleService;
use App\Services\Academic\RuleSetVersionService;
use App\Services\AdministrativeRequestService;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Support\Database\BusyRetry;
use Illuminate\Support\Facades\DB;

/**
 * Closing and reopening an academic year (FR-037, US7.8). The lifecycle write itself is 003's AcademicYearLifecycleService; this
 * service adds the rollover precondition (every branch rolled, or a central decision that lists the exceptions), the numbered
 * RESULTS_APPROVAL decision (payload kind YEAR_CLOSE / YEAR_REOPEN), the freeze of the year's rule-set versions, and the
 * append-only year_closing_events row. Nothing is deleted; reopening is a new event, not an edit of the closing one.
 */
class YearCloseService
{
    public function __construct(
        private readonly AcademicYearLifecycleService $lifecycle,
        private readonly YearCloseGuardImpl $guard,
        private readonly AdministrativeRequestService $requests,
        private readonly RuleSetVersionService $versions,
        private readonly AuditLedger $audit,
    ) {}

    /** @param int[] $exceptionBranchIds branches the central decision accepts as not rolled (basis CENTRAL_DECISION) */
    public function close(User $actor, AcademicYear $year, string $basis, string $reason, array $exceptionBranchIds = []): YearClosingEvent
    {
        $this->requireReason($reason);
        if (! in_array($basis, YearClosingEvent::BASES, true)) {
            throw new ResultsException('أساس الإغلاق غير صالح.', 'validation', 422, ['basis' => ['أساس الإغلاق غير صالح.']]);
        }

        $event = BusyRetry::run(fn () => DB::transaction(function () use ($actor, $year, $basis, $reason, $exceptionBranchIds): YearClosingEvent {
            $target = AcademicYear::withoutGlobalScopes()->findOrFail($year->id);
            if ($target->lifecycle === AcademicYear::LIFECYCLE_CLOSED) {
                throw ResultsException::stateConflict('العام مغلق مسبقاً.');
            }
            $unfinished = $this->guard->unfinishedBranchIds((int) $target->id);
            $exceptions = array_values(array_unique(array_map('intval', $exceptionBranchIds)));
            if ($basis === YearClosingEvent::BASIS_ALL_ROLLED && $unfinished !== []) {
                throw new ResultsException('لا يُغلق العام قبل اكتمال ترحيل كل الفروع.', 'blocked', 422, ['branches' => $unfinished]);
            }
            if ($basis === YearClosingEvent::BASIS_CENTRAL_DECISION && array_diff($unfinished, $exceptions) !== []) {
                throw new ResultsException('القرار المركزي لا يسرد كل الفروع التي لم يكتمل ترحيلها.', 'blocked', 422, ['branches' => array_values(array_diff($unfinished, $exceptions))]);
            }

            $decision = $this->requests->issueDirectDecision(AdministrativeRequest::TYPE_RESULTS_APPROVAL, null, AdministrativeRequestService::OUTCOME_APPROVED, $actor, $reason, [
                'subject_name' => 'إغلاق العام الدراسي ' . $target->name, 'justification' => $reason,
                'payload' => ['kind' => 'YEAR_CLOSE', 'academic_year_id' => (int) $target->id, 'basis' => $basis, 'exception_branch_ids' => $exceptions],
                'source_type' => $this->sourceKey('academic_year_close', (int) $target->id), 'source_id' => $target->id,
            ]);

            YearCloseGuardImpl::permit((int) $target->id, fn () => $this->lifecycle->close($target, $reason));

            // the year's rules stay what the results were computed under: every still-PUBLISHED version is frozen
            foreach (RuleSetVersion::query()->whereHas('ruleSet', fn ($q) => $q->where('academic_year_id', $target->id))->where('status', RuleSetVersion::PUBLISHED)->get() as $version) {
                $this->versions->freeze($version, $decision->decision_number, $actor->id);
            }

            $event = YearClosingEvent::create([
                'academic_year_id' => $target->id, 'action' => YearClosingEvent::ACTION_CLOSE, 'basis' => $basis,
                'administrative_decision_id' => $decision->id, 'actor_id' => $actor->id, 'reason' => $reason,
            ]);
            $this->audit->record(new AuditRecord(
                eventType: 'YEAR_CLOSED', entityType: 'academic_year', entityId: $target->id,
                old: ['lifecycle' => $target->lifecycle], new: ['lifecycle' => AcademicYear::LIFECYCLE_CLOSED, 'basis' => $basis, 'decision_number' => $decision->decision_number, 'exception_branch_ids' => $exceptions],
                reason: $reason, requestNo: $decision->decision_number, approverId: $actor->id, actorId: $actor->id,
                description: "إغلاق العام الدراسي {$target->name} بالقرار {$decision->decision_number}",
                payload: ['closing_event_id' => $event->id],
            ));

            return $event;
        }));

        DB::afterCommit(fn () => event(new YearClosed((int) $year->id)));

        return $event;
    }

    public function reopen(User $actor, AcademicYear $year, string $reason): YearClosingEvent
    {
        $this->requireReason($reason);

        return BusyRetry::run(fn () => DB::transaction(function () use ($actor, $year, $reason): YearClosingEvent {
            $target = AcademicYear::withoutGlobalScopes()->findOrFail($year->id);
            if ($target->lifecycle !== AcademicYear::LIFECYCLE_CLOSED) {
                throw ResultsException::stateConflict('العام غير مغلق.');
            }
            // M-15: a reopened year returns to ACTIVE; 003 allows one ACTIVE year, and the current one is never demoted silently
            $other = AcademicYear::withoutGlobalScopes()->where('id', '!=', $target->id)
                ->where(fn ($q) => $q->where('lifecycle', AcademicYear::LIFECYCLE_ACTIVE)->orWhere('is_current', true))->first();
            if ($other !== null) {
                throw new ResultsException("لا يُسمح إلا بعام دراسي نشط واحد؛ العام «{$other->name}» هو العام الحالي. أغلق العام الحالي أولاً ثم أعد فتح العام «{$target->name}».", 'another_year_active');
            }
            $decision = $this->requests->issueDirectDecision(AdministrativeRequest::TYPE_RESULTS_APPROVAL, null, AdministrativeRequestService::OUTCOME_APPROVED, $actor, $reason, [
                'subject_name' => 'إعادة فتح العام الدراسي ' . $target->name, 'justification' => $reason,
                'payload' => ['kind' => 'YEAR_REOPEN', 'academic_year_id' => (int) $target->id],
                'source_type' => $this->sourceKey('academic_year_reopen', (int) $target->id), 'source_id' => $target->id,
            ]);
            $this->lifecycle->reopen($target, $reason);

            $event = YearClosingEvent::create([
                'academic_year_id' => $target->id, 'action' => YearClosingEvent::ACTION_REOPEN, 'basis' => YearClosingEvent::BASIS_CENTRAL_DECISION,
                'administrative_decision_id' => $decision->id, 'actor_id' => $actor->id, 'reason' => $reason,
            ]);
            $this->audit->record(new AuditRecord(
                eventType: 'YEAR_REOPENED', entityType: 'academic_year', entityId: $target->id,
                old: ['lifecycle' => AcademicYear::LIFECYCLE_CLOSED], new: ['lifecycle' => $target->fresh()->lifecycle, 'decision_number' => $decision->decision_number],
                reason: $reason, requestNo: $decision->decision_number, approverId: $actor->id, actorId: $actor->id,
                description: "إعادة فتح العام الدراسي {$target->name} بالقرار {$decision->decision_number}",
                payload: ['closing_event_id' => $event->id],
            ));

            return $event;
        }));
    }

    /** @return array{closed: bool, last_event: ?YearClosingEvent, unfinished_branch_ids: int[]} */
    public function status(AcademicYear $year): array
    {
        return [
            'closed' => $year->lifecycle === AcademicYear::LIFECYCLE_CLOSED,
            'last_event' => YearClosingEvent::query()->where('academic_year_id', $year->id)->orderByDesc('id')->first(),
            'unfinished_branch_ids' => $this->guard->unfinishedBranchIds((int) $year->id),
        ];
    }

    /** (source_type, source_id, request_type) is unique: every close / reopen of the same year gets its own key. */
    private function sourceKey(string $base, int $id): string
    {
        $n = AdministrativeRequest::withoutGlobalScopes()->where('source_id', $id)->where('request_type', AdministrativeRequest::TYPE_RESULTS_APPROVAL)
            ->where(fn ($q) => $q->where('source_type', $base)->orWhere('source_type', 'like', $base . '#%'))->count();

        return $n === 0 ? $base : $base . '#' . ($n + 1);
    }

    private function requireReason(string $reason): void
    {
        if (mb_strlen(trim($reason)) < 5) {
            throw new ResultsException('السبب مطلوب (5 أحرف على الأقل).', 'validation', 422, ['reason' => ['السبب مطلوب (5 أحرف على الأقل).']]);
        }
    }
}
