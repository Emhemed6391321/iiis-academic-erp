<?php

namespace App\Services\Results;

use App\Domain\Rules\Engine\BandResolver;
use App\Domain\Rules\Engine\RuleEngine;
use App\Domain\Rules\Input\EvaluationContext;
use App\Domain\Rules\Input\StudentMarks;
use App\Domain\Rules\Input\SubjectMarks;
use App\Domain\Rules\Result\LevelResult;
use App\Domain\Rules\Result\SubjectResult as EngineSubject;
use App\Domain\Rules\Snapshot\RuleSetSnapshot;
use App\Domain\Rules\Snapshot\SubjectRuleSnapshot;
use App\Domain\Rules\Support\Decimal;
use App\Domain\Rules\Support\Rounding;
use App\Events\ResultsComputed;
use App\Models\Marks\Mark;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\SubjectResult;
use App\Models\RuleSetVersion;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudyYear;
use App\Services\Academic\RuleSetResolver;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Marks\MarkReader;
use App\Services\Marks\StudentMarksViewBuilder;
use App\Services\Results\Dto\AbsenceFacts;
use App\Services\Results\Dto\ComputeReport;
use App\Services\Results\Dto\EnrollmentFacts;
use App\Services\Results\Dto\Evaluation;
use App\Services\Results\Dto\Incomplete;
use App\Support\Database\BusyRetry;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Derives results (Constitution V): approved 004 marks -> pure RuleEngine (003) -> EnrollmentProgressionEvaluator -> stored,
 * recomputable rows bound to a rule-set version and an inputs hash. Nobody types a result; nothing here decides pass/fail,
 * absence or eligibility itself (INTEGRATION 4.3).
 *
 *   evaluate()               pure read: builds the Evaluation (or says what is missing); used by compute and by recompute previews
 *   computeForEnrollment()   evaluate + upsert + audit old -> new, in one transaction
 *   computeBranch()          the same in chunks of 50 enrollments per IMMEDIATE transaction, one audit batch per chunk
 *
 * An enrollment with an unapproved or missing required cell gets NO final row (FR-002); it is reported as incomplete.
 * Only the FIRST round is computed in this phase; the other rounds arrive with the round-assignment work.
 */
class ResultComputationService
{
    public const ENGINE_VERSION = '1.0';

    public const CHUNK = 50;

    /** Rounds this service can compute today. */
    public const SUPPORTED_ROUNDS = [EnrollmentResult::ROUND_FIRST];

    /** period_key => [rule term key, field]; the same mapping the 004 sheet preview uses. */
    private const TERM_OF_PERIOD = [
        'S1_COURSEWORK' => ['S1', 'coursework'], 'S1_EXAM' => ['S1', 'exam'],
        'S2_COURSEWORK' => ['S2', 'coursework'], 'S2_EXAM' => ['S2', 'exam'],
        'P1_COURSEWORK' => ['P1', 'coursework'], 'P2_COURSEWORK' => ['P2', 'coursework'],
        'DIPLOMA_FINAL' => ['FINAL', 'exam'],
    ];

    /** Annual statuses whose enrollment still has a result to compute (a transferred / suspended / dropped row does not). */
    private const COMPUTABLE_STATUSES = ['ENROLLED', 'PROMOTED', 'HELD_BACK', 'FAILED', 'GRADUATED'];

    public function __construct(
        private readonly RuleSetResolver $rules,
        private readonly MarkReader $marks,
        private readonly RuleEngine $engine,
        private readonly EnrollmentProgressionEvaluator $progression,
        private readonly ResultHistoryReader $history,
        private readonly StudentMarksViewBuilder $attendance,
        private readonly AuditLedger $audit,
    ) {}

    public static function supports(string $round): bool
    {
        return in_array($round, self::SUPPORTED_ROUNDS, true);
    }

    // ------------------------------------------------------------------ evaluate (no writes)

