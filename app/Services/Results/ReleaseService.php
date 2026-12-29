<?php

namespace App\Services\Results;

use App\Events\BranchResultsFinalized;
use App\Events\CentralResultsApproved;
use App\Events\ReleaseAnnounced;
use App\Exceptions\Results\ResultsException;
use App\Models\AcademicYear;
use App\Models\AdministrativeRequest;
use App\Models\Marks\MarkSheet;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRelease;
use App\Models\Results\RoundAssignment;
use App\Models\Results\SubjectResult;
use App\Models\RuleSetVersion;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\Academic\NoEffectiveRuleSet;
use App\Services\Academic\RuleSetResolver;
use App\Services\AdministrativeRequestService;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Support\Database\BusyRetry;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Release states of one (branch, year, round): NONE -> BRANCH_READY -> CENTRAL_APPROVED -> ANNOUNCED, forward only, one
 * IMMEDIATE-style transaction per transition with its audit entry written inside it.
 *
 *  request()      the branch says its results are final: every required sheet approved, every expected enrollment has a
 *                 current (not STALE) result. Fires BranchResultsFinalized; reports show the results as PRELIMINARY.
 *  approveCentral central approval: closes observations, issues the numbered RESULTS_APPROVAL decision (payload kind RELEASE),
 *                 dispatches 003's CentralResultsApproved INSIDE the transaction (its listener freezes the rule-set version;
 *                 a year without rules cannot be approved - the throw rolls everything back) and marks the results APPROVED.
 *  announce()     the branch manager announces; the appeal deadline and limits are computed from the policy of the frozen
 *                 version and stored on the release, so a later policy edit never moves them.
 */
class ReleaseService
{
    /** Mirror of ResultComputationService::COMPUTABLE_STATUSES (a test pins the two together). */
    public const COMPUTABLE_STATUSES = ['ENROLLED', 'PROMOTED', 'HELD_BACK', 'FAILED', 'GRADUATED'];

    private const SAMPLE = 50;

    public function __construct(
        private readonly AdministrativeRequestService $requests,
        private readonly AuditLedger $audit,
        private readonly RuleSetResolver $rules,
        private readonly AppealDeadlineCalculator $deadlines,
        private readonly WorkingCalendar $calendar,
    ) {}

    // ------------------------------------------------------------------ branch request

    public function request(User $actor, int $branchId, int $yearId, string $round): ResultRelease
    {
        $this->assertYearOpen($yearId);

        $levels = [];
        $release = BusyRetry::run(function () use ($actor, $branchId, $yearId, $round, &$levels): ResultRelease {
            return DB::transaction(function () use ($actor, $branchId, $yearId, $round, &$levels): ResultRelease {
            $release = ResultRelease::withoutGlobalScopes()->firstOrCreate(
                ['branch_id' => $branchId, 'academic_year_id' => $yearId, 'round' => $round],
                ['state' => ResultRelease::STATE_NONE],
            );
            if ($release->state !== ResultRelease::STATE_NONE) {
                throw ResultsException::stateConflict('تم إرسال نتائج هذا الدور مسبقاً؛ لا يُعاد الإرسال.');
            }
            $this->assertComplete($branchId, $yearId, $round);

            $levels = StudentEnrollment::withoutGlobalScopes()->importVisible()
                ->whereIn('id', EnrollmentResult::withoutGlobalScopes()->importVisible()->where('branch_id', $branchId)->where('academic_year_id', $yearId)->where('round', $round)->select('enrollment_id'))
                ->distinct()->orderBy('study_year_id')->pluck('study_year_id')->map(fn ($i) => (int) $i)->all();

            $release->forceFill(['state' => ResultRelease::STATE_BRANCH_READY, 'branch_ready_at' => now(), 'branch_ready_by' => $actor->id])->save();

            $this->audit->record(new AuditRecord(
                eventType: 'RELEASE_BRANCH_READY', entityType: 'result_release', entityId: $release->id,
                old: ['state' => ResultRelease::STATE_NONE], new: ['state' => ResultRelease::STATE_BRANCH_READY],
                reason: 'إرسال نتائج الفرع للاعتماد', actorId: $actor->id, branchId: $branchId,
                description: "إرسال نتائج {$round} للفرع للاعتماد المركزي",
                payload: ['academic_year_id' => $yearId, 'round' => $round, 'study_level_ids' => $levels],
            ));
            return $release;
            });
        });

        DB::afterCommit(fn () => event(new BranchResultsFinalized($yearId, $branchId, $round, (int) $release->id, $levels)));

        return $release->fresh();
    }

