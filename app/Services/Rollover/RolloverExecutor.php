<?php

namespace App\Services\Rollover;

use App\Events\RolloverCompleted;
use App\Exceptions\Results\ResultsException;
use App\Models\Results\EnrollmentChangeRequest;
use App\Models\Results\RolloverItem;
use App\Models\Results\RolloverRun;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Services\Academic\EnrollmentLedger;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Support\Database\BusyRetry;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Executes a started rollover run in small bounded steps (FR-038, FR-039). Everything it writes toward the new year is an INSERT
 * through 003's EnrollmentLedger::createFollowUp; the source enrollment keeps every immutable field and only its annual_status
 * moves (PROMOTED | HELD_BACK | FAILED | GRADUATED) through EnrollmentLedger::changeStatus.
 *
 *  - a chunk of 25 items is one transaction; each item runs in its own savepoint, so one failing student is marked ERROR and the
 *    run continues (FR-039);
 *  - the pending items are read INSIDE the chunk transaction, so two parallel advance calls cannot create a student twice and an
 *    interrupted process leaves only whole items done (resume = call advance again);
 *  - re-running or resuming is idempotent: an existing live target is reused only after it is verified to match.
 */
class RolloverExecutor
{
    public const CHUNK = 25;

    /** outcome => the annual_status the SOURCE enrollment moves to; absent = unchanged */
    private const SOURCE_STATUS = [
        RolloverItem::OUTCOME_PROMOTE => 'PROMOTED',
        RolloverItem::OUTCOME_REPEAT => 'HELD_BACK',
        RolloverItem::OUTCOME_EXCEPTIONAL => 'FAILED',
        RolloverItem::OUTCOME_GRADUATE => 'GRADUATED',
    ];

    private const REASON = [
        RolloverItem::OUTCOME_PROMOTE => 'ترحيل سنوي: نقل إلى المستوى التالي',
        RolloverItem::OUTCOME_REPEAT => 'ترحيل سنوي: إعادة السنة',
        RolloverItem::OUTCOME_EXCEPTIONAL => 'ترحيل سنوي: سنة استثنائية بقرار',
        RolloverItem::OUTCOME_GRADUATE => 'ترحيل سنوي: تخرج',
    ];

    public function __construct(
        private readonly EnrollmentLedger $ledger,
        private readonly AuditLedger $audit,
        private readonly ReconciliationReporter $reporter,
        private readonly RolloverPlanner $planner,
    ) {}

    /**
     * Processes chunks until nothing is pending or $maxMillis elapsed.
     *
     * @return array<string, mixed> progress
     */
    public function advance(RolloverRun $run, int $maxMillis = 4000): array
    {
        $started = hrtime(true);
        $fresh = RolloverRun::withoutGlobalScopes()->findOrFail($run->id);
        if (in_array($fresh->status, [RolloverRun::STATUS_COMPLETED, RolloverRun::STATUS_COMPLETED_WITH_ERRORS], true)) {
            return $this->progress($fresh); // a poller that arrives after the end (or a second parallel call) just reads the result
        }
        if ($fresh->status !== RolloverRun::STATUS_RUNNING) {
            throw ResultsException::stateConflict('لا يُتابَع إلا ترحيل قيد التنفيذ.');
        }

        do {
            $processed = BusyRetry::run(fn () => DB::transaction(fn () => $this->chunk((int) $fresh->id)));
            $elapsedMs = (hrtime(true) - $started) / 1_000_000;
        } while ($processed > 0 && $elapsedMs < $maxMillis);

        $this->finalizeIfDone($fresh->id);

        return $this->progress(RolloverRun::withoutGlobalScopes()->findOrFail($run->id));
    }

