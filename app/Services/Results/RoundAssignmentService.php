<?php

namespace App\Services\Results;

use App\Exceptions\Results\ResultsException;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\RoundAssignment;
use App\Models\Results\SubjectResult;
use App\Models\RuleSetVersion;
use App\Services\Academic\RuleSetResolver;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Support\Database\BusyRetry;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Who sits which round (FR-006..FR-011). A PROPOSAL is derived from the stored results alone, never from marks or typed lists:
 *
 *   FIRST result SECOND_ROUND / SPECIAL_EXAM     -> a SECOND / SPECIAL assignment for the failed or absent subjects
 *                                                   (reason FAILED, or EXCUSED_ABSENCE when the engine routed an excused absence)
 *   SECOND / SPECIAL result REPEAT               -> a SUPPLEMENTARY assignment, only when the year enables it and the number of
 *                                                   subjects does not exceed supplementary.max_subjects (disabled by default)
 *
 * Whether the student is eligible at all (absence limit, excused-absence route, failed-subject limit) was decided by the rule engine
 * when the result was computed; this class only reads the stored outcome. A proposal becomes real when confirmed: only CONFIRMED
 * assignments reach a sheet roster (RoundSheetRosterResolver) and the round computation. A recompute that no longer sends the
 * student to the round CANCELS the assignment (never deletes it); the marks already entered stay.
 *
 * Every write is audited inside its business transaction (Constitution IV).
 */
class RoundAssignmentService
{
    /** Stored first-round outcome -> the round it leads to. */
    private const ROUND_OF_OUTCOME = [
        EnrollmentResult::OUTCOME_SECOND_ROUND => RoundAssignment::ROUND_SECOND,
        EnrollmentResult::OUTCOME_SPECIAL_EXAM => RoundAssignment::ROUND_SPECIAL,
    ];

    /** Subject outcomes that have to be sat again. */
    private const RESIT_OUTCOMES = [SubjectResult::OUTCOME_FAIL, SubjectResult::OUTCOME_ABSENT];

    /** @var array<int, ?YearPolicyReader> */
    private array $policies = [];

    public function __construct(private readonly RuleSetResolver $rules, private readonly AuditLedger $audit) {}

    // ------------------------------------------------------------------ propose / cancel

    /**
     * Brings the assignments of a branch-year in line with the stored results. Idempotent: a second run changes nothing.
     *
     * @return array{created: int, updated: int, cancelled: int}
     */
    public function propose(int $branchId, int $yearId): array
    {
        return BusyRetry::run(fn () => DB::transaction(function () use ($branchId, $yearId): array {
            $this->policies = [];
            [$desired, $undecided] = $this->desired($branchId, $yearId);
            $existing = RoundAssignment::withoutGlobalScopes()->where('branch_id', $branchId)->where('academic_year_id', $yearId)->get()
                ->keyBy(fn (RoundAssignment $a) => $a->enrollment_id . ':' . $a->round);
            $subjectsOf = $this->subjectsOf($existing->pluck('id')->all());

            $counts = ['created' => 0, 'updated' => 0, 'cancelled' => 0];
            $audits = [];
            foreach ($desired as $key => $want) {
                $row = $existing[$key] ?? null;
                if ($row === null) {
                    $row = RoundAssignment::withoutGlobalScopes()->create([
                        'branch_id' => $branchId, 'enrollment_id' => $want['enrollment_id'], 'academic_year_id' => $yearId, 'round' => $want['round'],
                        'reason' => $want['reason'], 'status' => RoundAssignment::STATUS_PROPOSED, 'source_result_id' => $want['source_result_id'],
                        'created_by' => Auth::id(),
                    ]);
                    $this->writeSubjects($row->id, $want['subjects']);
                    $audits[] = $this->assigned($row, null, $want['subjects'], 'اقتراح إحالة الطالب إلى ' . ResultLabels::round($want['round']));
                    $counts['created']++;

                    continue;
                }
                $current = $subjectsOf[$row->id] ?? [];
                if ($row->status !== RoundAssignment::STATUS_CANCELLED && $row->reason === $want['reason'] && $current === $want['subjects']) {
                    continue;
                }
                $old = ['status' => $row->status, 'reason' => $row->reason, 'subjects' => $current];
                $row->forceFill([
                    'reason' => $want['reason'], 'status' => RoundAssignment::STATUS_PROPOSED, 'source_result_id' => $want['source_result_id'],
                    'confirmed_by' => null, 'confirmed_at' => null, 'cancelled_reason' => null,
                ])->save();
                $this->writeSubjects($row->id, $want['subjects'], replace: true);
                $audits[] = $this->assigned($row, $old, $want['subjects'], 'تحديث إحالة الطالب إلى ' . ResultLabels::round($want['round']) . ' بعد إعادة الاحتساب؛ تحتاج إلى تأكيد جديد');
                $counts['updated']++;
            }

            foreach ($existing as $key => $row) {
                if (isset($desired[$key]) || $row->status === RoundAssignment::STATUS_CANCELLED || isset($undecided[$row->enrollment_id])) {
                    continue;
                }
                $old = ['status' => $row->status, 'reason' => $row->reason, 'subjects' => $subjectsOf[$row->id] ?? []];
                $row->forceFill([
                    'status' => RoundAssignment::STATUS_CANCELLED,
                    'cancelled_reason' => 'لم يعد الطالب محالاً إلى هذا الدور بعد إعادة احتساب النتيجة.',
                ])->save();
                $audits[] = new AuditRecord(
                    eventType: 'ROUND_ASSIGNMENT_CANCELLED', entityType: 'round_assignment', entityId: $row->id,
                    old: $old, new: ['status' => RoundAssignment::STATUS_CANCELLED], branchId: $branchId,
                    description: "إلغاء إحالة القيد {$row->enrollment_id} إلى الدور {$row->round}",
                    payload: ['enrollment_id' => (int) $row->enrollment_id, 'round' => $row->round, 'academic_year_id' => $yearId],
                );
                $counts['cancelled']++;
            }

            if ($audits !== []) {
                $this->audit->recordMany($audits, allowSystemActor: Auth::guest());
            }

            return $counts;
        }));
    }

