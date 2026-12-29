<?php

namespace App\Services\Marks;

use App\Contracts\Marks\MarksAuditor;
use App\Events\SheetBranchApproved;
use App\Events\SheetCentralApproved;
use App\Events\SheetReturned;
use App\Exceptions\Marks\IllegalSheetTransition;
use App\Exceptions\Marks\IncompleteSheetException;
use App\Exceptions\Marks\InvalidMarkInput;
use App\Exceptions\Marks\VersionConflictException;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkApprovalEvent;
use App\Models\Marks\MarkSheet;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Models\User;
use App\Services\Academic\RuleSetResolver;
use App\Services\Audit\AuditRecord;
use App\Support\Database\BusyRetry;
use Illuminate\Support\Facades\DB;

/**
 * The ONLY writer of mark_sheets.status (data-model "State machine"). Every move:
 *  - checks the legal source states and the sheet `version` (optimistic lock, 409 on a stale one),
 *  - updates the sheet with a version-guarded UPDATE,
 *  - appends a mark_approval_events row and a protected audit entry through MarksAuditor,
 * all in one short IMMEDIATE transaction wrapped by BusyRetry, so a failing audit rolls the move back.
 *
 *   draft | returned --approveBranch--> branch_approved --approveCentral--> central_approved   (central only if requires_central)
 *   branch_approved | central_approved --returnForRules--> returned                           (the year's rules changed and a mark no longer fits them)
 *   branch_approved --returnToBranch--> returned                                              (requires_central, or a student was enrolled after the approval)
 *   branch_approved | central_approved --reapprove (after an unlock cycle)--> branch_approved (reapproval = true)
 */
class SheetStateMachine
{
    public function __construct(
        private readonly MarksAuditor $auditor,
        private readonly MarksPeriodGate $gate,
        private readonly UnlockService $unlocks,
    ) {}

    /**
     * Branch final approval: locks the sheet. Every required, active cell must hold a value or a status.
     *
     * @throws IncompleteSheetException
     */
    public function approveBranch(MarkSheet $sheet, User $actor, int $expectedVersion, ?string $note = null): MarkSheet
    {
        return $this->move($sheet, $actor, $expectedVersion, 'BRANCH_APPROVE', [MarkSheet::STATUS_DRAFT, MarkSheet::STATUS_RETURNED],
            MarkSheet::STATUS_BRANCH_APPROVED, 'SHEET_BRANCH_APPROVED', $note,
            ['branch_approved_by' => $actor->id, 'branch_approved_at' => now(), 'reapproval' => false],
            SheetBranchApproved::class, gated: true, requireComplete: true);
    }

    /** Central approval of a sheet whose period requires it. */
    public function approveCentral(MarkSheet $sheet, User $actor, int $expectedVersion, ?string $note = null): MarkSheet
    {
        return $this->move($sheet, $actor, $expectedVersion, 'CENTRAL_APPROVE', [MarkSheet::STATUS_BRANCH_APPROVED],
            MarkSheet::STATUS_CENTRAL_APPROVED, 'SHEET_CENTRAL_APPROVED', $note,
            ['central_approved_by' => $actor->id, 'central_approved_at' => now()],
            SheetCentralApproved::class, needsCentral: true);
    }