    /** One pass over a PENDING-less item: the single-student retry of FR-039. */
    public function retry(RolloverItem $item): RolloverItem
    {
        $run = RolloverRun::withoutGlobalScopes()->findOrFail($item->run_id);
        if (! in_array($run->status, [RolloverRun::STATUS_RUNNING, RolloverRun::STATUS_PAUSED, RolloverRun::STATUS_COMPLETED_WITH_ERRORS], true)) {
            throw ResultsException::stateConflict('لا تُعاد معالجة طالب إلا في ترحيل جارٍ أو مكتمل مع أخطاء.');
        }
        if ($item->status !== RolloverItem::STATUS_ERROR) {
            throw ResultsException::stateConflict('لا تُعاد إلا معالجة الطلبة الذين وقع لهم خطأ.');
        }

        BusyRetry::run(fn () => DB::transaction(function () use ($item, $run): void {
            $row = RolloverItem::withoutGlobalScopes()->findOrFail($item->id);
            $source = StudentEnrollment::withoutGlobalScopes()->findOrFail($row->source_enrollment_id);
            $d = $this->planner->decideOne($source);
            $row->forceFill([
                'outcome' => $d['outcome'], 'block_reason' => $d['block_reason'], 'source_fingerprint' => $d['fingerprint'], 'error' => null,
                'status' => in_array($d['outcome'], [RolloverItem::OUTCOME_BLOCKED, RolloverItem::OUTCOME_DEFER, RolloverItem::OUTCOME_NONE], true) ? RolloverItem::STATUS_SKIPPED : RolloverItem::STATUS_PENDING,
            ])->save();
            if ($row->status === RolloverItem::STATUS_PENDING) {
                $audits = [];
                $this->handle($row, $run, $audits);
                if ($audits !== []) {
                    $this->audit->recordMany($audits, allowSystemActor: true);
                }
            }
        }));

        $this->finalizeIfDone((int) $run->id);

        return $item->fresh();
    }

    // ------------------------------------------------------------------ one chunk

    /** @return int the number of items handled (done or marked ERROR) */
    private function chunk(int $runId): int
    {
        $run = RolloverRun::withoutGlobalScopes()->findOrFail($runId);
        if ($run->status !== RolloverRun::STATUS_RUNNING) {
            return 0; // paused or cancelled by someone else while this call waited for the write lock
        }
        $items = RolloverItem::withoutGlobalScopes()->where('run_id', $runId)->where('status', RolloverItem::STATUS_PENDING)->orderBy('id')->limit(self::CHUNK)->get();
        $audits = [];
        foreach ($items as $item) {
            try {
                DB::transaction(function () use ($item, $run, &$audits): void {
                    $this->handle($item, $run, $audits);
                });
            } catch (Throwable $e) {
                $item->forceFill(['status' => RolloverItem::STATUS_ERROR, 'error' => mb_substr($e->getMessage(), 0, 1000), 'processed_at' => now()])->save();
                $audits[] = new AuditRecord(
                    eventType: 'ROLLOVER_ITEM_ERROR', entityType: 'rollover_item', entityId: $item->id,
                    new: ['status' => RolloverItem::STATUS_ERROR, 'error' => mb_substr($e->getMessage(), 0, 300)],
                    reason: 'خطأ في ترحيل قيد', actorId: $run->decided_by, branchId: (int) $run->branch_id,
                    description: 'تعذر ترحيل قيد؛ يستمر الترحيل لبقية الطلبة',
                    payload: ['run_id' => $runId, 'source_enrollment_id' => $item->source_enrollment_id],
                );
            }
        }
        if ($audits !== []) {
            $this->audit->recordMany($audits, allowSystemActor: true);
        }

        return $items->count();
    }

