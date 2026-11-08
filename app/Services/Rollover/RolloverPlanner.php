<?php

namespace App\Services\Rollover;

use App\Exceptions\Results\ResultsException;
use App\Models\AcademicYear;
use App\Models\Results\Appeal;
use App\Models\Results\EnrollmentChangeRequest;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\RolloverItem;
use App\Models\Results\RolloverRun;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Services\Academic\RuleSetResolver;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Results\ReleaseScopeResolver;
use App\Services\Results\ResultGate;
use App\Services\Results\ResultHistoryReader;
use App\Services\Results\YearPolicyReader;
use Generator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The rollover dry run (feature 005 US7). Two entry points over ONE decision function:
 *
 *   preview()  reads only: it returns the plan summary and the per-enrollment decisions and writes nothing at all
 *              (not even an audit row), so it can be called as often as wanted;
 *   plan()     stores the decisions as rollover_items of a PLANNED run (the only rows it writes, plus its audit entry).
 *
 * Nothing here creates or changes an enrollment. The outcome of an enrollment is derived from its stored, centrally approved
 * result (never recomputed here) and from the open work around it (appeals, change requests, status). Academic limits (how
 * many failed years are tolerated) come from the year policy of the result's own rule-set version, never from this code.
 *
 * Outcomes: PROMOTE | REPEAT | GRADUATE | BLOCKED(+reason) | EXCEPTIONAL | RESUME | DEFER | NONE (leaves the branch).
 */
class RolloverPlanner
{
    private const CHUNK = 200;

    /** Result outcomes that still wait for a round: the year is not decided yet. */
    private const PENDING_OUTCOMES = [EnrollmentResult::OUTCOME_SECOND_ROUND, EnrollmentResult::OUTCOME_SPECIAL_EXAM, EnrollmentResult::OUTCOME_SUPPLEMENTARY];

    /** Highest precedence first: the consolidated FINAL row, then the last round that was sat. */
    private const ROUND_PRECEDENCE = [
        EnrollmentResult::ROUND_FINAL, EnrollmentResult::ROUND_SUPPLEMENTARY, EnrollmentResult::ROUND_SPECIAL,
        EnrollmentResult::ROUND_SECOND, EnrollmentResult::ROUND_FIRST,
    ];

    /** @var array<int, ?YearPolicyReader> */
    private array $policies = [];

    public function __construct(
        private readonly ResultGate $gate,
        private readonly RuleSetResolver $rules,
        private readonly ResultHistoryReader $history,
        private readonly AuditLedger $audit,
        private readonly TypeChangeSuggester $suggester,
    ) {}

    // ------------------------------------------------------------------ preconditions

    /**
     * The years must be a forward step from an open year to an open year, and the branch must hold at least one centrally
     * approved round for the source year (FR-015): a branch with nothing approved is refused as a whole.
     *
     * @throws ResultsException
     */
    public function assertRunnable(int $branchId, int $fromYearId, int $toYearId): void
    {
        $from = AcademicYear::withoutGlobalScopes()->find($fromYearId);
        $to = AcademicYear::withoutGlobalScopes()->find($toYearId);
        if ($from === null || $to === null || $fromYearId === $toYearId || $to->start_date <= $from->start_date) {
            throw new ResultsException('عام الوجهة يجب أن يكون لاحقاً لعام المصدر.', 'validation', 422, ['to_year' => ['عام الوجهة يجب أن يكون لاحقاً لعام المصدر.']]);
        }
        if ($from->lifecycle === AcademicYear::LIFECYCLE_CLOSED) {
            throw new ResultsException('عام المصدر مغلق؛ لا يُرحَّل منه إلا بعد إعادة فتحه بقرار.', 'year_closed');
        }
        if ($to->lifecycle === AcademicYear::LIFECYCLE_CLOSED) {
            throw new ResultsException('عام الوجهة مغلق؛ لا يُنشأ فيه قيد جديد.', 'year_closed');
        }
        if ($this->approvedRounds($branchId, $fromYearId) === []) {
            throw new ResultsException('لا يُرحَّل الفرع قبل الاعتماد المركزي لنتائجه.', 'blocked', 422, ['gate' => ['لا توجد نتائج معتمدة مركزياً لهذا الفرع في عام المصدر.']]);
        }
    }

