<?php

namespace App\Services\Rollover;

use App\Exceptions\Results\ResultsException;
use App\Models\AcademicYear;
use App\Models\AdministrativeRequest;
use App\Models\BackupLedger;
use App\Models\BranchNotice;
use App\Models\EnrollmentStatusChange;
use App\Models\Marks\MarkSheet;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\RolloverItem;
use App\Models\Results\RolloverRun;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\Academic\EnrollmentLedger;
use App\Services\AdministrativeRequestService;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Support\Database\BusyRetry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The lifecycle of a rollover run: PLANNED -> RUNNING <-> PAUSED -> COMPLETED | COMPLETED_WITH_ERRORS, CANCELLED (before any item
 * is done) and REVERTED (before the new year has any marks or results). Each transition is one transaction with its audit entry
 * written inside it; the permission checks are the controller's. Executing items is RolloverExecutor's job.
 */
class RolloverRunService
{
    public function __construct(
        private readonly RolloverPlanner $planner,
        private readonly AdministrativeRequestService $requests,
        private readonly AuditLedger $audit,
        private readonly EnrollmentLedger $ledger,
    ) {}

    // ------------------------------------------------------------------ plan

    public function create(User $actor, int $branchId, int $fromYearId, int $toYearId, ?string $windowStart, ?string $deadline): RolloverRun
    {
        $this->planner->assertRunnable($branchId, $fromYearId, $toYearId);

        return BusyRetry::run(fn () => DB::transaction(function () use ($branchId, $fromYearId, $toYearId, $windowStart, $deadline): RolloverRun {
            $run = RolloverRun::withoutGlobalScopes()->where(['branch_id' => $branchId, 'from_year_id' => $fromYearId, 'to_year_id' => $toYearId])->first();
            if ($run !== null && ! in_array($run->status, [RolloverRun::STATUS_PLANNED, RolloverRun::STATUS_CANCELLED, RolloverRun::STATUS_REVERTED], true)) {
                throw ResultsException::stateConflict('يوجد تشغيل ترحيل لهذا الفرع والعام بدأ تنفيذه؛ لا يُخطَّط من جديد.');
            }
            $attrs = ['window_start_at' => $windowStart, 'deadline_at' => $deadline, 'status' => RolloverRun::STATUS_PLANNED, 'completed_at' => null];
            if ($run === null) {
                $run = RolloverRun::withoutGlobalScopes()->create($attrs + ['branch_id' => $branchId, 'from_year_id' => $fromYearId, 'to_year_id' => $toYearId]);
            } else {
                $run->forceFill($attrs)->save();
            }
            $this->planner->plan($run);

            return $run->fresh();
        }));
    }

    // ------------------------------------------------------------------ start / pause / cancel