    // ------------------------------------------------------------------ central approval

    public function approveCentral(User $approver, ResultRelease $release, string $notes): ResultRelease
    {
        if (! $approver->hasGlobalAccessScope()) { // M-14: HQ-only
            throw new ResultsException('الاعتماد المركزي للنتائج من اختصاص الإدارة العامة.', 'forbidden', 403);
        }
        if (mb_strlen(trim($notes)) < 5) {
            throw new ResultsException('ملاحظات الاعتماد مطلوبة (5 أحرف على الأقل).', 'validation', 422, ['notes' => ['ملاحظات الاعتماد مطلوبة (5 أحرف على الأقل).']]);
        }
        $this->assertYearOpen((int) $release->academic_year_id);

        return BusyRetry::run(fn () => DB::transaction(function () use ($approver, $release, $notes): ResultRelease {
            $row = ResultRelease::withoutGlobalScopes()->findOrFail($release->id);
            if ($row->state !== ResultRelease::STATE_BRANCH_READY) {
                throw ResultsException::stateConflict('لا يُعتمد مركزياً إلا ما أرسله الفرع جاهزاً، ولا يُعتمد مرتين.');
            }
            $branchId = (int) $row->branch_id;
            $yearId = (int) $row->academic_year_id;
            $this->assertComplete($branchId, $yearId, $row->round);

            $version = $this->rules->effectiveVersion($yearId) ?? throw new ResultsException('لا يوجد إصدار قواعد منشور لهذا العام؛ لا يمكن اعتماد النتائج.', 'no_rule_set');
            $now = now();

            $decision = $this->requests->issueDirectDecision(AdministrativeRequest::TYPE_RESULTS_APPROVAL, null, AdministrativeRequestService::OUTCOME_APPROVED, $approver, $notes, [
                'subject_name' => 'اعتماد نتائج ' . AcademicYear::withoutGlobalScopes()->whereKey($yearId)->value('name') . ' - ' . $row->round,
                'branch_id' => $branchId,
                'justification' => $notes,
                'payload' => ['kind' => 'RELEASE', 'release_id' => $row->id, 'academic_year_id' => $yearId, 'branch_id' => $branchId, 'round' => $row->round],
                // unique on (source_type, source_id, request_type): a release reopened by a mark change needs its own key for the next decision
                'source_type' => 'result_release' . ($row->reopen_count > 0 ? '#' . ($row->reopen_count + 1) : ''), 'source_id' => $row->id,
            ]);

            $scope = EnrollmentResult::withoutGlobalScopes()->importVisible()->where('branch_id', $branchId)->where('academic_year_id', $yearId)->where('round', $row->round);
            $subjects = SubjectResult::withoutGlobalScopes()->where('round', $row->round)->whereIn('enrollment_id', (clone $scope)->select('enrollment_id'));
            $approved = (clone $scope)->where('state', EnrollmentResult::STATE_COMPUTED)->update(['state' => EnrollmentResult::STATE_APPROVED, 'updated_at' => $now]);
            $subjects->where('state', SubjectResult::STATE_COMPUTED)->update(['state' => SubjectResult::STATE_APPROVED, 'updated_at' => $now]);

            $row->forceFill([
                'state' => ResultRelease::STATE_CENTRAL_APPROVED,
                'observations_closed_at' => $now, 'observations_closed_by' => $approver->id,
                'central_approved_at' => $now, 'central_approved_by' => $approver->id,
                'administrative_decision_id' => $decision->id,
                'rule_set_version_id' => $version->id,
            ])->save();

            // fired once the results and the release read APPROVED, so the report aggregates the listener rebuilds come out approved.
            // 003 freezes the effective version here; a failure (no rules) still aborts the whole approval (same transaction)
            event(new CentralResultsApproved(
                $yearId, $decision->decision_number, $approver->id, DateTimeImmutable::createFromInterface($now),
                null, $branchId, $row->round, (int) $row->id,
            ));

            $this->audit->record(new AuditRecord(
                eventType: 'RELEASE_CENTRAL_APPROVED', entityType: 'result_release', entityId: $row->id,
                old: ['state' => ResultRelease::STATE_BRANCH_READY],
                new: ['state' => ResultRelease::STATE_CENTRAL_APPROVED, 'rule_set_version_id' => $version->id, 'decision_number' => $decision->decision_number],
                reason: $notes, requestNo: $decision->decision_number, approverId: $approver->id, actorId: $approver->id, branchId: $branchId,
                description: "اعتماد نتائج {$row->round} للفرع بالقرار {$decision->decision_number} ({$approved} نتيجة)",
                payload: ['academic_year_id' => $yearId, 'round' => $row->round, 'approved_results' => $approved],
            ));

            return $row->fresh();
        }));
    }