    /** @return string[] the rounds of the year whose release opens ROLLOVER for the branch */
    public function approvedRounds(int $branchId, int $yearId): array
    {
        return array_values(array_filter(
            ReleaseScopeResolver::rounds(),
            fn (string $round) => $this->gate->allows($branchId, $yearId, $round, ResultGate::ROLLOVER),
        ));
    }

    // ------------------------------------------------------------------ dry run (no writes)

    /**
     * @return array{summary: array<string, mixed>, items: list<array<string, mixed>>}
     *
     * @throws ResultsException
     */
    public function preview(int $branchId, int $fromYearId, int $toYearId): array
    {
        $this->assertRunnable($branchId, $fromYearId, $toYearId);
        $items = [];
        foreach ($this->decisions($branchId, $fromYearId) as $decision) {
            $items[] = $decision;
        }

        return ['summary' => $this->summarize($items), 'items' => $items];
    }

    // ------------------------------------------------------------------ plan (writes rollover_items)

    /**
     * Stores the decisions on the run. Re-planning refreshes items that have not been executed and never touches a DONE item or
     * an exceptional decision recorded by a person.
     *
     * @return array<string, mixed> the plan summary
     */
    public function plan(RolloverRun $run): array
    {
        if (! in_array($run->status, [RolloverRun::STATUS_PLANNED, RolloverRun::STATUS_CANCELLED, RolloverRun::STATUS_REVERTED], true)) {
            throw ResultsException::stateConflict('لا يُعاد تخطيط ترحيل بدأ تنفيذه.');
        }
        $this->assertRunnable((int) $run->branch_id, (int) $run->from_year_id, (int) $run->to_year_id);

        $items = [];
        foreach ($this->decisions((int) $run->branch_id, (int) $run->from_year_id) as $decision) {
            $items[] = $decision;
        }

        $summary = DB::transaction(function () use ($run, $items): array {
            $existing = RolloverItem::withoutGlobalScopes()->whereIn('source_enrollment_id', array_column($items, 'source_enrollment_id'))->get()->keyBy('source_enrollment_id');
            foreach ($items as $d) {
                $row = $existing[$d['source_enrollment_id']] ?? null;
                if ($row !== null && (int) $row->run_id !== (int) $run->id) {
                    throw new ResultsException('أحد القيود مخطط في تشغيل ترحيل آخر ولا يتكرر.', 'state_conflict', 409);
                }
                if ($row !== null && ($row->status === RolloverItem::STATUS_DONE || $row->outcome === RolloverItem::OUTCOME_EXCEPTIONAL && $d['outcome'] !== RolloverItem::OUTCOME_EXCEPTIONAL && $row->status === RolloverItem::STATUS_PENDING)) {
                    continue; // executed work and a person's exceptional decision are never overwritten by a re-plan
                }
                $attrs = [
                    'run_id' => $run->id, 'branch_id' => $run->branch_id, 'outcome' => $d['outcome'],
                    'status' => $d['outcome'] === RolloverItem::OUTCOME_BLOCKED || in_array($d['outcome'], [RolloverItem::OUTCOME_DEFER, RolloverItem::OUTCOME_NONE], true)
                        ? RolloverItem::STATUS_SKIPPED : RolloverItem::STATUS_PENDING,
                    'block_reason' => $d['block_reason'], 'source_fingerprint' => $d['fingerprint'],
                    'target_enrollment_id' => null, 'error' => null, 'processed_at' => null,
                ];
                if ($row === null) {
                    RolloverItem::withoutGlobalScopes()->create($attrs + ['source_enrollment_id' => $d['source_enrollment_id']]);
                } else {
                    $row->forceFill($attrs)->save();
                }
            }

            $summary = $this->summarize($items);
            // US6 / FR-026: a student with two failed or dropout years in a row is only PROPOSED for the Intisab; nothing is blocked or changed by it
            $summary['type_change_suggestions'] = $this->suggester->suggest((int) $run->to_year_id, $items);
            $run->forceFill(['status' => RolloverRun::STATUS_PLANNED, 'plan_summary' => $summary])->save();
            $this->audit->record(new AuditRecord(
                eventType: 'ROLLOVER_PLANNED', entityType: 'rollover_run', entityId: $run->id,
                new: ['status' => RolloverRun::STATUS_PLANNED, 'totals' => $summary['totals']],
                reason: 'تخطيط الترحيل السنوي (معاينة)', branchId: (int) $run->branch_id,
                description: 'تخطيط ترحيل الفرع: ' . $summary['source_total'] . ' قيداً',
                payload: ['from_year_id' => $run->from_year_id, 'to_year_id' => $run->to_year_id],
            ), allowSystemActor: true);

            return $summary;
        });

        return $summary;
    }