    /** Starts (PLANNED) or resumes (PAUSED) the run. */
    public function start(User $actor, RolloverRun $run, string $notes): RolloverRun
    {
        if (mb_strlen(trim($notes)) < 5) {
            throw new ResultsException('ملاحظات قرار الترحيل مطلوبة (5 أحرف على الأقل).', 'validation', 422, ['notes' => ['ملاحظات قرار الترحيل مطلوبة (5 أحرف على الأقل).']]);
        }

        return BusyRetry::run(fn () => DB::transaction(function () use ($actor, $run, $notes): RolloverRun {
            $row = RolloverRun::withoutGlobalScopes()->findOrFail($run->id);
            if ($row->status === RolloverRun::STATUS_PAUSED) {
                $row->forceFill(['status' => RolloverRun::STATUS_RUNNING])->save();
                $this->record('ROLLOVER_STARTED', $row, ['status' => RolloverRun::STATUS_PAUSED], ['status' => RolloverRun::STATUS_RUNNING], 'استئناف الترحيل بعد التوقف', $actor);

                return $row->fresh();
            }
            if ($row->status !== RolloverRun::STATUS_PLANNED) {
                throw ResultsException::stateConflict('لا يبدأ إلا ترحيل مخطط، ولا يبدأ مرتين.');
            }
            $this->planner->assertRunnable((int) $row->branch_id, (int) $row->from_year_id, (int) $row->to_year_id);
            if (RolloverRun::withoutGlobalScopes()->where('branch_id', $row->branch_id)->where('status', RolloverRun::STATUS_RUNNING)->where('id', '!=', $row->id)->exists()) {
                throw new ResultsException('يوجد ترحيل آخر قيد التنفيذ لهذا الفرع.', 'blocked');
            }
            $backup = $this->verifiedBackup();

            // the plan is refreshed at the moment of the start: an appeal or a request opened since the dry run holds its student back
            $this->planner->plan($row);

            $decision = $this->requests->issueDirectDecision(AdministrativeRequest::TYPE_RESULTS_APPROVAL, null, AdministrativeRequestService::OUTCOME_APPROVED, $actor, $notes, [
                'subject_name' => 'ترحيل الفرع من عام ' . AcademicYear::withoutGlobalScopes()->whereKey($row->from_year_id)->value('name') . ' إلى ' . AcademicYear::withoutGlobalScopes()->whereKey($row->to_year_id)->value('name'),
                'branch_id' => (int) $row->branch_id, 'justification' => $notes,
                'payload' => ['kind' => 'ROLLOVER', 'rollover_run_id' => $row->id, 'branch_id' => (int) $row->branch_id, 'from_year_id' => (int) $row->from_year_id, 'to_year_id' => (int) $row->to_year_id],
                'source_type' => $this->sourceKey('rollover_run', (int) $row->id), 'source_id' => $row->id,
            ]);
            $row->forceFill([
                'status' => RolloverRun::STATUS_RUNNING, 'started_at' => now(), 'decided_by' => $actor->id,
                'administrative_decision_id' => $decision->id,
                'backup_ref' => $backup['id'], 'backup_sha256' => $backup['sha256'], 'backup_verified_at' => $backup['taken_at'],
            ])->save();
            $this->record('ROLLOVER_STARTED', $row, ['status' => RolloverRun::STATUS_PLANNED], [
                'status' => RolloverRun::STATUS_RUNNING, 'decision_number' => $decision->decision_number, 'backup_ref' => $backup['id'], 'backup_sha256' => $backup['sha256'],
            ], $notes, $actor, $decision->decision_number);

            return $row->fresh();
        }));
    }

    public function pause(User $actor, RolloverRun $run): RolloverRun
    {
        return BusyRetry::run(fn () => DB::transaction(function () use ($actor, $run): RolloverRun {
            $row = RolloverRun::withoutGlobalScopes()->findOrFail($run->id);
            if ($row->status !== RolloverRun::STATUS_RUNNING) {
                throw ResultsException::stateConflict('لا يُوقَف مؤقتاً إلا ترحيل قيد التنفيذ.');
            }
            $row->forceFill(['status' => RolloverRun::STATUS_PAUSED])->save();
            $this->record('ROLLOVER_PAUSED', $row, ['status' => RolloverRun::STATUS_RUNNING], ['status' => RolloverRun::STATUS_PAUSED], 'إيقاف الترحيل مؤقتاً', $actor);

            return $row->fresh();
        }));
    }

    public function cancel(User $actor, RolloverRun $run, string $reason): RolloverRun
    {
        $this->requireReason($reason);

        return BusyRetry::run(fn () => DB::transaction(function () use ($actor, $run, $reason): RolloverRun {
            $row = RolloverRun::withoutGlobalScopes()->findOrFail($run->id);
            if (! in_array($row->status, [RolloverRun::STATUS_PLANNED, RolloverRun::STATUS_RUNNING, RolloverRun::STATUS_PAUSED], true)) {
                throw ResultsException::stateConflict('لا يُلغى إلا ترحيل مخطط أو جارٍ أو متوقف.');
            }
            if (RolloverItem::withoutGlobalScopes()->where('run_id', $row->id)->where('status', RolloverItem::STATUS_DONE)->exists()) {
                throw ResultsException::stateConflict('بدأ ترحيل بعض القيود فلا يُلغى التشغيل؛ يُتراجع عنه بصلاحية التجاوز إن لم يبدأ العام الجديد.');
            }
            $old = $row->status;
            $row->forceFill(['status' => RolloverRun::STATUS_CANCELLED])->save();
            $this->record('ROLLOVER_CANCELLED', $row, ['status' => $old], ['status' => RolloverRun::STATUS_CANCELLED], $reason, $actor);

            return $row->fresh();
        }));
    }

