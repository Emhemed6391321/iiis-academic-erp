<?php

namespace App\Services\Results;

use App\Events\ResultsChanged;
use App\Events\UnlockCycleCompleted;
use App\Exceptions\Marks\InvalidMarkInput;
use App\Exceptions\Results\ResultsException;
use App\Models\AcademicYear;
use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\Marks\UnlockRequest;
use App\Models\Results\Appeal;
use App\Models\Results\AppealSubject;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRelease;
use App\Models\Results\RoundAssignment;
use App\Models\Results\SubjectResult;
use App\Models\RuleSetVersion;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\Academic\RuleSetResolver;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Marks\MarkInputValidator;
use App\Services\Marks\UnlockRequestService;
use App\Services\SecureFileVaultService;
use App\Services\Safety\SerialNumberAllocator;
use App\Support\Database\BusyRetry;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Appeals (الطعون) against announced results (feature 005 US4, research R5).
 *
 *  file()          only while the release of that round is ANNOUNCED and now <= the deadline stored at announcement (ResultGate
 *                  APPEAL_FILING); at most the release's stored subject limit; failed subjects only when the year policy says so;
 *                  one open appeal per (enrollment, round); AP-YYYY-nnnnnn through SerialNumberAllocator.
 *  review()        the branch records, per subject, the three comparisons (inside paper vs outside paper, system vs paper, system
 *                  vs the teacher's sheet) and an outcome CONFIRMED | CORRECTION.            FILED -> UNDER_REVIEW
 *  submitReport()  the detailed report (content-validated, private vault) goes to the centre. UNDER_REVIEW -> ESCALATED
 *  decide()        the central decision. CORRECTION never edits a mark: each corrected subject opens a 004 unlock request with
 *                  origin APPEAL (UnlockRequestService::createFromAppeal).                   ESCALATED -> DECIDED
 *  onUnlockCycleCompleted()  when 004 finishes the cycle (cell saved, sheet re-approved) the single enrollment is recomputed under
 *                  the SAME rule-set version, kept approved, audited and announced with ResultsChanged.
 * Every write is one transaction with its audit entry; a failing audit rolls the action back.
 */
class AppealService
{
    /** Rounds whose results can be appealed (spec US4; decision M-17 added SPECIAL and SUPPLEMENTARY). */
    public const APPEALABLE_ROUNDS = [EnrollmentResult::ROUND_FIRST, EnrollmentResult::ROUND_SECOND, EnrollmentResult::ROUND_SPECIAL, EnrollmentResult::ROUND_SUPPLEMENTARY];

    private const ROUND_INDEX = [
        EnrollmentResult::ROUND_FIRST => 1, EnrollmentResult::ROUND_SECOND => 2,
        EnrollmentResult::ROUND_SPECIAL => 3, EnrollmentResult::ROUND_SUPPLEMENTARY => 4,
    ];

    public function __construct(
        private readonly AuditLedger $audit,
        private readonly ResultGate $gate,
        private readonly RuleSetResolver $rules,
        private readonly SerialNumberAllocator $allocator,
        private readonly UnlockRequestService $unlocks,
        private readonly ResultComputationService $computation,
        private readonly SecureFileVaultService $vault,
    ) {}

    // ------------------------------------------------------------------ filing

    /**
     * @param  int[]  $subjectIds
     *
     * @throws ResultsException deadline_passed | gate_denied | limit_exceeded | not_failed_subject | appeal_exists | year_closed | validation
     */
    public function file(User $actor, StudentEnrollment $enrollment, string $round, array $subjectIds, string $reason): Appeal
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw $this->invalid('reason', 'أسباب الطعن مطلوبة (5 أحرف على الأقل).');
        }
        if (! in_array($round, self::APPEALABLE_ROUNDS, true)) {
            throw $this->invalid('round', 'الطعن متاح لنتائج الأدوار الأول والثاني والخاص والتكميلي فقط.');
        }
        $subjectIds = array_values(array_unique(array_map('intval', $subjectIds)));
        if ($subjectIds === []) {
            throw $this->invalid('subject_ids', 'اختر مقرراً واحداً على الأقل.');
        }
        $branchId = (int) $enrollment->branch_id;
        $yearId = (int) $enrollment->academic_year_id;
        $this->assertYearOpen($yearId);
        $this->gate->assert($branchId, $yearId, $round, ResultGate::APPEAL_FILING);

        $release = $this->gate->release($branchId, $yearId, $round) ?? throw new ResultsException('لا توجد نتائج معلنة لهذا الدور.', 'gate_denied');
        $max = $release->appeal_max_subjects_snapshot;
        if ($max !== null && count($subjectIds) > (int) $max) {
            throw new ResultsException("الحد الأعلى للمقررات في الطعن الواحد {$max}.", 'limit_exceeded', 422, ['max_subjects' => (int) $max, 'requested' => count($subjectIds)]);
        }

        $results = SubjectResult::withoutGlobalScopes()->where('enrollment_id', $enrollment->id)->where('round', $round)->whereIn('subject_id', $subjectIds)->pluck('outcome', 'subject_id');
        $unknown = array_values(array_diff($subjectIds, $results->keys()->map(fn ($i) => (int) $i)->all()));
        if ($unknown !== []) {
            throw new ResultsException('مقرر لا توجد له نتيجة في هذا الدور.', 'not_failed_subject', 422, ['subject_ids' => $unknown]);
        }
        if ($this->failedOnly($release)) {
            $passed = array_values(array_filter($subjectIds, fn ($id) => $results[$id] !== SubjectResult::OUTCOME_FAIL));
            if ($passed !== []) {
                throw new ResultsException('لا يُقبل الطعن إلا في المقررات التي رسب فيها الطالب.', 'not_failed_subject', 422, ['subject_ids' => $passed]);
            }
        }
        if ($this->hasOpen((int) $enrollment->id, $round)) {
            throw $this->duplicate();
        }

        try {
            $appeal = BusyRetry::run(fn () => $this->allocator->issue('appeals', 'appeal_number', 'AP-' . now()->format('Y') . '-', 6, function (string $number) use ($actor, $enrollment, $release, $round, $subjectIds, $reason, $branchId, $yearId): Appeal {
                $appeal = Appeal::withoutGlobalScopes()->create([
                    'appeal_number' => $number, 'branch_id' => $branchId, 'enrollment_id' => $enrollment->id, 'release_id' => $release->id,
                    'round' => $round, 'filed_by' => $actor->id, 'filed_at' => now(), 'deadline_at' => $release->appeal_deadline_at,
                    'status' => Appeal::STATUS_FILED, 'filing_reason' => $reason,
                    'open_key' => (int) $enrollment->id * 10 + self::ROUND_INDEX[$round],
                ]);
                foreach ($subjectIds as $subjectId) {
                    AppealSubject::create(['appeal_id' => $appeal->id, 'subject_id' => $subjectId, 'review_outcome' => AppealSubject::REVIEW_PENDING]);
                }
                $this->audit->record(new AuditRecord(
                    eventType: 'APPEAL_FILED', entityType: 'appeal', entityId: $appeal->id,
                    new: ['status' => Appeal::STATUS_FILED, 'subject_ids' => $subjectIds], reason: $reason, requestNo: $number,
                    actorId: $actor->id, branchId: $branchId,
                    description: "تقديم الطعن {$number} على نتيجة القيد {$enrollment->id} في الدور {$round}",
                    payload: ['enrollment_id' => (int) $enrollment->id, 'round' => $round, 'academic_year_id' => $yearId, 'release_id' => (int) $release->id],
                ));

                return $appeal;
            }));
        } catch (RuntimeException $e) {
            // five unique-key collisions in a row: a concurrent filing took the open slot, otherwise it is a busy system
            if ($e->getPrevious() instanceof UniqueConstraintViolationException && $this->hasOpen((int) $enrollment->id, $round)) {
                throw $this->duplicate();
            }
            throw $e;
        }

        return $appeal->fresh();
    }

    /**
     * The subjects an appeal can name for this enrollment and round, with the limits that will be applied.
     *
     * @return array{subjects: list<array{id: int, outcome: string}>, max_subjects: ?int, deadline_at: ?string, failed_only: bool, open_appeal_id: ?int}
     */
    public function eligible(StudentEnrollment $enrollment, string $round): array
    {
        $release = $this->gate->release((int) $enrollment->branch_id, (int) $enrollment->academic_year_id, $round);
        $failedOnly = $release !== null && $this->failedOnly($release);
        $rows = SubjectResult::withoutGlobalScopes()->where('enrollment_id', $enrollment->id)->where('round', $round)
            ->when($failedOnly, fn ($q) => $q->where('outcome', SubjectResult::OUTCOME_FAIL))->orderBy('subject_id')->get(['subject_id', 'outcome']);
        $open = Appeal::withoutGlobalScopes()->where('enrollment_id', $enrollment->id)->where('round', $round)->where('status', '!=', Appeal::STATUS_DECIDED)->value('id');

        return [
            'subjects' => $rows->map(fn ($r) => ['id' => (int) $r->subject_id, 'outcome' => $r->outcome])->all(),
            'max_subjects' => $release?->appeal_max_subjects_snapshot === null ? null : (int) $release->appeal_max_subjects_snapshot,
            'deadline_at' => $release?->appeal_deadline_at?->toIso8601String(),
            'failed_only' => $failedOnly,
            'open_appeal_id' => $open === null ? null : (int) $open,
        ];
    }

    // ------------------------------------------------------------------ branch review

    /**
     * @param  list<array<string, mixed>>  $rows  subject_id, inside_paper_value, outside_paper_value, teacher_sheet_value, review_outcome, mark_id?, corrected_value?
     */
    public function review(User $actor, Appeal $appeal, array $rows, string $notes): Appeal
    {
        $notes = trim($notes);
        if (mb_strlen($notes) < 5) {
            throw $this->invalid('notes', 'ملاحظات المراجعة مطلوبة (5 أحرف على الأقل).');
        }
        $this->assertYearOpen($this->yearOf($appeal));

        return BusyRetry::run(fn () => DB::transaction(function () use ($actor, $appeal, $rows, $notes): Appeal {
            $row = Appeal::withoutGlobalScopes()->findOrFail($appeal->id);
            if (! in_array($row->status, [Appeal::STATUS_FILED, Appeal::STATUS_UNDER_REVIEW], true)) {
                throw ResultsException::stateConflict('لا تُعدَّل مراجعة طعن أُحيل إلى الإدارة العامة أو تم البت فيه.');
            }
            $subjects = AppealSubject::where('appeal_id', $row->id)->get()->keyBy('subject_id');
            $changes = [];
            foreach ($rows as $input) {
                $subjectId = (int) ($input['subject_id'] ?? 0);
                $subject = $subjects[$subjectId] ?? throw $this->invalid('subjects', 'مقرر ليس ضمن هذا الطعن.');
                $outcome = (string) ($input['review_outcome'] ?? '');
                if (! in_array($outcome, [AppealSubject::REVIEW_CONFIRMED, AppealSubject::REVIEW_CORRECTION], true)) {
                    throw $this->invalid('subjects', 'نتيجة المراجعة تكون: الدرجة صحيحة أو تصحيح الدرجة.');
                }
                $mark = isset($input['mark_id']) && $input['mark_id'] !== '' ? $this->markOf($row, $subjectId, (int) $input['mark_id']) : null;
                $corrected = null;
                if ($outcome === AppealSubject::REVIEW_CORRECTION) {
                    if ($mark === null) {
                        throw $this->invalid('subjects', 'حدّد الخانة المراد تصحيحها.');
                    }
                    if (! isset($input['corrected_value']) || ! is_numeric($input['corrected_value']) || (float) $input['corrected_value'] < 0) {
                        throw $this->invalid('subjects', 'أدخل الدرجة الصحيحة المراد اعتمادها.');
                    }
                    if (fmod((float) $input['corrected_value'], 1.0) !== 0.0) {
                        throw $this->invalid('subjects', MarkInputValidator::WHOLE_MESSAGE);
                    }
                    $corrected = number_format((float) $input['corrected_value'], 2, '.', '');
                }
                $old = ['review_outcome' => $subject->review_outcome, 'corrected_value' => $subject->corrected_value];
                $subject->forceFill([
                    'recorded_mark_snapshot' => $mark?->raw_value,
                    'inside_paper_value' => $this->decimal($input['inside_paper_value'] ?? null),
                    'outside_paper_value' => $this->decimal($input['outside_paper_value'] ?? null),
                    'teacher_sheet_value' => $this->decimal($input['teacher_sheet_value'] ?? null),
                    'review_outcome' => $outcome, 'corrected_value' => $corrected, 'mark_id' => $mark?->id,
                ])->save();
                $changes[$subjectId] = ['old' => $old, 'new' => ['review_outcome' => $outcome, 'corrected_value' => $corrected]];
            }

            $old = ['status' => $row->status];
            $row->forceFill(['status' => Appeal::STATUS_UNDER_REVIEW])->save();
            $this->audit->record(new AuditRecord(
                eventType: 'APPEAL_REVIEWED', entityType: 'appeal', entityId: $row->id,
                old: $old + ['subjects' => array_map(fn ($c) => $c['old'], $changes)], new: ['status' => Appeal::STATUS_UNDER_REVIEW, 'subjects' => array_map(fn ($c) => $c['new'], $changes)],
                reason: $notes, requestNo: $row->appeal_number, actorId: $actor->id, branchId: (int) $row->branch_id,
                description: "مراجعة الطعن {$row->appeal_number} في الفرع",
                payload: ['subject_ids' => array_keys($changes)],
            ));

            return $row->fresh();
        }));
    }

    public function submitReport(User $actor, Appeal $appeal, UploadedFile $file, string $report): Appeal
    {
        $report = trim($report);
        if (mb_strlen($report) < 5) {
            throw $this->invalid('branch_report', 'نص تقرير الفرع مطلوب (5 أحرف على الأقل).');
        }
        $this->assertYearOpen($this->yearOf($appeal));
        $this->assertStatus($appeal, Appeal::STATUS_UNDER_REVIEW, 'لا يُرفع التقرير قبل مراجعة المقررات، ولا بعد إحالة الطعن.');
        if (AppealSubject::where('appeal_id', $appeal->id)->where('review_outcome', AppealSubject::REVIEW_PENDING)->exists()) {
            throw new ResultsException('أكمل مراجعة جميع المقررات قبل رفع التقرير.', 'review_incomplete');
        }

        $stored = $this->vault->storeSecure($file, 'appeals', (int) $appeal->branch_id);
        if (! ($stored['success'] ?? false)) {
            throw new ResultsException((string) ($stored['error'] ?? 'تعذر حفظ ملف التقرير.'), 'file_rejected', 422, ['report' => [(string) ($stored['error'] ?? 'تعذر حفظ ملف التقرير.')]]);
        }

        try {
            return BusyRetry::run(fn () => DB::transaction(function () use ($actor, $appeal, $file, $report, $stored): Appeal {
                $row = Appeal::withoutGlobalScopes()->findOrFail($appeal->id);
                if ($row->status !== Appeal::STATUS_UNDER_REVIEW) {
                    throw ResultsException::stateConflict('لا يُرفع التقرير قبل مراجعة المقررات، ولا بعد إحالة الطعن.');
                }
                $row->forceFill([
                    'status' => Appeal::STATUS_ESCALATED, 'branch_report' => $report,
                    'report_file_path' => $stored['path'], 'report_file_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'report_file_mime' => $stored['mime'], 'report_file_hash' => $stored['hash'],
                ])->save();
                $this->audit->record(new AuditRecord(
                    eventType: 'APPEAL_REVIEWED', entityType: 'appeal', entityId: $row->id,
                    old: ['status' => Appeal::STATUS_UNDER_REVIEW], new: ['status' => Appeal::STATUS_ESCALATED, 'report_hash' => $stored['hash']],
                    reason: 'رفع تقرير الفرع وإحالة الطعن إلى الإدارة العامة', requestNo: $row->appeal_number, actorId: $actor->id, branchId: (int) $row->branch_id,
                    description: "إحالة الطعن {$row->appeal_number} إلى الإدارة العامة مع تقرير الفرع",
                ));

                return $row->fresh();
            }));
        } catch (Throwable $e) {
            $this->vault->discard([$stored['path']]); // no orphan file when the transaction failed
            throw $e;
        }
    }

    // ------------------------------------------------------------------ central decision

    /**
     * @param  string  $decision  CONFIRMED | CORRECTION
     *
     * @throws ResultsException no_correction | unlock_refused | state_conflict
     */
    public function decide(User $actor, Appeal $appeal, string $decision, string $notes): Appeal
    {
        $notes = trim($notes);
        if (! in_array($decision, [AppealSubject::REVIEW_CONFIRMED, AppealSubject::REVIEW_CORRECTION], true)) {
            throw $this->invalid('decision', 'القرار يكون: تثبيت النتيجة أو تصحيح الدرجات.');
        }
        if (mb_strlen($notes) < 5) {
            throw $this->invalid('notes', 'مبررات القرار مطلوبة (5 أحرف على الأقل).');
        }
        $this->assertYearOpen($this->yearOf($appeal));

        return BusyRetry::run(fn () => DB::transaction(function () use ($actor, $appeal, $decision, $notes): Appeal {
            $row = Appeal::withoutGlobalScopes()->findOrFail($appeal->id);
            if ($row->status !== Appeal::STATUS_ESCALATED) {
                throw ResultsException::stateConflict('لا يُبتّ في الطعن قبل إحالته من الفرع، ولا يُبتّ فيه مرتين.');
            }
            $subjects = AppealSubject::where('appeal_id', $row->id)->orderBy('id')->get();
            $unlockIds = [];

            if ($decision === AppealSubject::REVIEW_CORRECTION) {
                $toCorrect = $subjects->where('review_outcome', AppealSubject::REVIEW_CORRECTION);
                if ($toCorrect->isEmpty()) {
                    throw new ResultsException('لا يوجد مقرر موصى بتصحيحه في مراجعة الفرع؛ ثبّت النتيجة أو أعد الطعن إلى المراجعة.', 'no_correction');
                }
                foreach ($toCorrect as $subject) {
                    try {
                        $unlock = $this->unlocks->createFromAppeal(
                            (int) $row->id, (int) $subject->mark_id, $subject->corrected_value,
                            "الطعن {$row->appeal_number}: {$notes}", $actor,
                        );
                    } catch (InvalidMarkInput $e) {
                        throw new ResultsException($e->getMessage(), 'unlock_refused', 422, ['subject_id' => (int) $subject->subject_id]);
                    }
                    $subject->forceFill(['unlock_request_id' => $unlock->id])->save();
                    $unlockIds[(int) $subject->subject_id] = (string) $unlock->request_number;
                }
                $subjects->where('review_outcome', '!=', AppealSubject::REVIEW_CORRECTION)->each(fn (AppealSubject $s) => $s->forceFill(['review_outcome' => AppealSubject::REVIEW_CONFIRMED])->save());
            } else {
                $subjects->each(fn (AppealSubject $s) => $s->forceFill(['review_outcome' => AppealSubject::REVIEW_CONFIRMED, 'corrected_value' => null, 'mark_id' => $s->mark_id])->save());
            }

            $row->forceFill([
                'status' => Appeal::STATUS_DECIDED, 'open_key' => null, 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_notes' => $notes,
            ])->save();
            $this->audit->record(new AuditRecord(
                eventType: 'APPEAL_DECIDED', entityType: 'appeal', entityId: $row->id,
                old: ['status' => Appeal::STATUS_ESCALATED], new: ['status' => Appeal::STATUS_DECIDED, 'decision' => $decision, 'unlock_requests' => $unlockIds],
                reason: $notes, requestNo: $row->appeal_number, approverId: $actor->id, actorId: $actor->id, branchId: (int) $row->branch_id,
                description: "البت في الطعن {$row->appeal_number}: " . AppealLabels::decision($decision),
                payload: ['decision' => $decision],
            ));

            return $row->fresh();
        }));
    }

    // ------------------------------------------------------------------ unlock cycle completed

    /**
     * 004 finished a cell's cycle. Appeal corrections (and any other re-approved cell whose stored result went STALE) are
     * recomputed for that single enrollment under the version the stored row is already bound to; the result stays approved
     * when its release was centrally approved, because the correction itself was decided centrally.
     */
    public function onUnlockCycleCompleted(UnlockCycleCompleted $event): void
    {
        $subject = AppealSubject::where('unlock_request_id', $event->unlockRequestId)->first();
        $sheet = MarkSheet::withoutGlobalScopes()->whereKey(Mark::withoutGlobalScopes()->whereKey($event->markId)->value('mark_sheet_id'))->first();
        $enrollment = StudentEnrollment::withoutGlobalScopes()->find($event->enrollmentId);
        if ($sheet === null || $enrollment === null || ! ResultComputationService::supports((string) $sheet->round)) {
            return;
        }
        $round = (string) $sheet->round;
        $appeal = $subject === null ? null : Appeal::withoutGlobalScopes()->find($subject->appeal_id);

        $stored = EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $enrollment->id)->where('round', $round)->first();
        if ($stored === null || ($appeal === null && $stored->state !== EnrollmentResult::STATE_STALE)) {
            return; // nothing was computed for this round, or a plain unlock did not move the stored result
        }

        try {
            $changed = BusyRetry::run(fn () => DB::transaction(fn () => $this->recomputeOne($enrollment, $round, $appeal, $event)));
        } catch (Throwable $e) {
            // the marks are already re-approved; the result stays flagged STALE (visible, recomputable) instead of failing the approval
            Log::error('appeal recompute failed', ['unlock_request_id' => $event->unlockRequestId, 'enrollment_id' => $enrollment->id, 'error' => $e->getMessage()]);

            return;
        }

        if ($changed) {
            $cause = $appeal === null ? ResultsChanged::CAUSE_UNLOCK : ResultsChanged::CAUSE_APPEAL;
            DB::afterCommit(fn () => event(new ResultsChanged(
                (int) $enrollment->academic_year_id, (int) $enrollment->branch_id, $enrollment->study_year_id === null ? null : (int) $enrollment->study_year_id,
                $round, [(int) $enrollment->id], $cause,
            )));
        }
    }

    private function recomputeOne(StudentEnrollment $enrollment, string $round, ?Appeal $appeal, UnlockCycleCompleted $event): bool
    {
        if (! $this->recomputeRound($enrollment, $round, $appeal, $event)) {
            return false; // other cells of the enrollment are still open: it stays STALE until they are approved
        }
        // a first-round correction also made the FINAL row stale; only a later round rewrites it, so recompute the rounds the student sat,
        // unless the corrected first round no longer sends the student on: then those referrals are cancelled
        if ($round === EnrollmentResult::ROUND_FIRST && $this->dropLaterRounds($enrollment, $appeal) === 0) {
            $later = EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $enrollment->id)
                ->whereNotIn('round', [EnrollmentResult::ROUND_FIRST, EnrollmentResult::ROUND_FINAL])->pluck('round');
            foreach ($later as $laterRound) {
                if (ResultComputationService::supports((string) $laterRound)) {
                    $this->recomputeRound($enrollment, (string) $laterRound, $appeal, $event);
                }
            }
        }

        if ($appeal !== null) {
            $this->audit->record(new AuditRecord(
                eventType: 'APPEAL_REVIEWED', entityType: 'appeal', entityId: $appeal->id,
                new: ['unlock_request_id' => $event->unlockRequestId, 'recomputed' => true],
                reason: 'اكتمال دورة تصحيح الدرجة المطعون فيها', requestNo: $appeal->appeal_number, branchId: (int) $appeal->branch_id,
                description: "اكتمال تصحيح الطعن {$appeal->appeal_number} وإعادة احتساب نتيجة القيد {$enrollment->id} (إعادة احتساب)",
                payload: ['enrollment_id' => (int) $enrollment->id, 'round' => $round],
            ));
        }

        return true;
    }

    /**
     * The corrected first-round result no longer leads to a later round (owner decision 2026-12-22): the student's later-round
     * referrals are cancelled (never deleted) and the FINAL row, which the rollover reads first, is recomputed from the first round.
     * Result rows are never deleted: the later-round result stays as the record of what the student sat, and its marks stay.
     *
     * @return int referrals cancelled + FINAL rows rewritten (0 = nothing to do)
     */
    public function dropLaterRounds(StudentEnrollment $enrollment, ?Appeal $appeal = null): int
    {
        $first = EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $enrollment->id)->where('round', EnrollmentResult::ROUND_FIRST)->first();
        if ($first === null || $first->state === EnrollmentResult::STATE_STALE
            || in_array($first->outcome, [EnrollmentResult::OUTCOME_SECOND_ROUND, EnrollmentResult::OUTCOME_SPECIAL_EXAM], true)) {
            return 0;
        }

        return DB::transaction(function () use ($enrollment, $appeal, $first): int {
            $why = $appeal === null ? 'تصحيح درجة في الدور الأول' : "تصحيح الطعن {$appeal->appeal_number}";
            $audits = [];
            $assignments = RoundAssignment::withoutGlobalScopes()->where('enrollment_id', $enrollment->id)
                ->where('status', '!=', RoundAssignment::STATUS_CANCELLED)->get();
            foreach ($assignments as $row) {
                $old = ['status' => $row->status, 'reason' => $row->reason];
                $row->forceFill(['status' => RoundAssignment::STATUS_CANCELLED, 'cancelled_reason' => "لم يعد الطالب محالاً إلى هذا الدور بعد {$why}."])->save();
                $audits[] = new AuditRecord(
                    eventType: 'ROUND_ASSIGNMENT_CANCELLED', entityType: 'round_assignment', entityId: $row->id,
                    old: $old, new: ['status' => RoundAssignment::STATUS_CANCELLED], reason: $why, requestNo: $appeal?->appeal_number,
                    branchId: (int) $enrollment->branch_id, description: "إلغاء إحالة القيد {$enrollment->id} إلى الدور {$row->round} بعد {$why}",
                    payload: ['enrollment_id' => (int) $enrollment->id, 'round' => $row->round, 'academic_year_id' => (int) $row->academic_year_id],
                );
            }
            if ($audits !== []) {
                $this->audit->recordMany($audits, allowSystemActor: Auth::guest());
            }
            $final = $this->computation->finalFromFirst((int) $enrollment->id, keepApproval: $first->state === EnrollmentResult::STATE_APPROVED);

            return count($audits) + ($final ? 1 : 0);
        });
    }

    /** One round of one enrollment; keeps it (and, for a later round, its FINAL row) approved when that round's release is centrally approved. */
    private function recomputeRound(StudentEnrollment $enrollment, string $round, ?Appeal $appeal, UnlockCycleCompleted $event): bool
    {
        $report = $this->computation->computeMany([(int) $enrollment->id], $round); // snapshot null: the stored row keeps its rule-set version
        if (! isset($report->computed[(int) $enrollment->id])) {
            return false;
        }

        $approved = $this->gate->stateOf((int) $enrollment->branch_id, (int) $enrollment->academic_year_id, $round);
        $keep = array_search($approved, ResultRelease::STATES, true) >= array_search(ResultRelease::STATE_CENTRAL_APPROVED, ResultRelease::STATES, true);
        $rounds = array_unique([$round, EnrollmentResult::ROUND_FINAL]);
        if ($round === EnrollmentResult::ROUND_FIRST) {
            $rounds = [$round];
        }
        if ($keep) {
            $now = now();
            $rows = EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $enrollment->id)->whereIn('round', $rounds)->where('state', EnrollmentResult::STATE_COMPUTED)->get();
            foreach ($rows as $result) {
                $result->forceFill(['state' => EnrollmentResult::STATE_APPROVED, 'updated_at' => $now])->save();
                $this->audit->record(new AuditRecord(
                    eventType: 'RESULT_RECOMPUTED', entityType: 'enrollment_result', entityId: $result->id,
                    old: ['state' => EnrollmentResult::STATE_COMPUTED], new: ['state' => EnrollmentResult::STATE_APPROVED],
                    reason: $appeal === null ? 'إعادة احتساب بعد إعادة اعتماد خانة مفتوحة' : "إعادة احتساب بعد تصحيح الطعن {$appeal->appeal_number}",
                    requestNo: $appeal?->appeal_number, actorId: null, branchId: (int) $enrollment->branch_id,
                    description: 'بقاء النتيجة المعتمدة معتمدة بعد التصحيح المقرر مركزياً',
                    payload: ['enrollment_id' => (int) $enrollment->id, 'round' => $result->round, 'unlock_request_id' => $event->unlockRequestId],
                ));
            }
            SubjectResult::withoutGlobalScopes()->where('enrollment_id', $enrollment->id)->whereIn('round', $rounds)->where('state', SubjectResult::STATE_COMPUTED)
                ->update(['state' => SubjectResult::STATE_APPROVED, 'updated_at' => $now]);
        }

        return true;
    }

    /**
     * Central (re-)approval of a sheet. On a sheet whose period needs central approval, the re-approval that ends an unlock cycle
     * leaves it branch-approved, so onUnlockCycleCompleted found the cell not final and left the result STALE. Finish those cycles
     * now. Idempotent: only enrollments whose result for the sheet's round (or its FINAL row) is still STALE are touched.
     *
     * @return int enrollments no longer stale afterwards
     */
    public function onSheetCentralApproved(int $sheetId): int
    {
        $sheet = MarkSheet::withoutGlobalScopes()->find($sheetId);
        if ($sheet === null || ! ResultComputationService::supports((string) $sheet->round)) {
            return 0;
        }
        $stale = fn (int $enrollmentId): bool => EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $enrollmentId)
            ->whereIn('round', [(string) $sheet->round, EnrollmentResult::ROUND_FINAL])->where('state', EnrollmentResult::STATE_STALE)->exists();
        $done = 0;
        $cycles = UnlockRequest::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->where('status', UnlockRequest::CONSUMED)
            ->orderByDesc('id')->get()->unique('enrollment_id'); // the latest cycle of each student decides the appeal it belongs to
        foreach ($cycles as $unlock) {
            if ($stale((int) $unlock->enrollment_id)) {
                $this->onUnlockCycleCompleted(new UnlockCycleCompleted((int) $unlock->id, (int) $unlock->mark_id, (int) $unlock->enrollment_id));
                $done += $stale((int) $unlock->enrollment_id) ? 0 : 1;
            }
        }

        return $done;
    }

    // ------------------------------------------------------------------ helpers

    /** True while a correction decided on this appeal still waits for its unlock cycle to finish. */
    public static function correctionPending(Appeal $appeal): bool
    {
        return Appeal::withoutGlobalScopes()->whereKey($appeal->id)->where(fn ($q) => self::wherePendingCorrection($q))->exists();
    }

    /**
     * Constrains an appeals query to those whose CORRECTION unlock cycle has not finished (an appeal subject points at an unlock request
     * that is still PENDING or APPROVED). The single definition used by correctionPending() and by the rollover planner.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Appeal>  $query
     */
    public static function wherePendingCorrection($query): void
    {
        $query->whereExists(fn ($sub) => $sub->selectRaw('1')->from('appeal_subjects')
            ->join('unlock_requests', 'unlock_requests.id', '=', 'appeal_subjects.unlock_request_id')
            ->whereColumn('appeal_subjects.appeal_id', 'appeals.id')
            ->whereIn('unlock_requests.status', [UnlockRequest::PENDING, UnlockRequest::APPROVED]));
    }

    /**
     * Enrollment ids (of the given ones) that an appeal holds: not yet decided, or decided with its correction still pending.
     *
     * @param  array<int, int>  $enrollmentIds
     * @return array<int, int>
     */
    public static function enrollmentIdsHeldByAppeals(array $enrollmentIds): array
    {
        return Appeal::withoutGlobalScopes()->whereIn('enrollment_id', $enrollmentIds)
            ->where(fn ($q) => $q->where('status', '!=', Appeal::STATUS_DECIDED)->orWhere(fn ($w) => self::wherePendingCorrection($w)))
            ->pluck('enrollment_id')->map(fn ($i) => (int) $i)->unique()->values()->all();
    }

    /** failed_only of the policy the release was approved under (its frozen version); true when the policy says nothing. */
    private function failedOnly(ResultRelease $release): bool
    {
        try {
            $version = $release->rule_set_version_id !== null
                ? RuleSetVersion::query()->find($release->rule_set_version_id)
                : $this->rules->effectiveVersion((int) $release->academic_year_id);
            $value = $version === null ? null : ($this->rules->snapshotOf($version)->policy->appeals['failed_only'] ?? null);
        } catch (Throwable) {
            $value = null;
        }

        return $value === null ? true : (bool) $value;
    }

    private function markOf(Appeal $appeal, int $subjectId, int $markId): Mark
    {
        $mark = Mark::withoutGlobalScopes()->find($markId);
        $sheet = $mark === null ? null : MarkSheet::withoutGlobalScopes()->find($mark->mark_sheet_id);
        if ($mark === null || $sheet === null || (int) $mark->enrollment_id !== (int) $appeal->enrollment_id || (int) $sheet->subject_id !== $subjectId
            || (string) $sheet->round !== $appeal->round || $mark->roster_state !== Mark::ROSTER_ACTIVE) {
            throw $this->invalid('subjects', 'الخانة المحددة لا تخص هذا الطالب في هذا المقرر والدور.');
        }

        return $mark;
    }

    private function decimal(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_numeric($value) || (float) $value < 0) {
            throw $this->invalid('subjects', 'القيم المدخلة في المقارنة يجب أن تكون أرقاماً غير سالبة.');
        }

        return number_format((float) $value, 2, '.', '');
    }

    private function hasOpen(int $enrollmentId, string $round): bool
    {
        return Appeal::withoutGlobalScopes()->where('enrollment_id', $enrollmentId)->where('round', $round)->where('status', '!=', Appeal::STATUS_DECIDED)->exists();
    }

    private function duplicate(): ResultsException
    {
        return new ResultsException('يوجد طعن مفتوح لهذا الطالب في هذا الدور؛ لا يُقدَّم طعن ثانٍ قبل البت فيه.', 'appeal_exists');
    }

    private function assertStatus(Appeal $appeal, string $status, string $message): void
    {
        if (Appeal::withoutGlobalScopes()->whereKey($appeal->id)->value('status') !== $status) {
            throw ResultsException::stateConflict($message);
        }
    }

    private function yearOf(Appeal $appeal): int
    {
        return (int) StudentEnrollment::withoutGlobalScopes()->whereKey($appeal->enrollment_id)->value('academic_year_id');
    }

    private function assertYearOpen(int $yearId): void
    {
        if (AcademicYear::withoutGlobalScopes()->whereKey($yearId)->value('lifecycle') === AcademicYear::LIFECYCLE_CLOSED) {
            throw ResultsException::yearClosed();
        }
    }

    private function invalid(string $field, string $message): ResultsException
    {
        return new ResultsException($message, 'validation', 422, [$field => [$message]]);
    }
}