    // ------------------------------------------------------------------ announcement

    public function announce(User $actor, ResultRelease $release): ResultRelease
    {
        $this->assertYearOpen((int) $release->academic_year_id);

        $row = BusyRetry::run(fn () => DB::transaction(function () use ($actor, $release): ResultRelease {
            $row = ResultRelease::withoutGlobalScopes()->findOrFail($release->id);
            if ($row->state !== ResultRelease::STATE_CENTRAL_APPROVED) {
                throw ResultsException::stateConflict('لا تُعلن النتائج قبل الاعتماد المركزي، ولا تُعلن مرتين.');
            }
            $now = now();
            [$days, $maxSubjects, $deadline] = $this->appealWindow($row, $now);

            $row->forceFill([
                'state' => ResultRelease::STATE_ANNOUNCED, 'announced_at' => $now, 'announced_by' => $actor->id,
                'appeal_deadline_at' => $deadline, 'appeal_days_snapshot' => $days, 'appeal_max_subjects_snapshot' => $maxSubjects,
            ])->save();

            $this->audit->record(new AuditRecord(
                eventType: 'RELEASE_ANNOUNCED', entityType: 'result_release', entityId: $row->id,
                old: ['state' => ResultRelease::STATE_CENTRAL_APPROVED],
                new: ['state' => ResultRelease::STATE_ANNOUNCED, 'appeal_deadline_at' => $deadline->format('Y-m-d H:i:s'), 'appeal_days' => $days, 'appeal_max_subjects' => $maxSubjects],
                reason: 'إعلان النتائج وبدء مهلة الطعون', actorId: $actor->id, branchId: (int) $row->branch_id,
                description: "إعلان نتائج {$row->round}؛ آخر موعد للطعون " . $deadline->format('Y-m-d'),
                payload: ['academic_year_id' => (int) $row->academic_year_id, 'round' => $row->round],
            ));

            return $row;
        }));

        DB::afterCommit(fn () => event(new ReleaseAnnounced((int) $row->id, (int) $row->academic_year_id, (int) $row->branch_id, $row->round)));

        return $row->fresh();
    }