    // ------------------------------------------------------------------ per-student exceptional decision

    /** A central decision lets one blocked student (two consecutive failed years) be rolled as an exceptional year. */
    public function exceptional(User $actor, RolloverItem $item, string $notes): RolloverItem
    {
        $this->requireReason($notes);

        return BusyRetry::run(fn () => DB::transaction(function () use ($actor, $item, $notes): RolloverItem {
            $row = RolloverItem::withoutGlobalScopes()->findOrFail($item->id);
            $run = RolloverRun::withoutGlobalScopes()->findOrFail($row->run_id);
            if (! in_array($run->status, [RolloverRun::STATUS_PLANNED, RolloverRun::STATUS_RUNNING, RolloverRun::STATUS_PAUSED, RolloverRun::STATUS_COMPLETED, RolloverRun::STATUS_COMPLETED_WITH_ERRORS], true)) {
                throw ResultsException::stateConflict('لا يُتخذ قرار استثنائي في ترحيل ملغى أو مُتراجَع عنه.');
            }
            if ($row->outcome !== RolloverItem::OUTCOME_BLOCKED || $row->block_reason !== RolloverItem::BLOCK_TWO_CONSECUTIVE_FAILS) {
                throw ResultsException::stateConflict('السنة الاستثنائية للطلبة المحجوبين برسوب عامين متتاليين فقط.');
            }
            $student = Student::withoutGlobalScopes()->findOrFail(StudentEnrollment::withoutGlobalScopes()->whereKey($row->source_enrollment_id)->value('student_id'));
            $decision = $this->requests->issueDirectDecision(AdministrativeRequest::TYPE_RESULTS_APPROVAL, $student, AdministrativeRequestService::OUTCOME_APPROVED, $actor, $notes, [
                'justification' => $notes,
                'payload' => ['kind' => 'ROLLOVER_EXCEPTIONAL', 'rollover_run_id' => $run->id, 'rollover_item_id' => $row->id, 'source_enrollment_id' => $row->source_enrollment_id],
                'source_type' => 'rollover_item', 'source_id' => $row->id,
            ]);
            $row->forceFill(['outcome' => RolloverItem::OUTCOME_EXCEPTIONAL, 'status' => RolloverItem::STATUS_PENDING, 'block_reason' => null, 'error' => null, 'processed_at' => null])->save();
            if (in_array($run->status, [RolloverRun::STATUS_COMPLETED, RolloverRun::STATUS_COMPLETED_WITH_ERRORS], true)) {
                $run->forceFill(['status' => RolloverRun::STATUS_RUNNING, 'completed_at' => null])->save();
            }
            $this->audit->record(new AuditRecord(
                eventType: 'ROLLOVER_EXCEPTIONAL_DECIDED', entityType: 'rollover_item', entityId: $row->id,
                old: ['outcome' => RolloverItem::OUTCOME_BLOCKED, 'block_reason' => RolloverItem::BLOCK_TWO_CONSECUTIVE_FAILS],
                new: ['outcome' => RolloverItem::OUTCOME_EXCEPTIONAL, 'decision_number' => $decision->decision_number],
                reason: $notes, requestNo: $decision->decision_number, approverId: $actor->id, actorId: $actor->id, branchId: (int) $run->branch_id,
                description: "قرار سنة استثنائية لطالب محجوب بالقرار {$decision->decision_number}",
                payload: ['run_id' => (int) $run->id],
            ));

            return $row->fresh();
        }));
    }

    // ------------------------------------------------------------------ revert

