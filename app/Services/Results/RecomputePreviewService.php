<?php

namespace App\Services\Results;

use App\Events\ResultsChanged;
use App\Exceptions\Results\ResultsException;
use App\Models\AcademicYear;
use App\Models\AdministrativeRequest;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRecomputeRun;
use App\Models\Results\SubjectResult;
use App\Models\RuleSetVersion;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\Academic\RuleSetResolver;
use App\Services\AdministrativeRequestService;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Results\Dto\Incomplete;
use App\Support\Database\BusyRetry;
use Illuminate\Support\Facades\DB;

/**
 * Q-003b: a new rule-set version never changes stored results by itself. A central person asks for a recompute run; the run
 * PREVIEWS what would change (before / after counts, per branch, per enrollment) without writing results, a second permission
 * approves it through a numbered RESULTS_APPROVAL decision (payload kind RECOMPUTE), and only then is it APPLIED in chunks.
 * Nothing here is reachable from a scheduler or an event listener: every transition is a person's request (HTTP or the CLI
 * `results:recompute {run}`, which only applies an already approved run).
 */
class RecomputePreviewService
{
    public const TRIGGER_MANUAL = 'MANUAL';

    public const TRIGGER_RULE_VERSION_CHANGED = 'RULE_VERSION_CHANGED';

    private const PAGE = 200;

    public function __construct(
        private readonly ResultComputationService $computation,
        private readonly RuleSetResolver $rules,
        private readonly AdministrativeRequestService $requests,
        private readonly AuditLedger $audit,
    ) {}

    // ------------------------------------------------------------------ preview