    /**
     * @param  ?RuleSetSnapshot  $snapshot  the rule set to judge by; null = the effective version of the enrollment's own year
     *                                      (an old year is judged by its own rules, FR-004)
     */
    public function evaluate(StudentEnrollment $enrollment, string $round, ?RuleSetSnapshot $snapshot = null): Evaluation|Incomplete
    {
        if (! self::supports($round)) {
            throw new InvalidArgumentException("الدور {$round} لا يُحتسب بعد.");
        }
        $snapshot ??= $this->rules->effectiveFor((int) $enrollment->academic_year_id);

        $levelOrder = (int) StudyYear::query()->whereKey($enrollment->study_year_id)->value('level_order');
        $student = Student::withoutGlobalScopes()->find($enrollment->student_id);
        $exempt = (bool) ($student?->computer_exempt ?? false);
        $type = (string) $enrollment->enrollment_type;
        $rules = $snapshot->subjectRules($levelOrder, $type);

        [$subjectInputs, $cells] = $this->gather($enrollment->id, $round, $rules, $exempt);
        $missing = $this->missingSubjects($rules, $cells, $exempt);
        if ($missing !== []) {
            return new Incomplete((int) $enrollment->id, $missing);
        }

        // client decision M-2: the blocking absence limit is judged on attendance DAYS
        $days = $this->attendance->attendanceDays($enrollment);
        $level = $this->engine->evaluate($snapshot, StudentMarks::fromArray($subjectInputs), new EvaluationContext($levelOrder, $type, $round, $exempt, unexcusedAbsenceDays: $days['unexcused']));
        $undecided = array_values(array_map(
            fn (EngineSubject $s) => $s->subjectKey,
            array_filter($level->subjects, fn (EngineSubject $s) => $s->status === EngineSubject::INCOMPLETE),
        ));
        if ($undecided !== []) {
            return new Incomplete((int) $enrollment->id, $undecided);
        }

        $facts = new EnrollmentFacts(
            enrollmentId: (int) $enrollment->id, levelOrder: $levelOrder, enrollmentType: $type, annualStatus: (string) $enrollment->annual_status,
            isExceptionalYear: (bool) $enrollment->is_exceptional_year, previousResults: $this->history->previousResults($enrollment),
            absence: new AbsenceFacts($days['unexcused'], $days['excused']),
        );
        $year = $this->progression->evaluate($level, $facts, $snapshot->policy);
        if ($year === null) {
            return new Incomplete((int) $enrollment->id, []);
        }

        $hash = $this->inputsHash($snapshot, $type, $levelOrder, $round, $subjectInputs, $cells, $days, $exempt);

        return new Evaluation(
            enrollmentId: (int) $enrollment->id,
            branchId: (int) $enrollment->branch_id,
            academicYearId: (int) $enrollment->academic_year_id,
            round: $round,
            ruleSetVersionId: $snapshot->versionId,
            inputsHash: $hash,
            outcome: $year->outcome,
            enrollment: $this->enrollmentAttributes($level, $year->outcome, $year->consecutiveFails, $year->suggestions, $year->reasons, $levelOrder, $days),
            subjects: $this->subjectAttributes($level, $snapshot),
            consecutiveFails: $year->consecutiveFails,
            suggestions: $year->suggestions,
        );
    }

    /**
     * Raw marks of the enrollment as engine input, plus the set of (subject, period) cells that exist.
     *
     * @param  SubjectRuleSnapshot[]  $rules
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, array{status: string, value: ?float}>>}
     */
    private function gather(int $enrollmentId, string $round, array $rules, bool $exempt): array
    {
        $ruled = [];
        foreach ($rules as $rule) {
            $ruled[$rule->subjectId] = $rule;
        }

        $inputs = [];
        $cells = [];
        foreach ($this->marks->approvedMarksFor($enrollmentId, $round) as $row) {
            $subject = $row['subject_id'];
            if (! isset($ruled[$subject]) || ! isset(self::TERM_OF_PERIOD[$row['period_key']])) {
                continue; // a subject outside the level's rules, or a period no term owns, never reaches the engine
            }
            [$term, $field] = self::TERM_OF_PERIOD[$row['period_key']];
            $inputs[$subject] ??= ['terms' => [], 'absence' => SubjectMarks::ABSENCE_NONE, 'cheating' => false];
            $cells[$subject][$row['period_key']] = ['status' => $row['status'], 'value' => $row['value']];

            if ($row['status'] === Mark::VALUE && $row['value'] !== null) {
                $inputs[$subject]['terms'][$term][$field] = $row['value'];
            } elseif ($row['status'] === Mark::ABSENT_UNEXCUSED) {
                $inputs[$subject]['absence'] = SubjectMarks::ABSENCE_UNEXCUSED;
            } elseif ($row['status'] === Mark::ABSENT_EXCUSED && $inputs[$subject]['absence'] === SubjectMarks::ABSENCE_NONE) {
                $inputs[$subject]['absence'] = SubjectMarks::ABSENCE_EXCUSED;
            } elseif ($row['status'] === Mark::CHEATING) {
                $inputs[$subject]['cheating'] = true;
            }
        }

        // an exempt student carries no marks in an exemptible subject; the engine still needs the request to drop it from the total
        foreach ($ruled as $subject => $rule) {
            if ($exempt && $rule->isExemptible) {
                $inputs[$subject] = ['exempt_requested' => true];
                unset($cells[$subject]);
            }
        }
        ksort($inputs);

        return [$inputs, $cells];
    }