    /**
     * Re-evaluates ONE enrollment (retry of a single student, FR-039) and returns the decision.
     *
     * @return array<string, mixed>
     */
    public function decideOne(StudentEnrollment $enrollment): array
    {
        foreach ($this->decisions((int) $enrollment->branch_id, (int) $enrollment->academic_year_id, [(int) $enrollment->id]) as $decision) {
            return $decision;
        }

        throw new ResultsException('القيد غير موجود في عام المصدر.', 'validation');
    }

    public static function fingerprint(StudentEnrollment $e): string
    {
        // immutable identity only (analysis A-05): annual_status is allowed to move, so it is checked separately by the executor
        return hash('sha256', json_encode([
            (int) $e->student_id, (int) $e->academic_year_id, (int) $e->study_year_id, (int) $e->branch_id, (string) $e->enrollment_type,
        ], JSON_UNESCAPED_UNICODE));
    }

    // ------------------------------------------------------------------ the decision function

    /**
     * @param  int[]|null  $onlyIds
     * @return Generator<int, array<string, mixed>>
     */
    private function decisions(int $branchId, int $fromYearId, ?array $onlyIds = null): Generator
    {
        $levels = StudyYear::query()->orderBy('level_order')->get(['id', 'level_order']);
        $order = $levels->pluck('level_order', 'id')->map(fn ($o) => (int) $o)->all();
        $nextLevel = [];
        $previous = null;
        foreach ($levels as $level) {
            if ($previous !== null) {
                $nextLevel[(int) $previous->id] = (int) $level->id;
            }
            $previous = $level;
        }
        $firstOrder = $levels->isEmpty() ? 1 : (int) $levels->first()->level_order;
        $approved = array_flip($this->approvedRounds($branchId, $fromYearId));

        $query = StudentEnrollment::withoutGlobalScopes()->where('branch_id', $branchId)->where('academic_year_id', $fromYearId)->whereNull('voided_at')->orderBy('id');
        if ($onlyIds !== null) {
            $query->whereIn('id', $onlyIds);
        }

        foreach ($query->get()->chunk(self::CHUNK) as $chunk) {
            $ids = $chunk->pluck('id')->all();
            $results = EnrollmentResult::withoutGlobalScopes()->whereIn('enrollment_id', $ids)->get()->groupBy('enrollment_id');
            // an appeal blocks while it is open, and also after a CORRECTION decision until its recompute finished (US4: correction_pending);
            // the column belongs to the appeals branch, so its absence is tolerated
            $pendingCorrection = Schema::hasColumn('appeals', 'correction_pending');
            $appeals = Appeal::withoutGlobalScopes()->whereIn('enrollment_id', $ids)
                ->where(fn ($q) => $pendingCorrection
                    ? $q->where('status', '!=', Appeal::STATUS_DECIDED)->orWhere('correction_pending', true)
                    : $q->where('status', '!=', Appeal::STATUS_DECIDED))
                ->pluck('enrollment_id')->flip();
            $requests = EnrollmentChangeRequest::withoutGlobalScopes()->whereIn('enrollment_id', $ids)
                ->whereIn('status', [EnrollmentChangeRequest::STATUS_PENDING_HQ, EnrollmentChangeRequest::STATUS_APPROVED, EnrollmentChangeRequest::STATUS_APPLIED])
                ->get()->groupBy('enrollment_id');

            foreach ($chunk as $e) {
                yield $this->decide($e, $results[$e->id] ?? collect(), isset($appeals[$e->id]), $requests[$e->id] ?? collect(), $approved, $nextLevel, $order, $firstOrder);
            }
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<int, EnrollmentResult>  $results
     * @param  \Illuminate\Support\Collection<int, EnrollmentChangeRequest>  $requests
     * @param  array<string, int>  $approved  round => index
     * @param  array<int, int>  $nextLevel
     * @param  array<int, int>  $order
     * @return array<string, mixed>
     */
    private function decide(StudentEnrollment $e, $results, bool $openAppeal, $requests, array $approved, array $nextLevel, array $order, int $firstOrder): array
    {
        $base = [
            'source_enrollment_id' => (int) $e->id, 'student_id' => (int) $e->student_id, 'study_year_id' => (int) $e->study_year_id,
            'enrollment_type' => (string) $e->enrollment_type, 'annual_status' => (string) $e->annual_status,
            'fingerprint' => self::fingerprint($e), 'outcome' => RolloverItem::OUTCOME_NONE, 'block_reason' => null,
            'consecutive_fails' => 0, 'history_unknown' => false, 'result_outcome' => null, 'result_round' => null,
        ];
        $blocked = fn (string $reason) => ['outcome' => RolloverItem::OUTCOME_BLOCKED, 'block_reason' => $reason] + $base;

        $has = fn (string $type, array $statuses) => $requests->contains(fn ($r) => $r->type === $type && in_array($r->status, $statuses, true));
        $exceptionalApproved = $has(EnrollmentChangeRequest::TYPE_EXCEPTIONAL_YEAR, [EnrollmentChangeRequest::STATUS_APPROVED, EnrollmentChangeRequest::STATUS_APPLIED]);
        // a type change already applied: the next-year enrollment of the new type exists (EnrollmentChangeService::apply), so the student is not held back by the limit
        $typeChangeApplied = $has(EnrollmentChangeRequest::TYPE_TYPE_CHANGE, [EnrollmentChangeRequest::STATUS_APPLIED]);
        $resumeApproved = $has(EnrollmentChangeRequest::TYPE_RESUME, [EnrollmentChangeRequest::STATUS_APPROVED, EnrollmentChangeRequest::STATUS_APPLIED]);

        switch ($e->annual_status) {
            case 'TRANSFERRED':
                return $base; // NONE: the student left the branch; the receiving branch rolls the record
            case 'DISCONTINUED':
            case 'PROVISIONAL':
                return $blocked(RolloverItem::BLOCK_DROPOUT);
            case 'SUSPENDED':
                return ['outcome' => $resumeApproved ? RolloverItem::OUTCOME_RESUME : RolloverItem::OUTCOME_DEFER] + $base;
        }

        if ($openAppeal) {
            return $blocked(RolloverItem::BLOCK_OPEN_APPEAL);
        }
        $pending = $requests->contains(fn ($r) => $r->status === EnrollmentChangeRequest::STATUS_PENDING_HQ
            || ($r->status === EnrollmentChangeRequest::STATUS_APPROVED && ! in_array($r->type, [EnrollmentChangeRequest::TYPE_EXCEPTIONAL_YEAR, EnrollmentChangeRequest::TYPE_RESUME], true)));
        if ($pending) {
            return $blocked(RolloverItem::BLOCK_PENDING_CHANGE_REQUEST);
        }

        $best = $this->bestResult($results);
        // a STALE result (marks changed after it was computed) is not final: the recompute must run first
        if ($best === null || in_array($best->outcome, self::PENDING_OUTCOMES, true) || $results->contains(fn ($r) => $r->state === EnrollmentResult::STATE_STALE)) {
            return $blocked(RolloverItem::BLOCK_INCOMPLETE);
        }
        $gateRound = $best->round === EnrollmentResult::ROUND_FINAL
            ? ($this->latestSatRound($results) ?? EnrollmentResult::ROUND_FIRST)
            : $best->round;
        if (! isset($approved[$gateRound])) {
            return $blocked(RolloverItem::BLOCK_NOT_CENTRAL_APPROVED);
        }

        $base['result_outcome'] = $best->outcome;
        $base['result_round'] = $best->round;
        $level = (int) $e->study_year_id;
        $base['history_unknown'] = $e->previous_enrollment_id === null && in_array($e->source, ['BACKFILL', 'IMPORT'], true) && ($order[$level] ?? $firstOrder) > $firstOrder;

        if ($best->outcome === EnrollmentResult::OUTCOME_GRADUATED) {
            return ['outcome' => RolloverItem::OUTCOME_GRADUATE] + $base;
        }
        if ($best->outcome === EnrollmentResult::OUTCOME_PROMOTED) {
            return isset($nextLevel[$level])
                ? ['outcome' => RolloverItem::OUTCOME_PROMOTE] + $base
                : $blocked(RolloverItem::BLOCK_INCOMPLETE); // a pass in a level that has no next level cannot be rolled automatically
        }

        // REPEAT / FAILED: a repeat year, unless the year's policy tolerates no more failed years in a row
        $consecutive = $this->history->consecutiveFails($e, $best->outcome);
        $base['consecutive_fails'] = $consecutive;
        $max = $this->policyFor($best)?->maxConsecutiveFails((string) $e->enrollment_type);
        $over = $max !== null && $consecutive >= $max;

        if ($exceptionalApproved) {
            return ['outcome' => RolloverItem::OUTCOME_EXCEPTIONAL] + $base;
        }
        if ($typeChangeApplied) {
            return ['outcome' => RolloverItem::OUTCOME_REPEAT] + $base;
        }
        if ($over) {
            return ['outcome' => RolloverItem::OUTCOME_BLOCKED, 'block_reason' => RolloverItem::BLOCK_TWO_CONSECUTIVE_FAILS] + $base;
        }

        return ['outcome' => RolloverItem::OUTCOME_REPEAT] + $base;
    }

    /** @param \Illuminate\Support\Collection<int, EnrollmentResult> $results */
    private function bestResult($results): ?EnrollmentResult
    {
        $byRound = $results->keyBy('round');
        foreach (self::ROUND_PRECEDENCE as $round) {
            if ($byRound->has($round)) {
                return $byRound[$round];
            }
        }

        return null;
    }

    /** @param \Illuminate\Support\Collection<int, EnrollmentResult> $results */
    private function latestSatRound($results): ?string
    {
        $byRound = $results->keyBy('round');
        foreach (array_slice(self::ROUND_PRECEDENCE, 1) as $round) {
            if ($byRound->has($round)) {
                return $round;
            }
        }

        return null;
    }

    private function policyFor(EnrollmentResult $result): ?YearPolicyReader
    {
        $versionId = $result->rule_set_version_id !== null ? (int) $result->rule_set_version_id : -(int) $result->academic_year_id;
        if (array_key_exists($versionId, $this->policies)) {
            return $this->policies[$versionId];
        }
        try {
            $version = $result->rule_set_version_id !== null
                ? \App\Models\RuleSetVersion::query()->find($result->rule_set_version_id)
                : $this->rules->effectiveVersion((int) $result->academic_year_id);

            return $this->policies[$versionId] = $version === null ? null : new YearPolicyReader($this->rules->snapshotOf($version)->policy);
        } catch (\Throwable) {
            return $this->policies[$versionId] = null; // an unreadable snapshot never blocks; the result stays the authority
        }
    }

    // ------------------------------------------------------------------ summary

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function summarize(array $items): array
    {
        $totals = array_fill_keys(RolloverItem::OUTCOMES, 0);
        $blocked = array_fill_keys(RolloverItem::BLOCK_REASONS, 0);
        $unknown = [];
        $twoFails = 0;
        foreach ($items as $d) {
            $totals[$d['outcome']]++;
            if ($d['block_reason'] !== null) {
                $blocked[$d['block_reason']]++;
            }
            if ($d['history_unknown']) {
                $unknown[] = $d['source_enrollment_id'];
            }
            if ($d['consecutive_fails'] >= 2) {
                $twoFails++;
            }
        }

        return [
            'source_total' => count($items), 'totals' => $totals, 'blocked_by_reason' => $blocked,
            'history_unknown_count' => count($unknown), 'history_unknown_ids' => array_slice($unknown, 0, 200),
            'two_consecutive_fails' => $twoFails,
        ];
    }
}