    /**
     * The appeal window of the policy the release was approved under (its frozen version), counted as the YEAR policy says.
     *
     * @return array{0: int, 1: ?int, 2: \Carbon\Carbon}
     */
    private function appealWindow(ResultRelease $release, \Carbon\CarbonInterface $now): array
    {
        try {
            $version = $release->rule_set_version_id !== null
                ? RuleSetVersion::query()->findOrFail($release->rule_set_version_id)
                : ($this->rules->effectiveVersion((int) $release->academic_year_id) ?? throw new NoEffectiveRuleSet((int) $release->academic_year_id));
            $appeals = $this->rules->snapshotOf($version)->policy->appeals;
        } catch (NoEffectiveRuleSet) {
            throw new ResultsException('لا يوجد إصدار قواعد منشور لهذا العام؛ لا يمكن حساب مهلة الطعون.', 'no_rule_set');
        }

        $days = $appeals['deadline_days'] ?? null;
        $mode = $appeals['day_counting'] ?? null;
        if ($days === null || $mode === null) {
            throw new ResultsException('سياسة الطعون في هذا العام غير مكتملة (عدد الأيام أو طريقة احتسابها)؛ أكملها من إعدادات العام قبل الإعلان.', 'appeals_policy_missing');
        }
        $max = $appeals['max_subjects'] ?? null;
        $deadline = $this->deadlines->compute(
            $now, (int) $days, (string) $mode, $this->calendar->weekendDays(),
            $mode === AppealDeadlineCalculator::WORKING_DAYS ? $this->calendar->holidays((int) $release->academic_year_id, $now->format('Y-m-d')) : [],
        );

        return [(int) $days, $max === null ? null : (int) $max, $deadline];
    }

    // ------------------------------------------------------------------ completeness

    /**
     * Everything the release stands on is final: no required sheet is still open, every expected enrollment has a current result.
     *
     * @throws ResultsException incomplete_results {unapproved_sheets, missing_enrollments, stale_enrollments}
     */
    private function assertComplete(int $branchId, int $yearId, string $round): void
    {
        $unapproved = MarkSheet::withoutGlobalScopes()->importVisible()->where('branch_id', $branchId)->where('academic_year_id', $yearId)->where('round', $round)->get()
            ->reject(fn (MarkSheet $s) => $s->isApproved())->count();

        $expected = $round === EnrollmentResult::ROUND_FIRST
            ? StudentEnrollment::withoutGlobalScopes()->importVisible()->where('branch_id', $branchId)->where('academic_year_id', $yearId)
                ->whereIn('annual_status', self::COMPUTABLE_STATUSES)->whereNull('voided_at')->pluck('id')->all()
            : RoundAssignment::withoutGlobalScopes()->where('branch_id', $branchId)->where('academic_year_id', $yearId)->where('round', $round)
                ->where('status', RoundAssignment::STATUS_CONFIRMED)->pluck('enrollment_id')->all();
        $results = EnrollmentResult::withoutGlobalScopes()->importVisible()->where('branch_id', $branchId)->where('academic_year_id', $yearId)->where('round', $round)
            ->get(['enrollment_id', 'state'])->keyBy('enrollment_id');

        $missing = array_values(array_filter($expected, fn ($id) => ! $results->has($id)));
        $stale = $results->where('state', EnrollmentResult::STATE_STALE)->keys()->all();

        if ($results->isEmpty() || $unapproved > 0 || $missing !== [] || $stale !== []) {
            throw new ResultsException(
                'لا يمكن إرسال النتائج للاعتماد: توجد كشوف غير معتمدة أو نتائج ناقصة أو تحتاج إلى إعادة احتساب.',
                'incomplete_results',
                422,
                [
                    'unapproved_sheets' => $unapproved,
                    'missing_enrollments' => array_slice(array_map('intval', $missing), 0, self::SAMPLE),
                    'stale_enrollments' => array_slice(array_map('intval', $stale), 0, self::SAMPLE),
                ],
            );
        }
    }

    private function assertYearOpen(int $yearId): void
    {
        if (AcademicYear::withoutGlobalScopes()->whereKey($yearId)->value('lifecycle') === AcademicYear::LIFECYCLE_CLOSED) {
            throw ResultsException::yearClosed();
        }
    }
}