    /**
     * @param  ?int  $toVersionId  the version to judge by; null = the year's effective version
     * @param  int[]|null  $branchIds  null = every branch
     */
    public function preview(User $requester, int $yearId, ?int $toVersionId = null, ?array $branchIds = null, ?string $trigger = null): ResultRecomputeRun
    {
        $this->assertYearOpen($yearId);
        $version = $toVersionId !== null ? RuleSetVersion::query()->find($toVersionId) : $this->rules->effectiveVersion($yearId);
        if ($version === null || (int) $version->ruleSet()->value('academic_year_id') !== $yearId || ! in_array($version->status, [RuleSetVersion::PUBLISHED, RuleSetVersion::FROZEN], true)) {
            throw new ResultsException('إصدار القواعد غير صالح لهذا العام (يجب أن يكون منشوراً أو مجمّداً وتابعاً للعام نفسه).', 'invalid_rule_version');
        }
        $snapshot = $this->rules->snapshotOf($version);

        $rows = EnrollmentResult::withoutGlobalScopes()->importVisible()
            ->where('academic_year_id', $yearId)->where('source', EnrollmentResult::SOURCE_COMPUTED)
            ->whereIn('round', ResultComputationService::SUPPORTED_ROUNDS)
            ->when($branchIds !== null, fn ($q) => $q->whereIn('branch_id', $branchIds));
        if ((clone $rows)->doesntExist()) {
            throw new ResultsException('لا توجد نتائج محتسبة لهذا العام تُعاد معاينتها.', 'no_results');
        }
        $fromVersions = (clone $rows)->whereNotNull('rule_set_version_id')->distinct()->pluck('rule_set_version_id')->all();

        $before = [];
        $after = [];
        $byBranch = [];
        $changes = [];
        $incomplete = [];
        $examined = 0;

        $rows->orderBy('id')->chunkById(self::PAGE, function ($page) use ($snapshot, &$before, &$after, &$byBranch, &$changes, &$incomplete, &$examined): void {
            $enrollments = StudentEnrollment::withoutGlobalScopes()->whereIn('id', $page->pluck('enrollment_id'))->get()->keyBy('id');
            $subjects = SubjectResult::withoutGlobalScopes()->whereIn('enrollment_id', $page->pluck('enrollment_id'))->get()->groupBy('enrollment_id');
            foreach ($page as $old) {
                $examined++;
                $evaluation = $this->computation->evaluate($enrollments[$old->enrollment_id], $old->round, $snapshot);
                $branch = (int) $old->branch_id;
                $byBranch[$branch] ??= ['examined' => 0, 'changed' => 0, 'before' => [], 'after' => []];
                $byBranch[$branch]['examined']++;
                $before[$old->outcome] = ($before[$old->outcome] ?? 0) + 1;
                $byBranch[$branch]['before'][$old->outcome] = ($byBranch[$branch]['before'][$old->outcome] ?? 0) + 1;

                if ($evaluation instanceof Incomplete) {
                    // the marks moved since the result was stored: it keeps its last value and is reported, not silently dropped
                    $after[$old->outcome] = ($after[$old->outcome] ?? 0) + 1;
                    $byBranch[$branch]['after'][$old->outcome] = ($byBranch[$branch]['after'][$old->outcome] ?? 0) + 1;
                    $incomplete[] = $evaluation->toArray() + ['round' => $old->round];

                    continue;
                }
                $after[$evaluation->outcome] = ($after[$evaluation->outcome] ?? 0) + 1;
                $byBranch[$branch]['after'][$evaluation->outcome] = ($byBranch[$branch]['after'][$evaluation->outcome] ?? 0) + 1;

                $subjectChanges = [];
                foreach ($subjects[$old->enrollment_id] ?? [] as $s) {
                    $new = $evaluation->subjects[$s->subject_id]['outcome'] ?? null;
                    if ($s->round === $old->round && $new !== null && $new !== $s->outcome) {
                        $subjectChanges[] = ['subject_id' => (int) $s->subject_id, 'old' => $s->outcome, 'new' => $new];
                    }
                }
                if ($evaluation->outcome !== $old->outcome || $subjectChanges !== []) {
                    $byBranch[$branch]['changed']++;
                    $changes[] = [
                        'enrollment_id' => (int) $old->enrollment_id, 'branch_id' => $branch, 'round' => $old->round,
                        'old_outcome' => $old->outcome, 'new_outcome' => $evaluation->outcome, 'subjects' => $subjectChanges,
                    ];
                }
            }
        });

        ksort($byBranch);

        return ResultRecomputeRun::create([
            'academic_year_id' => $yearId,
            'trigger' => $trigger ?? (count($fromVersions) === 1 && (int) $fromVersions[0] !== (int) $version->id ? self::TRIGGER_RULE_VERSION_CHANGED : self::TRIGGER_MANUAL),
            'scope' => ['branch_ids' => $branchIds, 'rounds' => ResultComputationService::SUPPORTED_ROUNDS],
            'from_version_id' => count($fromVersions) === 1 ? (int) $fromVersions[0] : null,
            'to_version_id' => (int) $version->id,
            'status' => ResultRecomputeRun::STATUS_PREVIEWED,
            'preview_json' => [
                'examined' => $examined, 'changed' => count($changes), 'incomplete_count' => count($incomplete),
                'before' => $before, 'after' => $after, 'by_branch' => $byBranch,
                'changes' => $changes, 'incomplete' => $incomplete, 'from_versions' => array_map('intval', $fromVersions),
            ],
            'affected_count' => count($changes),
            'requested_by' => $requester->id,
        ]);
    }

    // ------------------------------------------------------------------ approve