    // ------------------------------------------------------------------ confirm

    /**
     * PROPOSED -> CONFIRMED. The exams officer confirms after looking at the proposals; nothing reaches a sheet before this.
     *
     * @param  ?int[]  $ids  only these assignments (null = every proposal in scope)
     * @return array{confirmed: int}
     *
     * @throws ResultsException a supplementary assignment while the round is disabled or over its subject limit
     */
    public function confirm(int $branchId, int $yearId, ?string $round = null, ?array $ids = null): array
    {
        return BusyRetry::run(fn () => DB::transaction(function () use ($branchId, $yearId, $round, $ids): array {
            $this->policies = [];
            $rows = RoundAssignment::withoutGlobalScopes()->where('branch_id', $branchId)->where('academic_year_id', $yearId)
                ->where('status', RoundAssignment::STATUS_PROPOSED)
                ->when($round !== null, fn ($q) => $q->where('round', $round))
                ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
                ->orderBy('id')->get();
            $subjectsOf = $this->subjectsOf($rows->pluck('id')->all());

            $audits = [];
            foreach ($rows as $row) {
                if ($row->round === RoundAssignment::ROUND_SUPPLEMENTARY) {
                    $policy = $this->policyOfResult($row->source_result_id, $yearId);
                    if ($policy === null || ! $policy->supplementaryEnabled()) {
                        throw new ResultsException('الدور التكميلي غير مفعّل لهذا العام الدراسي؛ لا يمكن تأكيد الإحالة إليه.', 'supplementary_disabled');
                    }
                    $max = $policy->supplementaryMaxSubjects();
                    if ($max !== null && count($subjectsOf[$row->id] ?? []) > $max) {
                        throw new ResultsException("عدد مواد الطالب يتجاوز الحد المسموح في الدور التكميلي ({$max}).", 'supplementary_limit_exceeded');
                    }
                }
                $row->forceFill(['status' => RoundAssignment::STATUS_CONFIRMED, 'confirmed_by' => Auth::id(), 'confirmed_at' => now()])->save();
                $audits[] = new AuditRecord(
                    eventType: 'ROUND_ASSIGNED', entityType: 'round_assignment', entityId: $row->id,
                    old: ['status' => RoundAssignment::STATUS_PROPOSED], new: ['status' => RoundAssignment::STATUS_CONFIRMED, 'subjects' => $subjectsOf[$row->id] ?? []],
                    branchId: $branchId, description: "تأكيد إحالة القيد {$row->enrollment_id} إلى الدور {$row->round}",
                    payload: ['enrollment_id' => (int) $row->enrollment_id, 'round' => $row->round, 'academic_year_id' => $yearId, 'action' => 'CONFIRMED'],
                );
            }
            if ($audits !== []) {
                $this->audit->recordMany($audits, allowSystemActor: Auth::guest());
            }

            return ['confirmed' => count($audits)];
        }));
    }

    // ------------------------------------------------------------------ reads

