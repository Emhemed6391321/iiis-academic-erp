<?php

namespace App\Services\Marks;

use App\Contracts\Marks\MarksAuditor;
use App\Events\UnlockCycleCompleted;
use App\Exceptions\Marks\IllegalSheetTransition;
use App\Exceptions\Marks\InvalidMarkInput;
use App\Exceptions\Marks\UnlockCellsPendingException;
use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkApprovalEvent;
use App\Models\Marks\MarkSheet;
use App\Models\Marks\UnlockRequest;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\AdminRequests\Handlers\GradeUnlockHandler;
use App\Services\AdministrativeRequestService;
use App\Services\Audit\AuditRecord;
use App\Services\Safety\SerialNumberAllocator;
use App\Support\Database\BusyRetry;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Single-cell unlock lifecycle (US5, data-model "Unlock cycle", research R7).
 *
 *   create        UR-YYYY-nnnnnn (unique index + retry) + an administrative_requests row of type GRADE_UNLOCK built directly
 *                 (not submit(): its duplicate guard is identity-based), open_key = mark_id keeps one open request per cell.
 *   decide        AdministrativeRequestService::decide() issues the AD-YYYY-nnnnnn decision; its GRADE_UNLOCK handler
 *                 ({@see GradeUnlockHandler}) calls {@see self::applyDecision()} in the same transaction: the approved cell gets
 *                 marks.unlock_request_id (the only editable cell), a rejection opens nothing and frees the open_key.
 *   cancel        the requester withdraws a PENDING request.
 *   relock        called by SheetStateMachine inside its re-approval transaction: clears the cell, marks the request CONSUMED
 *                 (+ AdministrativeRequestService::consume()), audits CELL_RELOCKED and dispatches UnlockCycleCompleted.
 * Every write goes through MarksAuditor in the same transaction as the change, so a failing audit rolls everything back.
 */
class UnlockService
{
    public function __construct(
        private readonly AdministrativeRequestService $requests,
        private readonly SerialNumberAllocator $allocator,
        private readonly MarksAuditor $auditor,
        private readonly MarkInputValidator $validator,
    ) {}

    // ---------------------------------------------------------------- request