    /**
     * @param  AuditRecord[]  $audits
     */
    private function handle(RolloverItem $item, RolloverRun $run, array &$audits): void
    {
        $source = StudentEnrollment::withoutGlobalScopes()->find($item->source_enrollment_id);
        if ($source === null || $source->isVoided()) {
            throw new RuntimeException('قيد المصدر غير موجود أو ملغى.');
        }
        if (RolloverPlanner::fingerprint($source) !== $item->source_fingerprint) {
            throw new RuntimeException('تغيّر قيد المصدر بعد التخطيط؛ تُعاد معالجة الطالب بعد إعادة تقييمه.');
        }

        $unfit = $item->outcome === RolloverItem::OUTCOME_RESUME
            ? $source->annual_status !== 'SUSPENDED'
            : in_array($source->annual_status, ['SUSPENDED', 'DISCONTINUED', 'TRANSFERRED', 'PROVISIONAL'], true);
        if ($unfit) {
            throw new RuntimeException('تغيّرت حالة قيد المصدر بعد التخطيط؛ تُعاد معالجة الطالب بعد إعادة تقييمه.');
        }

        $target = null;
        $createdByRun = false;
        $actor = $run->decided_by !== null ? (int) $run->decided_by : null;
        if (in_array($item->outcome, [RolloverItem::OUTCOME_PROMOTE, RolloverItem::OUTCOME_REPEAT, RolloverItem::OUTCOME_EXCEPTIONAL, RolloverItem::OUTCOME_RESUME], true)) {
            $levelId = $item->outcome === RolloverItem::OUTCOME_PROMOTE ? $this->nextLevel((int) $source->study_year_id) : (int) $source->study_year_id;
            $existing = $this->ledger->liveRow((int) $source->student_id, (int) $run->to_year_id);
            $legacyBefore = $this->legacyColumns((int) $source->student_id);
            $target = $this->ledger->createFollowUp($source, $levelId, (string) $source->enrollment_type, (int) $run->to_year_id, [
                'annual_status' => $source->enrollment_type === 'INTISAB' ? 'PROVISIONAL' : 'ENROLLED',
                'is_exceptional_year' => $item->outcome === RolloverItem::OUTCOME_EXCEPTIONAL,
                'created_by_decision_id' => $run->administrative_decision_id,
                'actor_id' => $actor,
            ]);
            // only a row that did not exist before this item ran belongs to the run (a revert voids those and nothing else)
            $createdByRun = $existing === null || ((int) $item->target_enrollment_id === (int) $existing->id && (bool) $item->target_created_by_run);
            // a row created by an APPLIED type change (US6) legitimately has the new type, and the level its decision chose
            $byTypeChange = $existing !== null && (int) $existing->previous_enrollment_id === (int) $source->id
                && EnrollmentChangeRequest::withoutGlobalScopes()->where('enrollment_id', $source->id)->where('type', EnrollmentChangeRequest::TYPE_TYPE_CHANGE)
                    ->where('status', EnrollmentChangeRequest::STATUS_APPLIED)->where('resulting_enrollment_id', $existing->id)->exists();
            if ($existing !== null && ! $byTypeChange && ((int) $existing->previous_enrollment_id !== (int) $source->id || (int) $existing->study_year_id !== $levelId || $existing->enrollment_type !== $source->enrollment_type)) {
                throw new RuntimeException('للطالب قيد قائم في العام الجديد لا يطابق الترحيل المخطط.');
            }
        } elseif ($item->outcome !== RolloverItem::OUTCOME_GRADUATE) {
            throw new RuntimeException('نتيجة الترحيل لا تُنفَّذ: ' . $item->outcome);
        }

        $legacyAfter = $target === null ? null : $this->legacyColumns((int) $source->student_id);
        $to = self::SOURCE_STATUS[$item->outcome] ?? null;
        if ($to !== null && $source->annual_status !== $to) {
            $this->ledger->changeStatus($source, $to, self::REASON[$item->outcome], $actor);
        }

        $mirrorMoved = $target !== null && isset($legacyBefore) && $legacyAfter !== null && $legacyBefore !== $legacyAfter;
        $item->forceFill([
            'status' => RolloverItem::STATUS_DONE, 'target_enrollment_id' => $target?->id, 'target_created_by_run' => $target !== null && $createdByRun, 'error' => null, 'processed_at' => now(),
            'legacy_before' => $mirrorMoved ? $legacyBefore : null,
        ])->save();
        $audits[] = new AuditRecord(
            eventType: 'ROLLOVER_ITEM_DONE', entityType: 'rollover_item', entityId: $item->id,
            new: ['outcome' => $item->outcome, 'source_enrollment_id' => (int) $source->id, 'target_enrollment_id' => $target?->id],
            reason: 'ترحيل سنوي', actorId: $actor, branchId: (int) $run->branch_id,
            description: 'ترحيل قيد: ' . RolloverLabels::outcome($item->outcome),
            payload: ['run_id' => (int) $run->id],
        );
    }