    /**
     * Subjects with a required (term, field) cell that is not approved yet. A cell is required when the rule term can hold a
     * mark in that field (a cap of 0 means the field does not exist for the enrollment type, e.g. Intisab coursework).
     *
     * @param  SubjectRuleSnapshot[]  $rules
     * @param  array<int, array<string, mixed>>  $cells
     * @return int[]
     */
    private function missingSubjects(array $rules, array $cells, bool $exempt): array
    {
        $periodOf = [];
        foreach (self::TERM_OF_PERIOD as $period => [$term, $field]) {
            $periodOf[$term][$field] = $period;
        }

        $missing = [];
        foreach ($rules as $rule) {
            if ($exempt && $rule->isExemptible) {
                continue;
            }
            $have = $cells[$rule->subjectId] ?? [];
            foreach ($rule->terms as $term) {
                foreach (['coursework' => $term->maxCoursework, 'exam' => $term->maxExam] as $field => $cap) {
                    $period = $periodOf[$term->key][$field] ?? null;
                    if ($period !== null && ($cap === null || $cap > 0) && ! isset($have[$period])) {
                        $missing[$rule->subjectId] = $rule->subjectId;
                    }
                }
            }
        }
        ksort($missing);

        return array_values($missing);
    }

    /**
     * SHA-256 of the canonical inputs: raw cells, absence counters, enrollment type, exemption and the rule snapshot hash.
     *
     * @param  array<int, array<string, mixed>>  $inputs
     * @param  array<int, array<string, array{status: string, value: ?float}>>  $cells
     * @param  array{unexcused: int, excused: int}  $days
     */
    private function inputsHash(RuleSetSnapshot $snapshot, string $type, int $level, string $round, array $inputs, array $cells, array $days, bool $exempt): string
    {
        $canonical = [];
        foreach ($cells as $subject => $byPeriod) {
            ksort($byPeriod);
            foreach ($byPeriod as $period => $cell) {
                $canonical[$subject][$period] = [$cell['status'], $cell['value'] === null ? null : number_format($cell['value'], 2, '.', '')];
            }
        }
        ksort($canonical);
        $exemptSubjects = array_keys(array_filter($inputs, fn (array $i) => ($i['exempt_requested'] ?? false) === true));

        return hash('sha256', json_encode([
            'v' => 1, 'policy_hash' => $snapshot->contentHash, 'type' => $type, 'level' => $level, 'round' => $round,
            'marks' => $canonical, 'absence_days' => [$days['unexcused'], $days['excused']], 'exempt' => $exempt ? $exemptSubjects : [],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array{unexcused: int, excused: int}  $days
     * @param  string[]  $suggestions
     * @param  string[]  $reasons
     * @return array<string, mixed>
     */
    private function enrollmentAttributes(LevelResult $level, string $outcome, int $consecutiveFails, array $suggestions, array $reasons, int $levelOrder, array $days): array
    {
        $counted = array_filter($level->subjects, fn (EngineSubject $s) => $s->status !== EngineSubject::EXEMPT);
        $allAbsent = $counted !== [] && count(array_filter($counted, fn (EngineSubject $s) => $s->status === EngineSubject::ABSENT)) === count($counted);
        $anyUnexcused = $allAbsent && array_filter($counted, fn (EngineSubject $s) => in_array('ABSENT_UNEXCUSED', $s->reasonCodes, true)) !== [];

        $detail = array_diff_key($level->toArray(), ['trace' => 1, 'subjects' => 1]) + [
            'level_order' => $levelOrder,
            // sum of the exam parts that were counted, in marks (statistics read it through the read model)
            'exam_total' => array_sum(array_map(fn (EngineSubject $s) => $s->exam ?? 0, $counted)) / Decimal::MARK_SCALE,
            'reasons' => $reasons,
            'consecutive_fails' => $consecutiveFails,
            'suggestions' => $suggestions,
            // all subjects absent: lets the read model tell ABSENT from FAILED without reading the subject rows
            'all_absent' => $allAbsent ? ($anyUnexcused ? 'UNEXCUSED' : 'EXCUSED') : null,
            'attendance_days' => $days,
        ];

        return [
            'outcome' => $outcome,
            'unexcused_absences' => $days['unexcused'],
            'percentage' => $level->percentBp === null ? null : number_format($level->percentBp / 100, 2, '.', ''),
            'grade_band' => $level->gradeBand?->key,
            'detail' => $detail,
            'missing_subjects' => null,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function subjectAttributes(LevelResult $level, RuleSetSnapshot $snapshot): array
    {
        $out = [];
        foreach ($level->subjects as $s) {
            $detail = $s->toArray();
            if ($s->mark !== null && $s->max > 0) {
                $detail['percentage'] = Decimal::format(Rounding::basisPoints($s->mark, $s->max));
                $detail['grade_band'] = BandResolver::resolve($snapshot->policy, $s->mark, $s->max)?->key;
            }
            $out[$s->subjectKey] = [
                'outcome' => match ($s->status) {
                    EngineSubject::PASS => SubjectResult::OUTCOME_PASS,
                    EngineSubject::ABSENT => SubjectResult::OUTCOME_ABSENT,
                    EngineSubject::EXEMPT => SubjectResult::OUTCOME_EXEMPT,
                    default => SubjectResult::OUTCOME_FAIL, // FAIL and CHEATING (zero mark)
                },
                'detail' => $detail,
            ];
        }

        return $out;
    }

    // ------------------------------------------------------------------ compute (writes)

    /**
     * @param  ?RuleSetSnapshot  $snapshot  null keeps the version the stored row is already bound to (no silent switch to a newer
     *                                      rule set, Q-003b), else the effective version of the enrollment's year
     */
    public function computeForEnrollment(int $enrollmentId, string $round, ?RuleSetSnapshot $snapshot = null): EnrollmentResult|Incomplete
    {
        $outcome = $this->computeMany([$enrollmentId], $round, $snapshot)->computed;
        if ($outcome !== []) {
            return EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $enrollmentId)->where('round', $round)->firstOrFail();
        }

        return new Incomplete($enrollmentId, $this->lastIncomplete[$enrollmentId] ?? []);
    }

    /** @var array<int, int[]> missing subjects of the last computeMany run, by enrollment (for computeForEnrollment) */
    private array $lastIncomplete = [];

    /** Whole branch of a year: chunks of CHUNK enrollments, one IMMEDIATE transaction and one audit batch per chunk. */
    public function computeBranch(int $branchId, int $yearId, string $round): ComputeReport
    {
        $ids = StudentEnrollment::withoutGlobalScopes()
            ->where('branch_id', $branchId)->where('academic_year_id', $yearId)
            ->whereIn('annual_status', self::COMPUTABLE_STATUSES)->whereNull('voided_at')
            ->orderBy('id')->pluck('id')->all();

        return $this->computeMany($ids, $round, null, $branchId, $yearId);
    }

    /**
     * @param  int[]  $enrollmentIds
     * @param  bool  $keepApproval  recompute runs keep an APPROVED row APPROVED (the run itself is the central decision)
     */
    public function computeMany(array $enrollmentIds, string $round, ?RuleSetSnapshot $snapshot = null, ?int $branchId = null, ?int $yearId = null, bool $keepApproval = false): ComputeReport
    {
        if (! self::supports($round)) {
            throw new InvalidArgumentException("الدور {$round} لا يُحتسب بعد.");
        }
        $this->lastIncomplete = [];
        $this->snapshotCache = []; // a rule set may have been published since the previous call
        $computed = [];
        $incomplete = [];

        foreach (array_chunk(array_values($enrollmentIds), self::CHUNK) as $chunk) {
            $report = BusyRetry::run(fn () => DB::transaction(function () use ($chunk, $round, $snapshot, $keepApproval): array {
                $audits = [];
                $done = [];
                $open = [];
                $enrollments = StudentEnrollment::withoutGlobalScopes()->whereIn('id', $chunk)->get()->keyBy('id');
                $existing = EnrollmentResult::withoutGlobalScopes()->whereIn('enrollment_id', $chunk)->where('round', $round)->get()->keyBy('enrollment_id');
                foreach ($chunk as $id) {
                    $enrollment = $enrollments[$id] ?? null;
                    if ($enrollment === null) {
                        continue;
                    }
                    $snap = $snapshot ?? $this->snapshotFor($enrollment, $existing[$id] ?? null);
                    $evaluation = $this->evaluate($enrollment, $round, $snap);
                    if ($evaluation instanceof Incomplete) {
                        $open[$id] = $evaluation;

                        continue;
                    }
                    $this->persist($evaluation, $existing[$id] ?? null, $keepApproval, $audits);
                    $done[$id] = $evaluation->outcome;
                }
                if ($audits !== []) {
                    $this->audit->recordMany($audits, allowSystemActor: Auth::guest());
                }

                return [$done, $open];
            }));
            [$done, $open] = $report;
            $computed += $done;
            foreach ($open as $id => $item) {
                $incomplete[] = $item;
                $this->lastIncomplete[$id] = $item->missingSubjects;
            }
        }

        if ($computed !== [] && $branchId !== null && $yearId !== null) {
            DB::afterCommit(fn () => event(new ResultsComputed($yearId, $branchId, $round, array_keys($computed))));
        }

        return new ComputeReport($computed, $incomplete);
    }

    /** @var array<string, RuleSetSnapshot> snapshots hydrated during this call (the hash check and hydration are not free), by "v<version>" / "y<year>" */
    private array $snapshotCache = [];

    /** A stored row keeps its version; a first computation uses the effective version of the enrollment's own year. */
    private function snapshotFor(StudentEnrollment $enrollment, ?EnrollmentResult $existing): RuleSetSnapshot
    {
        if ($existing?->rule_set_version_id !== null) {
            $key = 'v' . $existing->rule_set_version_id;
            if (isset($this->snapshotCache[$key])) {
                return $this->snapshotCache[$key];
            }
            $version = RuleSetVersion::find($existing->rule_set_version_id);
            if ($version !== null) {
                return $this->snapshotCache[$key] = $this->rules->snapshotOf($version);
            }
        }

        return $this->snapshotCache['y' . $enrollment->academic_year_id] ??= $this->rules->effectiveFor((int) $enrollment->academic_year_id);
    }

    /**
     * Upserts the result rows of one evaluation and appends the audit records (old -> new). Unchanged inputs on a live row
     * write nothing, so recomputing is idempotent.
     *
     * @param  AuditRecord[]  $audits
     */
    private function persist(Evaluation $e, ?EnrollmentResult $existing, bool $keepApproval, array &$audits): void
    {
        $unchanged = $existing !== null
            && $existing->inputs_hash === $e->inputsHash
            && (int) $existing->rule_set_version_id === $e->ruleSetVersionId
            && in_array($existing->state, [EnrollmentResult::STATE_COMPUTED, EnrollmentResult::STATE_APPROVED], true);
        if ($unchanged) {
            return;
        }

        $state = $existing !== null && $existing->state === EnrollmentResult::STATE_APPROVED && $keepApproval
            ? EnrollmentResult::STATE_APPROVED
            : EnrollmentResult::STATE_COMPUTED;
        $now = now();
        $old = $existing === null ? null : [
            'outcome' => $existing->outcome, 'state' => $existing->state, 'rule_set_version_id' => $existing->rule_set_version_id,
            'inputs_hash' => $existing->inputs_hash, 'percentage' => $existing->percentage,
        ];

        $row = $existing ?? new EnrollmentResult(['enrollment_id' => $e->enrollmentId, 'round' => $e->round, 'branch_id' => $e->branchId, 'academic_year_id' => $e->academicYearId]);
        $row->forceFill($e->enrollment + [
            'rule_set_version_id' => $e->ruleSetVersionId, 'engine_version' => self::ENGINE_VERSION, 'inputs_hash' => $e->inputsHash,
            'source' => EnrollmentResult::SOURCE_COMPUTED, 'state' => $state, 'computed_at' => $now,
        ])->save();

        $stored = SubjectResult::withoutGlobalScopes()->where('enrollment_id', $e->enrollmentId)->where('round', $e->round)->get()->keyBy('subject_id');
        foreach ($e->subjects as $subjectId => $attrs) {
            $sub = $stored[$subjectId] ?? new SubjectResult(['enrollment_id' => $e->enrollmentId, 'subject_id' => $subjectId, 'round' => $e->round, 'branch_id' => $e->branchId]);
            $sub->forceFill($attrs + [
                'rule_set_version_id' => $e->ruleSetVersionId, 'engine_version' => self::ENGINE_VERSION, 'inputs_hash' => $e->inputsHash,
                'source' => SubjectResult::SOURCE_COMPUTED, 'state' => $state === EnrollmentResult::STATE_APPROVED ? SubjectResult::STATE_APPROVED : SubjectResult::STATE_COMPUTED,
                'computed_at' => $now,
            ])->save();
        }

        $audits[] = new AuditRecord(
            eventType: $existing === null ? 'RESULT_COMPUTED' : 'RESULT_RECOMPUTED',
            entityType: 'enrollment_result',
            entityId: $row->id,
            old: $old,
            new: [
                'outcome' => $e->outcome, 'state' => $state, 'rule_set_version_id' => $e->ruleSetVersionId,
                'inputs_hash' => $e->inputsHash, 'percentage' => $row->percentage,
            ],
            branchId: $e->branchId,
            description: "احتساب نتيجة القيد {$e->enrollmentId} في الدور {$e->round}",
            payload: ['enrollment_id' => $e->enrollmentId, 'round' => $e->round, 'academic_year_id' => $e->academicYearId],
        );
    }

    // ------------------------------------------------------------------ staleness

    /**
     * A mark changed after its sheet was approved: the stored rows of that enrollment (the round's, and the consolidated FINAL
     * one) no longer reflect the marks. They keep their last values, flagged STALE, until they are recomputed.
     *
     * @return int number of enrollment-level rows flipped
     */
    public function markStale(int $enrollmentId, string $round, ?int $subjectId = null): int
    {
        return BusyRetry::run(fn () => DB::transaction(function () use ($enrollmentId, $round, $subjectId): int {
            $rows = EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $enrollmentId)
                ->whereIn('round', array_unique([$round, EnrollmentResult::ROUND_FINAL]))
                ->whereIn('state', [EnrollmentResult::STATE_COMPUTED, EnrollmentResult::STATE_APPROVED])->get();
            if ($rows->isEmpty()) {
                return 0;
            }

            $audits = [];
            foreach ($rows as $row) {
                $row->forceFill(['state' => EnrollmentResult::STATE_STALE])->save();
                $audits[] = new AuditRecord(
                    eventType: 'RESULT_STALE', entityType: 'enrollment_result', entityId: $row->id,
                    old: ['state' => $row->getOriginal('state')], new: ['state' => EnrollmentResult::STATE_STALE],
                    branchId: (int) $row->branch_id,
                    description: "نتيجة القيد {$enrollmentId} لم تعد مطابقة للدرجات بعد تعديل درجة معتمدة",
                    payload: ['enrollment_id' => $enrollmentId, 'round' => $row->round, 'subject_id' => $subjectId],
                );
            }
            SubjectResult::withoutGlobalScopes()->where('enrollment_id', $enrollmentId)
                ->whereIn('round', array_unique([$round, EnrollmentResult::ROUND_FINAL]))
                ->when($subjectId !== null, fn ($q) => $q->where('subject_id', $subjectId))
                ->whereIn('state', [SubjectResult::STATE_COMPUTED, SubjectResult::STATE_APPROVED])
                ->update(['state' => SubjectResult::STATE_STALE]);
            $this->audit->recordMany($audits, allowSystemActor: Auth::guest());

            return $rows->count();
        }));
    }
}