    /**
     * @param  ?string  $requestedValue  two-decimal text or number; null when a status is requested
     * @param  ?string  $requestedStatus  VALUE | ABSENT_EXCUSED | ABSENT_UNEXCUSED | CHEATING (never EMPTY)
     *
     * @throws InvalidMarkInput
     */
    public function create(Mark $mark, User $requester, mixed $requestedValue, ?string $requestedStatus, string $reason, string $origin = UnlockRequest::ORIGIN_BRANCH, ?int $originId = null): UnlockRequest
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new InvalidMarkInput('سبب طلب فك الاعتماد مطلوب (5 أحرف على الأقل).');
        }
        $sheet = MarkSheet::withoutGlobalScopes()->findOrFail($mark->mark_sheet_id);
        $target = $this->target($mark, $requestedValue, $requestedStatus);
        $this->assertCanRequest($sheet, $mark);

        try {
            return BusyRetry::run(fn () => DB::transaction(function () use ($mark, $sheet, $requester, $target, $reason, $origin, $originId): UnlockRequest {
                $fresh = Mark::withoutGlobalScopes()->findOrFail($mark->id);
                $this->assertNoOpenRequest($fresh);

                $year = now()->format('Y');
                $unlock = $this->allocator->issue('unlock_requests', 'request_number', "UR-{$year}-", 6, fn (string $number) => UnlockRequest::withoutGlobalScopes()->create([
                    'request_number' => $number,
                    'branch_id' => $sheet->branch_id,
                    'mark_sheet_id' => $sheet->id,
                    'mark_id' => $fresh->id,
                    'enrollment_id' => $fresh->enrollment_id,
                    'subject_id' => $sheet->subject_id,
                    'current_value' => $fresh->raw_value,
                    'current_status' => $fresh->entry_status,
                    'requested_value' => $target['value'],
                    'requested_status' => $target['status'],
                    'reason' => $reason,
                    'requested_by' => $requester->id,
                    'status' => UnlockRequest::PENDING,
                    'origin_type' => $origin,
                    'origin_id' => $originId,
                    'open_key' => $fresh->id,
                ]));

                $admin = $this->createAdministrativeRequest($unlock, $sheet, $fresh, $requester);
                $unlock->forceFill(['administrative_request_id' => $admin->id])->save();

                $this->auditor->record(new AuditRecord(
                    eventType: 'UNLOCK_REQUESTED',
                    entityType: 'mark',
                    entityId: $this->entity($fresh, $sheet),
                    old: ['value' => $fresh->raw_value, 'status' => $fresh->entry_status],
                    new: ['value' => $target['value'], 'status' => $target['status']],
                    reason: $reason,
                    requestNo: $unlock->request_number,
                    actorId: $requester->id,
                    branchId: $sheet->branch_id,
                    description: "طلب فك اعتماد رقم {$unlock->request_number}",
                    payload: ['administrative_request_id' => $admin->id, 'origin' => $origin],
                ));

                return $unlock->fresh();
            }));
        } catch (RuntimeException $e) {
            // five unique-key collisions in a row: the cell was opened by a concurrent request, otherwise it is a busy system
            if ($e->getPrevious() instanceof UniqueConstraintViolationException && $this->hasOpenRequest($mark->id)) {
                throw $this->duplicate();
            }
            throw $e;
        }
    }

    /** @return array{value: ?string, status: string} */
    private function target(Mark $mark, mixed $value, ?string $status): array
    {
        $hasValue = $value !== null && $value !== '';
        $status = $status === null || $status === '' ? ($hasValue ? Mark::VALUE : null) : $status;
        if ($status === null || $status === Mark::EMPTY) {
            throw new InvalidMarkInput('حدّد الدرجة المطلوبة أو حالة الرصد المطلوبة (غائب بعذر أو بدون عذر أو غش).');
        }
        $n = $this->validator->normalise(['expected_version' => 1, 'status' => $status, 'value' => $hasValue ? $value : null]);
        if ($n['value'] !== null) {
            $this->validator->assertWithinMax($n['value'], $mark->max_value, MarkSheet::withoutGlobalScopes()->whereKey($mark->mark_sheet_id)->value('source') === MarkSheet::SOURCE_ENTRY);
        }
        if ($n['status'] === $mark->entry_status && ($n['value'] === null ? $mark->raw_value === null : ($mark->raw_value !== null && abs((float) $mark->raw_value - (float) $n['value']) < 0.0001))) {
            throw new InvalidMarkInput('الدرجة المطلوبة مطابقة للدرجة الحالية؛ لا حاجة لفك الاعتماد.');
        }

        return $n;
    }

    private function assertCanRequest(MarkSheet $sheet, Mark $mark): void
    {
        $locked = $sheet->source === MarkSheet::SOURCE_IMPORT
            || in_array($sheet->status, [MarkSheet::STATUS_BRANCH_APPROVED, MarkSheet::STATUS_CENTRAL_APPROVED], true);
        if (! $locked) {
            throw new InvalidMarkInput('الكشف غير معتمد بعد؛ عدّل الدرجة مباشرة بلا طلب فك اعتماد.');
        }
        if ($mark->roster_state !== Mark::ROSTER_ACTIVE) {
            throw new InvalidMarkInput('هذا الطالب خارج الكشف ولا تُعدَّل درجته.');
        }
        $this->assertNoOpenRequest($mark);
    }

    private function assertNoOpenRequest(Mark $mark): void
    {
        if ($mark->unlock_request_id !== null || $this->hasOpenRequest($mark->id)) {
            throw $this->duplicate();
        }
    }

    private function hasOpenRequest(int $markId): bool
    {
        return UnlockRequest::withoutGlobalScopes()->where('mark_id', $markId)->whereIn('status', [UnlockRequest::PENDING, UnlockRequest::APPROVED])->exists();
    }

    private function duplicate(): InvalidMarkInput
    {
        return new InvalidMarkInput('يوجد طلب فك اعتماد مفتوح لهذه الخانة؛ لا يُقدَّم طلب ثانٍ قبل إنهاء دورته.');
    }

    private function createAdministrativeRequest(UnlockRequest $unlock, MarkSheet $sheet, Mark $mark, User $requester): AdministrativeRequest
    {
        $student = Student::withoutGlobalScopes()->find(StudentEnrollment::withoutGlobalScopes()->whereKey($mark->enrollment_id)->value('student_id'));
        $year = now()->format('Y');

        return $this->allocator->issue('administrative_requests', 'request_no', "REQ-{$year}-", 6, fn (string $requestNo) => AdministrativeRequest::withoutGlobalScopes()->create([
            'request_no' => $requestNo,
            'request_type' => AdministrativeRequest::TYPE_GRADE_UNLOCK,
            'status' => AdministrativeRequest::STATUS_PENDING,
            'branch_id' => $sheet->branch_id,
            'requested_by' => $requester->id,
            'subject_name' => (string) ($student?->full_name ?? 'طالب'),
            'national_id' => $student?->national_id,
            'passport_number' => $student?->passport_number,
            'administrative_number' => $student?->administrative_number,
            'student_id' => $student?->id,
            'justification' => $unlock->reason,
            'source_type' => 'unlock_request',
            'source_id' => $unlock->id,
            'payload' => [
                'unlock_request_number' => $unlock->request_number, 'mark_id' => $mark->id, 'mark_sheet_id' => $sheet->id,
                'subject_id' => $sheet->subject_id, 'enrollment_id' => $mark->enrollment_id,
            ],
        ]));
    }

    // --------------------------------------------------------------- decision

    /**
     * Central decision. Returns the refreshed request and the numbered decision.
     *
     * @return array{0: UnlockRequest, 1: AdministrativeDecision}
     *
     * @throws InvalidMarkInput
     * @throws IllegalSheetTransition
     */
    public function decide(UnlockRequest $unlock, User $decider, string $outcome, ?string $notes): array
    {
        if (! AdministrativeRequestService::canDecideType(AdministrativeRequest::TYPE_GRADE_UNLOCK, $decider)) {
            abort(403, 'البت في طلبات فك الاعتماد من اختصاص مدير مكتب الدراسة والامتحانات.');
        }
        if (! in_array($outcome, [AdministrativeRequestService::OUTCOME_APPROVED, AdministrativeRequestService::OUTCOME_REJECTED], true)) {
            throw new InvalidMarkInput('القرار يجب أن يكون موافقة أو رفضاً.');
        }
        $notes = $notes === null ? null : trim($notes);
        if ($outcome === AdministrativeRequestService::OUTCOME_REJECTED && mb_strlen((string) $notes) < 5) {
            throw new InvalidMarkInput('سبب الرفض مطلوب (5 أحرف على الأقل).');
        }

        return BusyRetry::run(fn () => DB::transaction(function () use ($unlock, $decider, $outcome, $notes): array {
            $row = UnlockRequest::withoutGlobalScopes()->findOrFail($unlock->id);
            if ($row->status !== UnlockRequest::PENDING || $row->administrative_request_id === null) {
                throw new IllegalSheetTransition('تم البت في هذا الطلب أو سحبه مسبقاً.');
            }
            $admin = AdministrativeRequest::withoutGlobalScopes()->findOrFail($row->administrative_request_id);
            $decision = $this->requests->decide($admin, $decider, $outcome, $notes);

            return [UnlockRequest::withoutGlobalScopes()->findOrFail($row->id), $decision];
        }));
    }

    /**
     * Effect of the decision on the unlock row and the cell. Called by GradeUnlockHandler inside decide()'s transaction, so it
     * serves both this API and the generic administrative-request decide endpoint.
     */
    public function applyDecision(AdministrativeRequest $request, AdministrativeDecision $decision, User $actor): void
    {
        $unlock = UnlockRequest::withoutGlobalScopes()->where('administrative_request_id', $request->id)->first();
        if ($unlock === null) {
            return; // a GRADE_UNLOCK request not created by this feature: nothing to open
        }
        if ($unlock->status !== UnlockRequest::PENDING) {
            throw new IllegalSheetTransition('تم البت في هذا الطلب أو سحبه مسبقاً.');
        }
        $mark = Mark::withoutGlobalScopes()->findOrFail($unlock->mark_id);
        $sheet = MarkSheet::withoutGlobalScopes()->findOrFail($mark->mark_sheet_id);
        $approved = $decision->outcome === AdministrativeRequestService::OUTCOME_APPROVED;
        $now = now();

        if (! $approved) {
            if (mb_strlen(trim((string) $decision->notes)) < 5) {
                throw new InvalidMarkInput('سبب الرفض مطلوب (5 أحرف على الأقل).');
            }
            $unlock->forceFill([
                'status' => UnlockRequest::REJECTED, 'open_key' => null, 'decided_by' => $actor->id, 'decided_at' => $now, 'decision_notes' => $decision->notes,
            ])->save();
            $this->auditor->record(new AuditRecord(
                eventType: 'UNLOCK_REJECTED', entityType: 'mark', entityId: $this->entity($mark, $sheet),
                old: ['value' => $mark->raw_value, 'status' => $mark->entry_status], new: ['rejected' => true],
                reason: $decision->notes, requestNo: $unlock->request_number, approverId: $actor->id, actorId: $actor->id, branchId: $sheet->branch_id,
                description: "رفض طلب فك الاعتماد {$unlock->request_number} بالقرار {$decision->decision_number}",
                payload: ['decision_number' => $decision->decision_number],
            ));

            return;
        }

        if (in_array($sheet->status, [MarkSheet::STATUS_DRAFT, MarkSheet::STATUS_RETURNED], true) && $sheet->source === MarkSheet::SOURCE_ENTRY) {
            throw new IllegalSheetTransition('الكشف مفتوح للتعديل أصلاً؛ ارفض الطلب أو اسحبه.');
        }
        if ($mark->unlock_request_id !== null) {
            throw new IllegalSheetTransition('الخانة مفتوحة بطلب آخر.');
        }

        $unlock->forceFill(['status' => UnlockRequest::APPROVED, 'decided_by' => $actor->id, 'decided_at' => $now, 'decision_notes' => $decision->notes])->save();
        Mark::withoutGlobalScopes()->whereKey($mark->id)->update(['unlock_request_id' => $unlock->id, 'updated_at' => $now]);
        MarkApprovalEvent::create([
            'mark_sheet_id' => $sheet->id, 'action' => 'UNLOCK_OPEN', 'from_status' => $sheet->status, 'to_status' => $sheet->status, 'actor_id' => $actor->id,
            // the cell version at the opening: re-approval compares against it to know whether the cell was saved
            'note' => json_encode(['request_number' => $unlock->request_number, 'mark_id' => $mark->id, 'version' => (int) $mark->version], JSON_UNESCAPED_UNICODE),
            'unlock_request_id' => $unlock->id,
        ]);
        $this->auditor->record(new AuditRecord(
            eventType: 'UNLOCK_APPROVED', entityType: 'mark', entityId: $this->entity($mark, $sheet),
            old: ['value' => $mark->raw_value, 'status' => $mark->entry_status, 'editable' => false], new: ['editable' => true],
            reason: $unlock->reason, requestNo: $unlock->request_number, approverId: $actor->id, actorId: $actor->id, branchId: $sheet->branch_id,
            description: "فك اعتماد خانة بالطلب {$unlock->request_number} والقرار {$decision->decision_number}",
            payload: ['decision_number' => $decision->decision_number, 'administrative_request_id' => $request->id],
        ));
    }

    // ----------------------------------------------------------------- cancel

    /** @throws IllegalSheetTransition */
    public function cancel(UnlockRequest $unlock, User $actor): UnlockRequest
    {
        return BusyRetry::run(fn () => DB::transaction(function () use ($unlock, $actor): UnlockRequest {
            $row = UnlockRequest::withoutGlobalScopes()->findOrFail($unlock->id);
            $affected = UnlockRequest::withoutGlobalScopes()->whereKey($row->id)->where('status', UnlockRequest::PENDING)
                ->update(['status' => UnlockRequest::CANCELLED, 'open_key' => null, 'updated_at' => now()]);
            if ($affected !== 1) {
                throw new IllegalSheetTransition('لا يُسحب إلا طلب قيد الانتظار.');
            }
            if ($row->administrative_request_id !== null) {
                // the administrative request ends with the cancellation so it never lingers in the central inbox (no AD number: nobody decided)
                AdministrativeRequest::withoutGlobalScopes()->whereKey($row->administrative_request_id)->where('status', AdministrativeRequest::STATUS_PENDING)->update([
                    'status' => AdministrativeRequest::STATUS_REJECTED, 'decided_by' => $actor->id, 'decided_at' => now(),
                    'decision_notes' => 'سحب مقدّم الطلب طلبه قبل البت فيه.', 'updated_at' => now(),
                ]);
            }
            $mark = Mark::withoutGlobalScopes()->findOrFail($row->mark_id);
            $sheet = MarkSheet::withoutGlobalScopes()->findOrFail($mark->mark_sheet_id);
            $this->auditor->record(new AuditRecord(
                eventType: 'UNLOCK_CANCELLED', entityType: 'mark', entityId: $this->entity($mark, $sheet),
                old: ['status' => UnlockRequest::PENDING], new: ['status' => UnlockRequest::CANCELLED],
                reason: $row->reason, requestNo: $row->request_number, actorId: $actor->id, branchId: $sheet->branch_id,
                description: "سحب طلب فك الاعتماد {$row->request_number}",
            ));

            return UnlockRequest::withoutGlobalScopes()->findOrFail($row->id);
        }));
    }

    // ----------------------------------------------------------------- relock

    /**
     * Re-approval guard: every cell opened by an approved request must have been saved at least once since the opening
     * or be named in $confirmedMarkIds (the branch confirms the printed value is right). Runs inside the caller's transaction.
     *
     * @param  int[]  $confirmedMarkIds
     *
     * @throws UnlockCellsPendingException
     */
    public function assertReadyToRelock(MarkSheet $sheet, array $confirmedMarkIds): void
    {
        $marks = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->whereNotNull('unlock_request_id')->get();
        if ($marks->isEmpty()) {
            return;
        }
        $unlocks = UnlockRequest::withoutGlobalScopes()->whereIn('id', $marks->pluck('unlock_request_id'))->where('status', UnlockRequest::APPROVED)->get()->keyBy('id');
        $baseline = [];
        foreach (MarkApprovalEvent::where('action', 'UNLOCK_OPEN')->whereIn('unlock_request_id', $unlocks->keys())->get() as $event) {
            $baseline[$event->unlock_request_id] = json_decode((string) $event->note, true)['version'] ?? null;
        }
        $confirmed = array_map('intval', $confirmedMarkIds);

        $pending = [];
        foreach ($marks as $mark) {
            $unlock = $unlocks[$mark->unlock_request_id] ?? null;
            $opened = $baseline[$mark->unlock_request_id] ?? null;
            if ($unlock === null || $opened === null || (int) $mark->version > (int) $opened || in_array((int) $mark->id, $confirmed, true)) {
                continue;
            }
            $pending[] = ['mark_id' => (int) $mark->id, 'enrollment_id' => (int) $mark->enrollment_id, 'request_number' => $unlock->request_number];
        }
        if ($pending === []) {
            return;
        }
        $enrollments = StudentEnrollment::withoutGlobalScopes()->whereIn('id', array_column($pending, 'enrollment_id'))->pluck('student_id', 'id');
        $students = Student::withoutGlobalScopes()->whereIn('id', $enrollments->values())->get()->keyBy('id');
        foreach ($pending as &$cell) {
            $cell['student_name'] = $students[$enrollments[$cell['enrollment_id']] ?? 0]->full_name ?? null;
        }
        unset($cell);

        throw new UnlockCellsPendingException($pending);
    }

    /**
     * Locks every still-open cell of the sheet again and ends the cycle of each: request CONSUMED, administrative request
     * consumed, RELOCK approval event, CELL_RELOCKED audit entry (old = value at the request, new = value now) and
     * UnlockCycleCompleted after commit. Runs inside the caller's transaction.
     */
    public function relock(MarkSheet $sheet, User $actor): void
    {
        $marks = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->whereNotNull('unlock_request_id')->get();
        if ($marks->isEmpty()) {
            return;
        }
        Mark::withoutGlobalScopes()->whereIn('id', $marks->pluck('id'))->update(['unlock_request_id' => null, 'updated_at' => now()]);
        $unlocks = UnlockRequest::withoutGlobalScopes()->whereIn('id', $marks->pluck('unlock_request_id'))->get()->keyBy('id');

        $records = [];
        foreach ($marks as $mark) {
            $unlock = $unlocks[$mark->unlock_request_id] ?? null;
            if ($unlock === null) {
                continue; // a dangling id (no request row): the cell is simply locked again
            }
            UnlockRequest::withoutGlobalScopes()->whereKey($unlock->id)->update([
                'status' => UnlockRequest::CONSUMED, 'open_key' => null, 'consumed_at' => now(), 'updated_at' => now(),
            ]);
            if ($unlock->administrative_request_id !== null) {
                $admin = AdministrativeRequest::withoutGlobalScopes()->find($unlock->administrative_request_id);
                if ($admin !== null) {
                    $this->requests->consume($admin);
                }
            }
            MarkApprovalEvent::create([
                'mark_sheet_id' => $sheet->id, 'action' => 'RELOCK', 'from_status' => $sheet->status, 'to_status' => $sheet->status,
                'actor_id' => $actor->id, 'note' => $unlock->request_number, 'unlock_request_id' => $unlock->id,
            ]);
            $records[] = new AuditRecord(
                eventType: 'CELL_RELOCKED', entityType: 'mark', entityId: $this->entity($mark, $sheet),
                old: ['value' => $unlock->current_value, 'status' => $unlock->current_status],
                new: ['value' => $mark->raw_value, 'status' => $mark->entry_status],
                reason: $unlock->reason, requestNo: $unlock->request_number, approverId: $unlock->decided_by, actorId: $actor->id, branchId: $sheet->branch_id,
                description: "إعادة قفل الخانة بعد إتمام دورة الطلب {$unlock->request_number}",
            );
            $ids = [$unlock->id, $mark->id, $mark->enrollment_id];
            DB::afterCommit(fn () => event(new UnlockCycleCompleted(...$ids)));
        }
        if ($records !== []) {
            $this->auditor->recordMany($records);
        }
    }

    private function entity(Mark $mark, MarkSheet $sheet): string
    {
        return "enrollment:{$mark->enrollment_id}/subject:{$sheet->subject_id}/sheet:{$sheet->id}";
    }
}