    /** The numbered central decision that lets the run be applied; the caller has checked results.recompute_approve. */
    public function approve(ResultRecomputeRun $run, User $approver, string $notes): ResultRecomputeRun
    {
        $this->assertYearOpen((int) $run->academic_year_id);
        if (mb_strlen(trim($notes)) < 5) {
            throw new ResultsException('سبب أو ملاحظات الاعتماد مطلوبة (5 أحرف على الأقل).', 'validation');
        }

        return BusyRetry::run(fn () => DB::transaction(function () use ($run, $approver, $notes): ResultRecomputeRun {
            $row = ResultRecomputeRun::query()->findOrFail($run->id);
            if ($row->status !== ResultRecomputeRun::STATUS_PREVIEWED) {
                throw ResultsException::stateConflict('عملية إعادة الاحتساب ليست في حالة المعاينة؛ لا تُعتمد مرتين.');
            }

            $decision = $this->requests->issueDirectDecision(AdministrativeRequest::TYPE_RESULTS_APPROVAL, null, AdministrativeRequestService::OUTCOME_APPROVED, $approver, $notes, [
                'subject_name' => 'إعادة احتساب نتائج العام ' . AcademicYear::withoutGlobalScopes()->whereKey($row->academic_year_id)->value('name'),
                'justification' => $notes,
                'payload' => ['kind' => 'RECOMPUTE', 'recompute_run_id' => $row->id, 'academic_year_id' => $row->academic_year_id, 'from_version_id' => $row->from_version_id, 'to_version_id' => $row->to_version_id],
                'source_type' => 'result_recompute_run', 'source_id' => $row->id,
            ]);
            $row->forceFill([
                'status' => ResultRecomputeRun::STATUS_APPROVED, 'approved_by' => $approver->id, 'administrative_decision_id' => $decision->id,
            ])->save();

            $this->audit->record(new AuditRecord(
                eventType: 'RECOMPUTE_APPROVED', entityType: 'result_recompute_run', entityId: $row->id,
                old: ['status' => ResultRecomputeRun::STATUS_PREVIEWED], new: ['status' => ResultRecomputeRun::STATUS_APPROVED, 'decision_number' => $decision->decision_number],
                reason: $notes, requestNo: $decision->decision_number, approverId: $approver->id, actorId: $approver->id,
                description: "اعتماد إعادة احتساب نتائج العام ({$row->affected_count} قيداً متأثراً) بالقرار {$decision->decision_number}",
                payload: ['academic_year_id' => $row->academic_year_id, 'from_version_id' => $row->from_version_id, 'to_version_id' => $row->to_version_id],
            ));

            return $row->fresh();
        }));
    }

    // ------------------------------------------------------------------ apply

    /**
     * Applies an APPROVED run in chunks of 50 (ResultComputationService): rows move to the target version, each change is
     * audited old -> new, approved rows stay approved, and ResultsChanged(cause RECOMPUTE) tells documents and reports.
     */
    public function apply(ResultRecomputeRun $run): ResultRecomputeRun
    {
        $this->assertYearOpen((int) $run->academic_year_id);
        $fresh = ResultRecomputeRun::query()->findOrFail($run->id);
        if ($fresh->status !== ResultRecomputeRun::STATUS_APPROVED) {
            throw ResultsException::stateConflict('لا تُطبَّق إعادة الاحتساب قبل اعتمادها، ولا تُطبَّق مرتين.');
        }
        $snapshot = $this->rules->snapshotOf(RuleSetVersion::query()->findOrFail($fresh->to_version_id));
        $branchIds = $fresh->scope['branch_ids'] ?? null;

        $groups = EnrollmentResult::withoutGlobalScopes()->importVisible()
            ->where('academic_year_id', $fresh->academic_year_id)->where('source', EnrollmentResult::SOURCE_COMPUTED)
            ->whereIn('round', $fresh->scope['rounds'] ?? ResultComputationService::SUPPORTED_ROUNDS)
            ->when($branchIds !== null, fn ($q) => $q->whereIn('branch_id', $branchIds))
            ->orderBy('id')->get(['enrollment_id', 'branch_id', 'round'])->groupBy(fn ($r) => $r->branch_id . '|' . $r->round);

        foreach ($groups as $key => $rows) {
            [$branchId, $round] = explode('|', $key);
            $ids = $rows->pluck('enrollment_id')->map(fn ($i) => (int) $i)->all();
            $report = $this->computation->computeMany($ids, $round, $snapshot, null, null, keepApproval: true);
            $changed = array_keys($report->computed);
            if ($changed !== []) {
                DB::afterCommit(fn () => event(new ResultsChanged((int) $fresh->academic_year_id, (int) $branchId, null, $round, $changed, ResultsChanged::CAUSE_RECOMPUTE)));
            }
        }

        $fresh->forceFill(['status' => ResultRecomputeRun::STATUS_APPLIED, 'applied_at' => now()])->save();

        return $fresh->fresh();
    }

    private function assertYearOpen(int $yearId): void
    {
        if (AcademicYear::withoutGlobalScopes()->whereKey($yearId)->value('lifecycle') === AcademicYear::LIFECYCLE_CLOSED) {
            throw ResultsException::yearClosed();
        }
    }
}