    /**
     * Reverses a rollover that has not been built upon: the follow-up enrollments are VOIDED (never deleted), the source statuses
     * and the legacy student mirror return to what they were, the items become REVERTED. Refused as soon as the new year holds
     * marks or results of the branch (then the verified backup is restored on a maintenance window instead).
     */
    public function revert(User $actor, RolloverRun $run, string $reason): RolloverRun
    {
        $this->requireReason($reason);

        return BusyRetry::run(fn () => DB::transaction(function () use ($actor, $run, $reason): RolloverRun {
            $row = RolloverRun::withoutGlobalScopes()->findOrFail($run->id);
            if (! in_array($row->status, [RolloverRun::STATUS_PAUSED, RolloverRun::STATUS_COMPLETED, RolloverRun::STATUS_COMPLETED_WITH_ERRORS], true)) {
                throw ResultsException::stateConflict('يُتراجع عن ترحيل متوقف أو مكتمل فقط (أوقف الترحيل الجاري أولاً).');
            }
            if ($this->newYearHasActivity($row)) {
                throw new ResultsException('بدأ العمل في العام الجديد (كشوف درجات أو نتائج)؛ لا يُتراجع عن الترحيل. تُستعاد النسخة الاحتياطية في نافذة صيانة.', 'blocked');
            }

            $actorId = $actor->id;
            $reverted = 0;
            $items = RolloverItem::withoutGlobalScopes()->where('run_id', $row->id)->where('status', RolloverItem::STATUS_DONE)->orderBy('id')->get();
            foreach ($items as $item) {
                $source = StudentEnrollment::withoutGlobalScopes()->find($item->source_enrollment_id);
                $target = $item->target_enrollment_id ? StudentEnrollment::withoutGlobalScopes()->find($item->target_enrollment_id) : null;

                // only a follow-up the run itself created is voided; one it adopted (e.g. made by an applied type change) is not the run's to undo
                if ($target !== null && ! $target->isVoided() && $item->target_created_by_run) {
                    $this->ledger->void($target, "تراجع عن الترحيل: {$reason}", $actorId);
                    $this->restoreLegacyMirror($item, $target, (int) $row->to_year_id);
                }
                if ($source !== null) {
                    $change = EnrollmentStatusChange::query()->where('enrollment_id', $source->id)->orderByDesc('id')->first();
                    if ($change !== null && $change->to_status === $source->annual_status && $change->from_status !== $source->annual_status && ! $source->isVoided()) {
                        $this->ledger->changeStatus($source, $change->from_status, "تراجع عن الترحيل: {$reason}", $actorId);
                    }
                }
                $item->forceFill(['status' => RolloverItem::STATUS_REVERTED])->save();
                $reverted++;
            }

            $old = $row->status;
            $row->forceFill(['status' => RolloverRun::STATUS_REVERTED])->save();
            $this->record('ROLLOVER_REVERTED', $row, ['status' => $old], ['status' => RolloverRun::STATUS_REVERTED, 'reverted_items' => $reverted], $reason, $actor, null, ['reverted_items' => $reverted]);

            return $row->fresh();
        }));
    }

    private function newYearHasActivity(RolloverRun $run): bool
    {
        return MarkSheet::withoutGlobalScopes()->importVisible()->where('branch_id', $run->branch_id)->where('academic_year_id', $run->to_year_id)->exists()
            || EnrollmentResult::withoutGlobalScopes()->importVisible()->where('branch_id', $run->branch_id)->where('academic_year_id', $run->to_year_id)->exists();
    }

    /** Puts the two legacy columns back, but only while they still hold exactly what the rollover wrote (a later edit is never undone). */
    private function restoreLegacyMirror(RolloverItem $item, StudentEnrollment $target, int $toYearId): void
    {
        $before = $item->legacy_before;
        if (! is_array($before)) {
            return;
        }
        $student = DB::table('students')->where('id', $target->student_id)->first(['current_study_year_id', 'enrolled_academic_year_id']);
        if ($student !== null && (int) $student->enrolled_academic_year_id === $toYearId && (int) $student->current_study_year_id === (int) $target->study_year_id) {
            DB::table('students')->where('id', $target->student_id)->update([
                'current_study_year_id' => $before['current_study_year_id'], 'enrolled_academic_year_id' => $before['enrolled_academic_year_id'],
            ]);
        }
    }