    /** Central send-back to the branch; the reason is mandatory. */
    public function returnToBranch(MarkSheet $sheet, User $actor, int $expectedVersion, string $reason): MarkSheet
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new InvalidMarkInput('سبب الإعادة إلى الفرع مطلوب (5 أحرف على الأقل).');
        }

        return $this->move($sheet, $actor, $expectedVersion, 'RETURN', [MarkSheet::STATUS_BRANCH_APPROVED],
            MarkSheet::STATUS_RETURNED, 'SHEET_RETURNED', $reason,
            ['returned_by' => $actor->id, 'returned_at' => now(), 'return_reason' => $reason],
            SheetReturned::class, needsCentral: true);
    }

    /** A new rule-set version refuses marks of an approved sheet: it opens again for the branch (called by RuleVersionRollout only). */
    public function returnForRules(MarkSheet $sheet, User $actor, string $reason): MarkSheet
    {
        return $this->move($sheet, $actor, (int) $sheet->version, 'RETURN', [MarkSheet::STATUS_BRANCH_APPROVED, MarkSheet::STATUS_CENTRAL_APPROVED],
            MarkSheet::STATUS_RETURNED, 'SHEET_RETURNED', $reason,
            ['returned_by' => $actor->id, 'returned_at' => now(), 'return_reason' => $reason, 'central_approved_by' => null, 'central_approved_at' => null],
            SheetReturned::class);
    }

    /**
     * Re-lock after an unlock cycle: only legal while some cell still carries an approved unlock request.
     * The sheet falls back to branch_approved with reapproval = true, so a sheet that requires central approval
     * re-enters the central queue. Every open cell must have been saved since it was opened or be listed in
     * $confirmedMarkIds (US5.4). An imported (history) sheet keeps its final status: only its cells are locked again.
     *
     * @param  int[]  $confirmedMarkIds  open cells the branch confirms are correct as they stand
     */
    public function reapprove(MarkSheet $sheet, User $actor, int $expectedVersion, ?string $note = null, array $confirmedMarkIds = []): MarkSheet
    {
        return $this->move($sheet, $actor, $expectedVersion, 'REAPPROVE', [MarkSheet::STATUS_BRANCH_APPROVED, MarkSheet::STATUS_CENTRAL_APPROVED],
            MarkSheet::STATUS_BRANCH_APPROVED, 'SHEET_REAPPROVED', $note,
            ['branch_approved_by' => $actor->id, 'branch_approved_at' => now(), 'central_approved_by' => null, 'central_approved_at' => null, 'reapproval' => true],
            SheetBranchApproved::class, gated: true, requireUnlocked: true, confirmedMarks: $confirmedMarkIds);
    }

    /**
     * @param  array<int, string>  $from
     * @param  array<string, mixed>  $columns
     * @param  class-string  $eventClass
     */
    private function move(
        MarkSheet $sheet, User $actor, int $expectedVersion, string $action, array $from, string $to, string $auditEvent, ?string $note,
        array $columns, string $eventClass, bool $gated = false, bool $requireComplete = false, bool $requireUnlocked = false, bool $needsCentral = false,
        array $confirmedMarks = [],
    ): MarkSheet {
        $levelOrder = (int) StudyYear::whereKey($sheet->study_level_id)->value('level_order');
        $override = false;
        $unlockBypass = null;
        $imported = $sheet->source !== MarkSheet::SOURCE_ENTRY;
        if ($gated && ! $imported && ! $this->gate->isOpen($sheet->period_key, $sheet->branch_id, $sheet->academic_year_id, $levelOrder)) {
            if ($actor->isSuperAdmin()) {
                $override = true; // audited inside the transaction
            } else {
                // M-7: re-approving a sheet whose cells an approved unlock request opened is allowed after the period closed
                $unlockBypass = $action === 'REAPPROVE' ? $this->gate->unlockBypassForSheet($sheet->id) : null;
                if ($unlockBypass === null) {
                    $this->gate->assertOpen($sheet->period_key, $sheet->branch_id, $sheet->academic_year_id, $levelOrder, $actor, $note); // throws
                }
            }
        }

        $fresh = BusyRetry::run(fn () => DB::transaction(function () use ($sheet, $actor, $expectedVersion, $action, $from, $to, $auditEvent, $note, $columns, $override, $unlockBypass, $levelOrder, $requireComplete, $requireUnlocked, $needsCentral, $confirmedMarks): MarkSheet {
            $current = MarkSheet::withoutGlobalScopes()->findOrFail($sheet->id);
            // imported history is read-only; the one exception is re-locking a cell that an approved unlock request opened
            if ($current->source !== MarkSheet::SOURCE_ENTRY && $action !== 'REAPPROVE') {
                throw new IllegalSheetTransition('الكشوف المستوردة من الأعوام السابقة للقراءة فقط.');
            }
            if ($current->source !== MarkSheet::SOURCE_ENTRY) {
                $to = $current->status; // stays final, never re-queued
                $columns = [];
            }
            if ((int) $current->version !== $expectedVersion) {
                throw new VersionConflictException([$this->staleSheet($current)], 'تغيّرت حالة الكشف بعد تحميلك له. حدّث الصفحة ثم أعد المحاولة.');
            }
            if (! in_array($current->status, $from, true)
                || ($needsCentral && ! $current->requires_central && ! ($action === 'RETURN' && $this->hasLateStudents($current)))) {
                throw new IllegalSheetTransition;
            }
            if ($action === 'CENTRAL_APPROVE' && $current->component === MarkSheet::COMPONENT_DIPLOMA_EXAM && $this->hasMarksOf($current, $actor)) {
                throw new IllegalSheetTransition('أدخلتَ درجات في هذا الكشف، فيعتمده مركزياً شخص آخر.');
            }
            if (in_array($action, ['BRANCH_APPROVE', 'CENTRAL_APPROVE', 'REAPPROVE'], true) && $current->source === MarkSheet::SOURCE_ENTRY
                && ! app(RuleSetResolver::class)->hasEffective((int) $current->academic_year_id)) {
                throw new InvalidMarkInput('قواعد هذا العام مسحوبة للتعديل. يُعتمد الكشف بعد نشرها.');
            }
            if ($requireUnlocked && ! Mark::withoutGlobalScopes()->where('mark_sheet_id', $current->id)->whereNotNull('unlock_request_id')->exists()) {
                throw new IllegalSheetTransition('لا توجد خانة مفتوحة بطلب فك اعتماد في هذا الكشف.');
            }
            if ($requireUnlocked) {
                $this->unlocks->assertReadyToRelock($current, $confirmedMarks);
            }
            if ($requireComplete && $current->source === MarkSheet::SOURCE_ENTRY
                && Mark::withoutGlobalScopes()->where('mark_sheet_id', $current->id)->where('roster_state', Mark::ROSTER_ACTIVE)->whereNull('max_value')->exists()) {
                throw new InvalidMarkInput('في الكشف طلبة لا توجد قاعدة لصفة قيدهم في قواعد هذا العام. اطلب من الإدارة العامة إضافة القاعدة ثم أعد الاعتماد.');
            }
            if (($requireComplete || $action === 'REAPPROVE') && $current->source === MarkSheet::SOURCE_ENTRY) {
                $drift = app(SheetFactory::class)->rosterDrift($current);
                if ($drift['added'] !== [] || $drift['left'] !== []) {
                    throw new \App\Exceptions\Marks\RosterChangedException($drift['added'], $drift['left']);
                }
            }
            if ($requireComplete) {
                $missing = $this->missing($current);
                if ($missing !== []) {
                    throw new IncompleteSheetException($missing);
                }
                $refused = Mark::withoutGlobalScopes()->where('mark_sheet_id', $current->id)->refusedByLimit()->count();
                if ($refused > 0) {
                    throw new InvalidMarkInput("في الكشف درجات أعلى من الحد في القواعد الحالية (عددها {$refused}). صحّحها ثم أعد الاعتماد.");
                }
                // marks stored with a fraction before 2.30.0 are corrected by the branch first (owner 2026-12-24); a re-approval after an
                // unlock is not held back, its other cells are locked
                $fractions = Mark::withoutGlobalScopes()->where('mark_sheet_id', $current->id)->where('roster_state', Mark::ROSTER_ACTIVE)
                    ->where('entry_status', Mark::VALUE)->whereRaw('raw_value <> ROUND(raw_value)')->count();
                if ($fractions > 0) {
                    throw new InvalidMarkInput("في الكشف درجات بكسور (عددها {$fractions}). اكتبها أرقاماً صحيحة ثم أعد الاعتماد.");
                }
            }
            if ($override) {
                $this->gate->assertOpen($current->period_key, $current->branch_id, $current->academic_year_id, $levelOrder, $actor, $note);
            }
            if ($unlockBypass !== null) {
                $this->gate->recordUnlockBypass($current->period_key, $current->branch_id, $current->academic_year_id, $levelOrder, $unlockBypass, $actor);
            }

            $values = ['status' => $to, 'version' => $expectedVersion + 1, 'updated_at' => now()] + $columns;
            $affected = MarkSheet::withoutGlobalScopes()->whereKey($current->id)->where('version', $expectedVersion)->whereIn('status', $from)->update($values);
            if ($affected !== 1) {
                throw new VersionConflictException([$this->staleSheet(MarkSheet::withoutGlobalScopes()->findOrFail($current->id))], 'تغيّرت حالة الكشف بعد تحميلك له. حدّث الصفحة ثم أعد المحاولة.');
            }

            if ($action === 'REAPPROVE' || $action === 'BRANCH_APPROVE') {
                // US5: cells still opened by an unlock are locked again (a branch approval after a central return covers them too)
                $this->unlocks->relock($current, $actor);
            }

            MarkApprovalEvent::create([
                'mark_sheet_id' => $current->id, 'action' => $action, 'from_status' => $current->status, 'to_status' => $to,
                'actor_id' => $actor->id, 'note' => $note,
            ]);
            $this->auditor->record(new AuditRecord(
                eventType: $auditEvent,
                entityType: 'mark_sheet',
                entityId: "sheet:{$current->id}",
                old: ['status' => $current->status, 'version' => (int) $current->version],
                new: ['status' => $to, 'version' => $expectedVersion + 1],
                reason: $note,
                actorId: $actor->id,
                branchId: $current->branch_id,
            ));

            return MarkSheet::withoutGlobalScopes()->findOrFail($current->id);
        }));

        if ($fresh->source === MarkSheet::SOURCE_ENTRY) { // imported history never enters the approval flow events
            DB::afterCommit(fn () => event(new $eventClass(
                $fresh->id, $fresh->branch_id, $fresh->academic_year_id, $fresh->study_level_id, $fresh->subject_id, $fresh->period_key, $fresh->round,
            )));
        }

        return $fresh;
    }

    /**
     * Students enrolled after the branch approval have no cell here, so no unlock request can reach them: the sheet goes back
     * to the branch even when it needs no central approval. A correction of an existing mark still needs an unlock request.
     */
    public function hasLateStudents(MarkSheet $sheet): bool
    {
        return $sheet->source === MarkSheet::SOURCE_ENTRY && $sheet->status === MarkSheet::STATUS_BRANCH_APPROVED
            && app(SheetFactory::class)->rosterDrift($sheet)['added'] !== [];
    }

    /** Owner decision 2026-12-26: whoever entered or corrected a mark of a diploma sheet does not approve it centrally, the general manager included. */
    private function hasMarksOf(MarkSheet $sheet, User $actor): bool
    {
        return Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->where('roster_state', Mark::ROSTER_ACTIVE)->where('entry_status', '!=', Mark::EMPTY)
            ->where(fn ($q) => $q->where('entered_by', $actor->id)->orWhere('updated_by', $actor->id))->exists();
    }

    /** @return array<int, array{enrollment_id: int, name: ?string}> active required cells that are still empty */
    public function missing(MarkSheet $sheet): array
    {
        $rows = Mark::withoutGlobalScopes()->importVisible()->where('mark_sheet_id', $sheet->id)
            ->where('is_required', true)->where('roster_state', Mark::ROSTER_ACTIVE)->where('entry_status', Mark::EMPTY)
            ->orderBy('id')->get(['id', 'enrollment_id']);
        if ($rows->isEmpty()) {
            return [];
        }
        $enrollments = StudentEnrollment::withoutGlobalScopes()->whereIn('id', $rows->pluck('enrollment_id'))->get()->keyBy('id');
        $students = Student::withoutGlobalScopes()->whereIn('id', $enrollments->pluck('student_id'))->get()->keyBy('id');

        return $rows->map(fn ($m) => [
            'enrollment_id' => (int) $m->enrollment_id,
            'name' => $students[$enrollments[$m->enrollment_id]->student_id ?? 0]->full_name ?? null,
        ])->all();
    }

    /** @return array<string, mixed> */
    private function staleSheet(MarkSheet $s): array
    {
        return ['sheet_id' => $s->id, 'server_status' => $s->status, 'server_version' => (int) $s->version];
    }
}