    /** @return array{current_study_year_id: ?int, enrolled_academic_year_id: ?int}|null the two legacy mirror columns of the student */
    private function legacyColumns(int $studentId): ?array
    {
        $row = DB::table('students')->where('id', $studentId)->first(['current_study_year_id', 'enrolled_academic_year_id']);

        return $row === null ? null : [
            'current_study_year_id' => $row->current_study_year_id === null ? null : (int) $row->current_study_year_id,
            'enrolled_academic_year_id' => $row->enrolled_academic_year_id === null ? null : (int) $row->enrolled_academic_year_id,
        ];
    }

    private function nextLevel(int $studyYearId): int
    {
        $order = (int) StudyYear::query()->whereKey($studyYearId)->value('level_order');
        $next = StudyYear::query()->where('level_order', '>', $order)->orderBy('level_order')->value('id');
        if ($next === null) {
            throw new RuntimeException('لا يوجد مستوى تال لهذا المستوى.');
        }

        return (int) $next;
    }

    // ------------------------------------------------------------------ completion

    /** Completes the run when nothing is pending; COMPLETED only if the reconciliation balances and no item is in error. */
    public function finalizeIfDone(int $runId): void
    {
        BusyRetry::run(fn () => DB::transaction(function () use ($runId): void {
            $run = RolloverRun::withoutGlobalScopes()->findOrFail($runId);
            if (! in_array($run->status, [RolloverRun::STATUS_RUNNING, RolloverRun::STATUS_COMPLETED_WITH_ERRORS], true)) {
                return;
            }
            if (RolloverItem::withoutGlobalScopes()->where('run_id', $runId)->where('status', RolloverItem::STATUS_PENDING)->exists()) {
                return;
            }

            $report = $this->reporter->build($run);
            $status = $report['balanced'] && $report['errors'] === 0 && $report['discrepancies'] === []
                ? RolloverRun::STATUS_COMPLETED : RolloverRun::STATUS_COMPLETED_WITH_ERRORS;
            $changed = $run->status !== $status || $run->reconciliation !== $report;
            $old = $run->status;
            $run->forceFill(['status' => $status, 'reconciliation' => $report, 'completed_at' => $run->completed_at ?? now()])->save();

            if ($changed) {
                $this->audit->record(new AuditRecord(
                    eventType: 'ROLLOVER_COMPLETED', entityType: 'rollover_run', entityId: $run->id,
                    old: ['status' => $old], new: ['status' => $status, 'source_total' => $report['source_total'], 'errors' => $report['errors']],
                    reason: 'اكتمال تنفيذ الترحيل', actorId: $run->decided_by, branchId: (int) $run->branch_id,
                    description: 'اكتمل ترحيل الفرع: ' . RolloverLabels::runStatus($status),
                    payload: ['from_year_id' => $run->from_year_id, 'to_year_id' => $run->to_year_id],
                ), allowSystemActor: true);
            }
            if ($old !== $status) {
                DB::afterCommit(fn () => event(new RolloverCompleted((int) $run->id)));
            }
        }));
    }

    /** @return array<string, mixed> */
    public function progress(RolloverRun $run): array
    {
        $counts = RolloverItem::withoutGlobalScopes()->where('run_id', $run->id)->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status')->map(fn ($c) => (int) $c)->all();
        $total = array_sum($counts);
        $handled = $total - ($counts[RolloverItem::STATUS_PENDING] ?? 0);

        return [
            'run_id' => (int) $run->id, 'status' => $run->status, 'status_label' => RolloverLabels::runStatus($run->status),
            'total' => $total, 'pending' => $counts[RolloverItem::STATUS_PENDING] ?? 0, 'done' => $counts[RolloverItem::STATUS_DONE] ?? 0,
            'errors' => $counts[RolloverItem::STATUS_ERROR] ?? 0, 'skipped' => $counts[RolloverItem::STATUS_SKIPPED] ?? 0,
            'percent' => $total === 0 ? 100 : (int) floor($handled * 100 / $total),
        ];
    }
}