    // ------------------------------------------------------------------ overdue

    /** @return \Illuminate\Support\Collection<int, RolloverRun> runs past their deadline that are not complete (HQ board = this query) */
    public function overdue(?Carbon $at = null)
    {
        return RolloverRun::withoutGlobalScopes()->whereNotNull('deadline_at')->where('deadline_at', '<', $at ?? now())
            ->whereNotIn('status', [RolloverRun::STATUS_COMPLETED, RolloverRun::STATUS_CANCELLED, RolloverRun::STATUS_REVERTED])
            ->orderBy('deadline_at')->get();
    }

    /** One notice per overdue branch per day; nothing for a completed run. @return int notices created */
    public function warnOverdue(?Carbon $at = null): int
    {
        $now = $at ?? now();
        $created = 0;
        foreach ($this->overdue($now) as $run) {
            if ($run->last_warned_at !== null && $run->last_warned_at->isSameDay($now)) {
                continue;
            }
            BusyRetry::run(fn () => DB::transaction(function () use ($run, $now): void {
                BranchNotice::notify((int) $run->branch_id, 'تأخر ترحيل الفرع إلى العام الجديد',
                    'انقضت المدة المحددة لترحيل الفرع (' . $run->deadline_at->format('Y-m-d') . ') ولم يكتمل. يرجى إكمال الترحيل في أقرب وقت.');
                $run->forceFill(['last_warned_at' => $now])->save();
                $this->audit->record(new AuditRecord(
                    eventType: 'ROLLOVER_OVERDUE_WARNED', entityType: 'rollover_run', entityId: $run->id,
                    new: ['deadline_at' => $run->deadline_at->toIso8601String()], reason: 'تنبيه تأخر الترحيل', branchId: (int) $run->branch_id,
                    description: 'إرسال إنذار تأخر الترحيل للفرع',
                ), allowSystemActor: true);
            }));
            $created++;
        }

        return $created;
    }

    // ------------------------------------------------------------------ helpers

    /** @return array{id: int, sha256: string, taken_at: mixed} */
    private function verifiedBackup(): array
    {
        $backup = BackupLedger::latestVerified();
        $maxHours = (int) config('results.rollover.backup_max_age_hours', 24);
        $takenAt = $backup === null ? null : Carbon::parse($backup['taken_at']);
        if ($backup === null || $takenAt->lt(now()->subHours($maxHours))) {
            throw new ResultsException("لا يبدأ الترحيل دون نسخة احتياطية موثّقة ومتحقَّق منها لا يزيد عمرها على {$maxHours} ساعة.", 'blocked', 422, ['backup' => ['لا توجد نسخة احتياطية حديثة موثّقة.']]);
        }

        return ['id' => $backup['id'], 'sha256' => $backup['sha256'], 'taken_at' => $takenAt];
    }

    /**
     * administrative_requests is unique on (source_type, source_id, request_type): a run that is reverted and started again needs a
     * distinct source key for its second decision (the first one stays as the record of the first attempt).
     */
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

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  array<string, mixed>  $extra
     */
    private function record(string $event, RolloverRun $run, array $old, array $new, string $reason, User $actor, ?string $requestNo = null, array $extra = []): void
    {
        $this->audit->record(new AuditRecord(
            eventType: $event, entityType: 'rollover_run', entityId: $run->id, old: $old, new: $new, reason: $reason, requestNo: $requestNo,
            approverId: $requestNo !== null ? $actor->id : null, actorId: $actor->id, branchId: (int) $run->branch_id,
            description: 'الترحيل السنوي: ' . RolloverLabels::runStatus($new['status'] ?? $run->status),
            payload: ['from_year_id' => (int) $run->from_year_id, 'to_year_id' => (int) $run->to_year_id] + $extra,
        ));
    }
}