    /**
     * Subject ids of the CONFIRMED assignment of an enrollment in a round (empty = none confirmed).
     *
     * @return int[]
     */
    public function confirmedSubjects(int $enrollmentId, string $round): array
    {
        $id = RoundAssignment::withoutGlobalScopes()->where('enrollment_id', $enrollmentId)->where('round', $round)
            ->where('status', RoundAssignment::STATUS_CONFIRMED)->value('id');

        return $id === null ? [] : ($this->subjectsOf([$id])[$id] ?? []);
    }

    /**
     * The single rule behind "this student's second-round sitting of this subject is an excused-absence sitting" (owner decision
     * 2026-11-12: such a sitting is not capped, it counts as a first-round sitting). True only for a SECOND-round CONFIRMED assignment
     * of reason EXCUSED_ABSENCE (the year policy routed excused absence to the second round) and a subject whose stored first-round
     * result is an excused absence. A subject failed in round one stays a capped re-sit; the special exam is never affected.
     * The engine input and the sheet cell limits both read this.
     *
     * @param  int[]  $enrollmentIds
     * @return array<int, int[]> enrollment id => subject ids sat in the second round because of an excused absence
     */
    public function excusedResitSubjects(array $enrollmentIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($enrollmentIds)), 400) as $chunk) {
            $assignments = RoundAssignment::withoutGlobalScopes()->whereIn('enrollment_id', $chunk)
                ->where('round', RoundAssignment::ROUND_SECOND)->where('status', RoundAssignment::STATUS_CONFIRMED)
                ->where('reason', RoundAssignment::REASON_EXCUSED_ABSENCE)->get(['id', 'enrollment_id']);
            if ($assignments->isEmpty()) {
                continue;
            }
            $sat = $this->subjectsOf($assignments->pluck('id')->all());
            $byEnrollment = $assignments->pluck('id', 'enrollment_id');
            $rows = SubjectResult::withoutGlobalScopes()->importVisible()->whereIn('enrollment_id', $assignments->pluck('enrollment_id')->all())
                ->where('round', EnrollmentResult::ROUND_FIRST)->where('outcome', SubjectResult::OUTCOME_ABSENT)->get(['enrollment_id', 'subject_id', 'detail']);
            foreach ($rows as $r) {
                $id = $byEnrollment[(int) $r->enrollment_id] ?? null;
                if ($id !== null && in_array((int) $r->subject_id, $sat[$id] ?? [], true) && in_array('ABSENT_EXCUSED', $r->detail['reason_codes'] ?? [], true)) {
                    $out[(int) $r->enrollment_id][] = (int) $r->subject_id;
                }
            }
        }

        return $out;
    }

    /** @return array<int, int[]> assignment id => sorted subject ids */
    public function subjectsOf(array $assignmentIds): array
    {
        if ($assignmentIds === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('round_assignment_subjects')->whereIn('round_assignment_id', $assignmentIds)->orderBy('subject_id')->get(['round_assignment_id', 'subject_id']) as $r) {
            $out[(int) $r->round_assignment_id][] = (int) $r->subject_id;
        }

        return $out;
    }

    // ------------------------------------------------------------------ internals

    /**
     * What the stored results ask for.
     *
     * @return array{0: array<string, array<string, mixed>>, 1: array<int, true>}  wanted assignments by "enrollment:round", and the
     *                                                                              enrollments whose result is STALE (left as they are until recomputed)
     */
    private function desired(int $branchId, int $yearId): array
    {
        $results = EnrollmentResult::withoutGlobalScopes()->importVisible()->where('branch_id', $branchId)->where('academic_year_id', $yearId)
            ->whereIn('round', [EnrollmentResult::ROUND_FIRST, EnrollmentResult::ROUND_SECOND, EnrollmentResult::ROUND_SPECIAL])
            ->orderBy('id')->get();
        $undecided = [];
        $want = [];
        foreach ($results as $r) {
            if ($r->state === EnrollmentResult::STATE_STALE) {
                $undecided[(int) $r->enrollment_id] = true;
            }
        }

        $subjects = $this->failedSubjects($results->pluck('id', 'enrollment_id')->keys()->all(), $yearId);
        foreach ($results as $r) {
            $enrollmentId = (int) $r->enrollment_id;
            if (isset($undecided[$enrollmentId])) {
                continue;
            }
            if ($r->round === EnrollmentResult::ROUND_FIRST && isset(self::ROUND_OF_OUTCOME[$r->outcome])) {
                $list = $subjects[$enrollmentId][EnrollmentResult::ROUND_FIRST] ?? [];
                if ($list === []) {
                    continue;
                }
                $round = self::ROUND_OF_OUTCOME[$r->outcome];
                $excused = in_array($r->detail['reasons'][0] ?? null, ['EXCUSED_TO_SECOND_ROUND', 'EXCUSED_TO_SPECIAL_EXAM'], true);
                $want[$enrollmentId . ':' . $round] = [
                    'enrollment_id' => $enrollmentId, 'round' => $round, 'source_result_id' => (int) $r->id, 'subjects' => $list,
                    'reason' => $excused ? RoundAssignment::REASON_EXCUSED_ABSENCE : RoundAssignment::REASON_FAILED,
                ];
            } elseif ($r->round !== EnrollmentResult::ROUND_FIRST && $r->outcome === EnrollmentResult::OUTCOME_REPEAT) {
                $policy = $this->policyOfResult((int) $r->id, $yearId);
                $list = $subjects[$enrollmentId][$r->round] ?? [];
                $max = $policy?->supplementaryMaxSubjects();
                if ($policy === null || ! $policy->supplementaryEnabled() || $list === [] || ($max !== null && count($list) > $max)) {
                    continue;
                }
                $want[$enrollmentId . ':' . RoundAssignment::ROUND_SUPPLEMENTARY] = [
                    'enrollment_id' => $enrollmentId, 'round' => RoundAssignment::ROUND_SUPPLEMENTARY, 'source_result_id' => (int) $r->id,
                    'reason' => RoundAssignment::REASON_POLICY_SUPPLEMENTARY, 'subjects' => $list,
                ];
            }
        }

        return [$want, $undecided];
    }

    /**
     * Subjects to sit again per enrollment and round, from the stored subject results.
     *
     * @param  int[]  $enrollmentIds
     * @return array<int, array<string, int[]>>
     */
    private function failedSubjects(array $enrollmentIds, int $yearId): array
    {
        $out = [];
        foreach (array_chunk($enrollmentIds, 400) as $chunk) {
            $rows = SubjectResult::withoutGlobalScopes()->importVisible()->whereIn('enrollment_id', $chunk)->whereIn('round', [EnrollmentResult::ROUND_FIRST, EnrollmentResult::ROUND_SECOND, EnrollmentResult::ROUND_SPECIAL])
                ->whereIn('outcome', self::RESIT_OUTCOMES)->orderBy('subject_id')->get(['enrollment_id', 'subject_id', 'round']);
            foreach ($rows as $r) {
                $out[(int) $r->enrollment_id][$r->round][] = (int) $r->subject_id;
            }
        }

        return $out;
    }

    /** The year policy the result was judged by (its own rule-set version), null when that version cannot be read. */
    private function policyOfResult(?int $resultId, int $yearId): ?YearPolicyReader
    {
        $versionId = $resultId === null ? null : EnrollmentResult::withoutGlobalScopes()->whereKey($resultId)->value('rule_set_version_id');
        $key = (int) ($versionId ?? 0);
        if (! array_key_exists($key, $this->policies)) {
            try {
                $version = $versionId === null ? $this->rules->effectiveVersion($yearId) : RuleSetVersion::find($versionId);
                $this->policies[$key] = $version === null ? null : new YearPolicyReader($this->rules->snapshotOf($version)->policy);
            } catch (\Throwable) {
                $this->policies[$key] = null;
            }
        }

        return $this->policies[$key];
    }

    /** @param  int[]  $subjects */
    private function writeSubjects(int $assignmentId, array $subjects, bool $replace = false): void
    {
        if ($replace) {
            DB::table('round_assignment_subjects')->where('round_assignment_id', $assignmentId)->delete(); // a proposal's subject list, not a recorded decision
        }
        $now = now();
        DB::table('round_assignment_subjects')->insert(array_map(
            fn (int $s) => ['round_assignment_id' => $assignmentId, 'subject_id' => $s, 'created_at' => $now, 'updated_at' => $now],
            $subjects,
        ));
    }

    /**
     * @param  ?array<string, mixed>  $old
     * @param  int[]  $subjects
     */
    private function assigned(RoundAssignment $row, ?array $old, array $subjects, string $description): AuditRecord
    {
        return new AuditRecord(
            eventType: 'ROUND_ASSIGNED', entityType: 'round_assignment', entityId: $row->id, old: $old,
            new: ['status' => $row->status, 'reason' => $row->reason, 'subjects' => $subjects], branchId: (int) $row->branch_id,
            description: $description,
            payload: ['enrollment_id' => (int) $row->enrollment_id, 'round' => $row->round, 'academic_year_id' => (int) $row->academic_year_id, 'action' => 'PROPOSED'],
        );
    }
}
