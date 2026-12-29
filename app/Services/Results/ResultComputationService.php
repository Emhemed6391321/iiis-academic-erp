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
use App\Domain\Rules\Snapshot\TermRule;
use App\Domain\Rules\Support\Decimal;
use App\Domain\Rules\Support\Rounding;
use App\Events\ResultsComputed;
use App\Models\Marks\Mark;
use App\Models\Results\EnrollmentResult;
use App\Models\Results\ResultRelease;
use App\Models\Results\RoundAssignment;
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
 *
 * Later rounds (SECOND, SPECIAL, SUPPLEMENTARY) judge the whole level again on the first-round marks, replacing the exam of every
 * subject the enrollment's CONFIRMED assignment sends to the round by the approved round mark (the coursework is kept). Each
 * computed later round also writes the consolidated FINAL row (enrollment and subjects) that the yearly rollover reads.
 */
class ResultComputationService
{
    public const ENGINE_VERSION = '1.0';

    public const CHUNK = 50;

    /** Rounds this service can compute (FINAL is written alongside a later round, never computed on its own). */
    public const SUPPORTED_ROUNDS = [
        EnrollmentResult::ROUND_FIRST, EnrollmentResult::ROUND_SECOND, EnrollmentResult::ROUND_SPECIAL, EnrollmentResult::ROUND_SUPPLEMENTARY,
    ];

    /** Later rounds in the order they can happen; a later round starts from the marks of the earlier ones. */
    private const LATER_ROUNDS = [EnrollmentResult::ROUND_SECOND, EnrollmentResult::ROUND_SPECIAL, EnrollmentResult::ROUND_SUPPLEMENTARY];

    /** The periods whose sheets hold a re-sit exam mark (it replaces the whole-year exam of the subject). */
    private const RESIT_PERIODS = ['SECOND_ROUND', 'SECOND_ROUND_DIPLOMA'];

    /** period_key => [rule term key, field]; the same mapping the 004 sheet preview uses. */
    public const TERM_OF_PERIOD = [
        'S1_COURSEWORK' => ['S1', 'coursework'], 'S1_EXAM' => ['S1', 'exam'],
        'S2_COURSEWORK' => ['S2', 'coursework'], 'S2_EXAM' => ['S2', 'exam'],
        'P1_COURSEWORK' => ['P1', 'coursework'], 'P2_COURSEWORK' => ['P2', 'coursework'],
        'P1_EXAM' => ['P1', 'exam'], 'P2_EXAM' => ['P2', 'exam'],
        'DIPLOMA_FINAL' => ['FINAL', 'exam'],
    ];

    /** Sheets of the exam of a periodic assessment (grade 3): year coursework, so a re-sit neither replaces nor stands for them. */
    private const PERIOD_EXAM_KEYS = ['P1_EXAM', 'P2_EXAM'];

    /** Annual statuses whose enrollment still has a result to compute (a transferred / suspended / dropped row does not). */
    public const COMPUTABLE_STATUSES = ['ENROLLED', 'PROMOTED', 'HELD_BACK', 'FAILED', 'GRADUATED'];

    public function __construct(
        private readonly RuleSetResolver $rules,
        private readonly MarkReader $marks,
        private readonly RuleEngine $engine,
        private readonly EnrollmentProgressionEvaluator $progression,
        private readonly ResultHistoryReader $history,
        private readonly StudentMarksViewBuilder $attendance,
        private readonly AuditLedger $audit,
        private readonly RoundAssignmentService $assignments,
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

        $resit = [];
        $excludedExams = [];
        if ($round === EnrollmentResult::ROUND_FIRST) {
            [$subjectInputs, $cells] = $this->gather($enrollment->id, $round, $rules, $exempt);
        } else {
            $resit = $this->assignments->confirmedSubjects((int) $enrollment->id, $round);
            if ($resit === []) {
                return new Incomplete((int) $enrollment->id, []); // not sent to this round (or not confirmed yet): nothing to compute
            }
            [$subjectInputs, $cells, $excludedExams] = $this->gatherLater($enrollment->id, $round, $rules, $exempt, $resit);
        }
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

        $hash = $this->inputsHash($snapshot, $type, $levelOrder, $round, $subjectInputs, $cells, $days, $exempt, $resit);

        return new Evaluation(
            enrollmentId: (int) $enrollment->id,
            branchId: (int) $enrollment->branch_id,
            academicYearId: (int) $enrollment->academic_year_id,
            round: $round,
            ruleSetVersionId: $snapshot->versionId,
            inputsHash: $hash,
            outcome: $year->outcome,
            enrollment: $this->enrollmentAttributes($level, $year->outcome, $year->consecutiveFails, $year->suggestions, $year->reasons, $levelOrder, $days),
            subjects: $this->subjectAttributes($level, $snapshot, $excludedExams),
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
            if (! $ruled[$subject]->hasCell($term, $field)) {
                continue; // a period this enrollment type has no part in (e.g. an Intisab first-semester exam entered before the rules said so)
            }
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
     * Input of a later round: the first-round marks of every subject, except that the exam of each subject sent to an earlier round
     * (and to this one) is replaced by the approved round mark; the coursework stays. A re-sit subject starts from a clean absence
     * state, so an absence of the first round never follows the student into the round that gives the second chance.
     * The round mark covers the whole-year exam, so it is spread over the exam terms of the rule in order, each up to its own
     * maximum (S1, then S2; the final exam of level 3 is a single term): the engine then sums the same exam it would sum for a
     * first-round entry, and its own term and subject caps and exam-minimum rule apply unchanged.
     *
     * @param  SubjectRuleSnapshot[]  $rules
     * @param  int[]  $resit  subjects of this round's confirmed assignment
     * M-13: the first-round exam of a re-sat subject is excluded from its total but kept; the third element maps subject id to it.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, array{status: string, value: ?float}>>, 2: array<int, array<string, mixed>>}
     */
    private function gatherLater(int $enrollmentId, string $round, array $rules, bool $exempt, array $resit): array
    {
        [$inputs, $cells] = $this->gather($enrollmentId, EnrollmentResult::ROUND_FIRST, $rules, $exempt);
        $excluded = [];
        $ruled = [];
        foreach ($rules as $rule) {
            $ruled[$rule->subjectId] = $rule;
        }

        $excusedResit = $round === EnrollmentResult::ROUND_SECOND ? ($this->assignments->excusedResitSubjects([$enrollmentId])[$enrollmentId] ?? []) : [];
        foreach (self::LATER_ROUNDS as $laterRound) {
            $subjects = $laterRound === $round ? $resit : $this->assignments->confirmedSubjects($enrollmentId, $laterRound);
            if ($subjects === []) {
                continue;
            }
            $roundMarks = [];
            foreach ($this->marks->approvedMarksFor($enrollmentId, $laterRound) as $row) {
                if (in_array($row['period_key'], self::RESIT_PERIODS, true) && in_array($row['subject_id'], $subjects, true) && isset($ruled[$row['subject_id']])) {
                    $roundMarks[$row['subject_id']] = $row;
                }
            }
            foreach ($subjects as $subject) {
                if (! isset($ruled[$subject]) || ($exempt && $ruled[$subject]->isExemptible)) {
                    continue;
                }
                if (isset($roundMarks[$subject])) {
                    $excluded[$subject] ??= $this->firstExamOf($inputs[$subject] ?? [], $ruled[$subject]);
                    $excluded[$subject]['replaced_by'] = $roundMarks[$subject]['status'] === Mark::VALUE && $roundMarks[$subject]['value'] !== null ? (int) round($roundMarks[$subject]['value'] * Decimal::MARK_SCALE) : null;
                    $excluded[$subject]['replaced_by_round'] = $laterRound;
                    $this->replaceExam($inputs, $cells, $ruled[$subject], $roundMarks[$subject], $laterRound === EnrollmentResult::ROUND_SECOND, $laterRound === $round && in_array($subject, $excusedResit, true));
                } elseif ($laterRound === $round) {
                    unset($cells[$subject]); // a re-sit subject without an approved round mark is missing, whatever the first round held
                }
            }
        }
        ksort($inputs);

        return [$inputs, $cells, $excluded];
    }

    /**
     * The first-round exam of a subject as the first round held it (sum of its exam terms), to be shown as excluded after a re-sit.
     *
     * @param  array<string, mixed>  $input  first-round engine input of the subject
     * @return array<string, mixed>
     */
    private function firstExamOf(array $input, SubjectRuleSnapshot $rule): array
    {
        $periodTerms = self::periodTermKeys($rule);
        $sum = null;
        foreach ($input['terms'] ?? [] as $term => $fields) {
            if (isset($fields['exam']) && ! in_array((string) $term, $periodTerms, true)) { // a period exam is year coursework, not the exam a re-sit replaces
                $sum = ($sum ?? 0) + $fields['exam'];
            }
        }
        $absence = $input['absence'] ?? SubjectMarks::ABSENCE_NONE;

        // same unit as the other detail figures (mark x Decimal::MARK_SCALE)
        return [
            'round' => EnrollmentResult::ROUND_FIRST, 'value' => $sum === null ? null : (int) round($sum * Decimal::MARK_SCALE), 'absence' => $absence === SubjectMarks::ABSENCE_NONE ? null : $absence,
            'cheating' => (bool) ($input['cheating'] ?? false), 'excluded' => true,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $inputs
     * @param  array<int, array<string, array{status: string, value: ?float}>>  $cells
     * @param  array{status: string, value: ?float}  $mark
     */
    private function replaceExam(array &$inputs, array &$cells, SubjectRuleSnapshot $rule, array $mark, bool $secondRoundResit = false, bool $uncapped = false): void
    {
        $subject = $rule->subjectId;
        $periodTerms = self::periodTermKeys($rule);
        $terms = [];
        foreach ($inputs[$subject]['terms'] ?? [] as $term => $fields) {
            if (isset($fields['coursework'])) {
                $terms[$term]['coursework'] = $fields['coursework'];
            }
            // the exam of a periodic assessment is year coursework: a re-sit never replaces it
            if (isset($fields['exam']) && in_array((string) $term, $periodTerms, true)) {
                $terms[$term]['exam'] = $fields['exam'];
            }
        }
        $input = ['terms' => $terms, 'absence' => SubjectMarks::ABSENCE_NONE, 'cheating' => false, 'second_round_resit' => $secondRoundResit && ! $uncapped];
        if ($uncapped) {
            $input['second_round_uncapped'] = true; // excused-absence sitting: judged as a first-round sitting
        }

        if ($mark['status'] === Mark::VALUE && $mark['value'] !== null) {
            $left = (int) round($mark['value'] * Decimal::MARK_SCALE);
            $examTerms = array_values(array_filter($rule->terms, fn ($t) => $t->kind !== TermRule::KIND_PERIOD && ($t->maxExam === null || $t->maxExam > 0)));
            foreach ($examTerms as $i => $term) {
                $part = $i === count($examTerms) - 1 ? $left : min($left, (int) $term->maxExam);
                $input['terms'][$term->key]['exam'] = $part / Decimal::MARK_SCALE;
                $left -= $part;
            }
        } elseif ($mark['status'] === Mark::ABSENT_UNEXCUSED) {
            $input['absence'] = SubjectMarks::ABSENCE_UNEXCUSED;
        } elseif ($mark['status'] === Mark::ABSENT_EXCUSED) {
            $input['absence'] = SubjectMarks::ABSENCE_EXCUSED;
        } elseif ($mark['status'] === Mark::CHEATING) {
            $input['cheating'] = true;
        }
        $inputs[$subject] = $input;

        // the round cell stands for every exam cell of the subject, so none of them counts as missing
        $own = array_filter($cells[$subject] ?? [], fn ($c, $period) => str_ends_with($period, '_COURSEWORK') || in_array($period, self::PERIOD_EXAM_KEYS, true), ARRAY_FILTER_USE_BOTH);
        foreach (self::TERM_OF_PERIOD as $period => [, $field]) {
            if ($field === 'exam' && ! in_array($period, self::PERIOD_EXAM_KEYS, true)) {
                $own[$period] = ['status' => $mark['status'], 'value' => $mark['value']];
            }
        }
        $cells[$subject] = $own;
    }

    /**
     * Subjects with a required (term, field) cell that is not approved yet. A cell is required when the rule term can hold a
     * mark in that field (a cap of 0 means the field does not exist for the enrollment type, e.g. Intisab coursework).
     *
     * @param  SubjectRuleSnapshot[]  $rules
     * @param  array<int, array<string, mixed>>  $cells
     * @return int[]
     */
    /** @return string[] keys of the rule terms that are periodic assessments */
    private static function periodTermKeys(SubjectRuleSnapshot $rule): array
    {
        return array_values(array_map(fn ($t) => $t->key, array_filter($rule->terms, fn ($t) => $t->kind === TermRule::KIND_PERIOD)));
    }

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
                foreach (['coursework', 'exam'] as $field) {
                    $period = $periodOf[$term->key][$field] ?? null;
                    if ($period !== null && $rule->hasCell($term->key, $field) && ! isset($have[$period])) {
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
    private function inputsHash(RuleSetSnapshot $snapshot, string $type, int $level, string $round, array $inputs, array $cells, array $days, bool $exempt, array $resit = []): string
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

        $payload = [
            'v' => 1, 'policy_hash' => $snapshot->contentHash, 'type' => $type, 'level' => $level, 'round' => $round,
            'marks' => $canonical, 'absence_days' => [$days['unexcused'], $days['excused']], 'exempt' => $exempt ? $exemptSubjects : [],
        ];
        if ($resit !== []) {
            sort($resit);
            $payload['resit'] = $resit; // a later round also depends on which subjects were sent to it
        }

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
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
    private function subjectAttributes(LevelResult $level, RuleSetSnapshot $snapshot, array $excludedExams = []): array
    {
        $out = [];
        foreach ($level->subjects as $s) {
            $detail = $s->toArray();
            if ($s->mark !== null && $s->max > 0) {
                $detail['percentage'] = Decimal::format(Rounding::basisPoints($s->mark, $s->max));
                $detail['grade_band'] = BandResolver::resolve($snapshot->policy, $s->mark, $s->max)?->key;
            }
            if (in_array('SECOND_ROUND_UNCAPPED', array_column($s->trace, 'code'), true)) {
                $detail['second_round_uncapped'] = true;
                $detail['second_round_uncapped_reason'] = 'EXCUSED_ABSENCE';
            }
            if (isset($excludedExams[$s->subjectKey])) {
                $detail['first_round_exam'] = $excludedExams[$s->subjectKey]; // M-13: recorded and displayed, never counted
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
            ->whereIn('annual_status', self::COMPUTABLE_STATUSES)->whereNull('voided_at')->whereNull('import_voided_at')
            // a later round concerns only the enrollments sent to it by a CONFIRMED assignment
            ->when($round !== EnrollmentResult::ROUND_FIRST, fn ($q) => $q->whereIn('id', RoundAssignment::withoutGlobalScopes()
                ->where('branch_id', $branchId)->where('academic_year_id', $yearId)->where('round', $round)
                ->where('status', RoundAssignment::STATUS_CONFIRMED)->select('enrollment_id')))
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
        $this->snapshotCache = $this->finalBranches = []; // a rule set may have been published since the previous call
        $computed = [];
        $incomplete = [];

        foreach (array_chunk(array_values($enrollmentIds), self::CHUNK) as $chunk) {
            $report = BusyRetry::run(fn () => DB::transaction(function () use ($chunk, $round, $snapshot, $keepApproval): array {
                $audits = [];
                $done = [];
                $open = [];
                $enrollments = StudentEnrollment::withoutGlobalScopes()->whereIn('id', $chunk)->get()->keyBy('id');
                $existing = EnrollmentResult::withoutGlobalScopes()->whereIn('enrollment_id', $chunk)->where('round', $round)->get()->keyBy('enrollment_id');
                // a later round is judged by the rule set the first round was judged by (Q-003b), unless a snapshot is given
                $firstRows = $round === EnrollmentResult::ROUND_FIRST ? collect()
                    : EnrollmentResult::withoutGlobalScopes()->whereIn('enrollment_id', $chunk)->where('round', EnrollmentResult::ROUND_FIRST)->get()->keyBy('enrollment_id');
                foreach ($chunk as $id) {
                    $enrollment = $enrollments[$id] ?? null;
                    if ($enrollment === null) {
                        continue;
                    }
                    $snap = $snapshot ?? $this->snapshotFor($enrollment, $existing[$id] ?? $firstRows[$id] ?? null);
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

    /** @var array<int, int[]> year => branches finally approved, read once per call like the snapshots */
    private array $finalBranches = [];

    /** A finally approved branch keeps the version it was judged by (Q-003b); every other result follows the version in force. */
    private function snapshotFor(StudentEnrollment $enrollment, ?EnrollmentResult $existing): RuleSetSnapshot
    {
        if ($existing?->rule_set_version_id !== null && $this->isFinal((int) $existing->branch_id, (int) $existing->academic_year_id)) {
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

    private function isFinal(int $branchId, int $yearId): bool
    {
        return in_array($branchId, $this->finalBranches[$yearId] ??= ResultRelease::finalBranchIds($yearId), true);
    }

    /**
     * Upserts the result rows of one evaluation and appends the audit records (old -> new). Unchanged inputs on a live row
     * write nothing, so recomputing is idempotent.
     *
     * A later round also writes the consolidated FINAL row (the round's verdict on every subject of the level, which is what the
     * rollover reads): the same evaluation stored under round FINAL, so the two can never disagree.
     *
     * @param  AuditRecord[]  $audits
     */
    private function persist(Evaluation $e, ?EnrollmentResult $existing, bool $keepApproval, array &$audits): void
    {
        $this->write($e, $existing, $keepApproval, $audits);
        if ($e->round === EnrollmentResult::ROUND_FIRST) {
            return;
        }

        $this->write($this->asFinal($e), EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $e->enrollmentId)->where('round', EnrollmentResult::ROUND_FINAL)->first(), $keepApproval, $audits);
    }

    private function asFinal(Evaluation $e): Evaluation
    {
        return new Evaluation(
            enrollmentId: $e->enrollmentId, branchId: $e->branchId, academicYearId: $e->academicYearId, round: EnrollmentResult::ROUND_FINAL,
            ruleSetVersionId: $e->ruleSetVersionId, inputsHash: $e->inputsHash, outcome: $e->outcome, enrollment: $e->enrollment,
            subjects: $e->subjects, consecutiveFails: $e->consecutiveFails, suggestions: $e->suggestions,
        );
    }

    /**
     * The first round is the enrollment's last round again (its later-round referrals were cancelled after a correction): an existing
     * FINAL row becomes the first round's verdict. Idempotent: a FINAL row already matching the first round is not written.
     *
     * @return bool whether the FINAL row changed
     */
    public function finalFromFirst(int $enrollmentId, bool $keepApproval = false): bool
    {
        return BusyRetry::run(fn () => DB::transaction(function () use ($enrollmentId, $keepApproval): bool {
            $final = EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $enrollmentId)->where('round', EnrollmentResult::ROUND_FINAL)->first();
            $enrollment = StudentEnrollment::withoutGlobalScopes()->find($enrollmentId);
            if ($final === null || $enrollment === null) {
                return false;
            }
            $this->snapshotCache = $this->finalBranches = [];
            $first = EnrollmentResult::withoutGlobalScopes()->where('enrollment_id', $enrollmentId)->where('round', EnrollmentResult::ROUND_FIRST)->first();
            $evaluation = $this->evaluate($enrollment, EnrollmentResult::ROUND_FIRST, $this->snapshotFor($enrollment, $first));
            if ($evaluation instanceof Incomplete) {
                return false;
            }
            $audits = [];
            $changed = $this->write($this->asFinal($evaluation), $final, $keepApproval, $audits);
            if ($changed && $keepApproval && $final->refresh()->state === EnrollmentResult::STATE_COMPUTED) { // a row the correction flagged STALE follows the approved first round
                $final->forceFill(['state' => EnrollmentResult::STATE_APPROVED])->save();
                $audits[] = new AuditRecord(
                    eventType: 'RESULT_RECOMPUTED', entityType: 'enrollment_result', entityId: $final->id,
                    old: ['state' => EnrollmentResult::STATE_COMPUTED], new: ['state' => EnrollmentResult::STATE_APPROVED], branchId: (int) $final->branch_id,
                    description: "النتيجة النهائية للقيد {$enrollmentId} تتبع نتيجة الدور الأول المعتمدة",
                    payload: ['enrollment_id' => $enrollmentId, 'round' => EnrollmentResult::ROUND_FINAL],
                );
                SubjectResult::withoutGlobalScopes()->where('enrollment_id', $enrollmentId)->where('round', EnrollmentResult::ROUND_FINAL)
                    ->update(['state' => SubjectResult::STATE_APPROVED]);
            }
            if ($audits !== []) {
                $this->audit->recordMany($audits, allowSystemActor: Auth::guest());
            }

            return $changed;
        }));
    }

    /** @param  AuditRecord[]  $audits  @return bool whether anything was written */
    private function write(Evaluation $e, ?EnrollmentResult $existing, bool $keepApproval, array &$audits): bool
    {
        $unchanged = $existing !== null
            && $existing->inputs_hash === $e->inputsHash
            && (int) $existing->rule_set_version_id === $e->ruleSetVersionId
            && in_array($existing->state, [EnrollmentResult::STATE_COMPUTED, EnrollmentResult::STATE_APPROVED], true);
        if ($unchanged) {
            return false;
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

        return true;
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
            $this->reopenReleases($rows, $enrollmentId, $subjectId);

            return $rows->count();
        }));
    }

    /** Owner decision 2026-11-21: a mark changed after approval/announcement means the release must be approved and announced again. */
    private function reopenReleases(\Illuminate\Support\Collection $rows, int $enrollmentId, ?int $subjectId): void
    {
        // a mark change driven by a decided appeal correction has its own flow (appeal -> recompute); it does not reopen the release
        $appealCorrection = $subjectId !== null && DB::table('appeal_subjects')
            ->join('appeals', 'appeals.id', '=', 'appeal_subjects.appeal_id')
            ->join('unlock_requests', 'unlock_requests.id', '=', 'appeal_subjects.unlock_request_id')
            ->where('appeals.enrollment_id', $enrollmentId)->where('appeal_subjects.subject_id', $subjectId)
            ->where('unlock_requests.status', 'APPROVED')->exists();
        if ($appealCorrection) {
            return;
        }
        foreach ($rows as $row) {
            $release = \App\Models\Results\ResultRelease::withoutGlobalScopes()
                ->where('branch_id', $row->branch_id)->where('academic_year_id', $row->academic_year_id)->where('round', $row->round)
                ->whereIn('state', [\App\Models\Results\ResultRelease::STATE_CENTRAL_APPROVED, \App\Models\Results\ResultRelease::STATE_ANNOUNCED])->first();
            if ($release === null) {
                continue;
            }
            $previous = $release->state;
            $number = $release->administrative_decision_id === null ? null
                : \App\Models\AdministrativeDecision::query()->whereKey($release->administrative_decision_id)->value('decision_number');
            $release->forceFill([
                'state' => \App\Models\Results\ResultRelease::STATE_NONE,
                'reopened_at' => now(), 'reopened_reason' => 'تعديل درجة بعد الاعتماد',
                'reopen_count' => (int) $release->reopen_count + 1, 'previous_decision_number' => $number,
            ])->save();
            $this->audit->record(new AuditRecord(
                eventType: 'RELEASE_REOPENED', entityType: 'result_release', entityId: $release->id,
                old: ['state' => $previous], new: ['state' => \App\Models\Results\ResultRelease::STATE_NONE],
                reason: 'تعديل درجة بعد الاعتماد', branchId: (int) $release->branch_id,
                description: "إعادة فتح نتائج {$release->round} للفرع بعد تعديل درجة",
                payload: ['enrollment_id' => $enrollmentId, 'subject_id' => $subjectId, 'previous_decision_number' => $number, 'round' => $release->round],
            ), allowSystemActor: Auth::guest());
            \App\Models\BranchNotice::notify((int) $release->branch_id, 'أُعيد فتح إعلان النتائج',
                'تغيّرت درجة بعد الاعتماد. أعد احتساب النتائج ثم اطلب الاعتماد المركزي من جديد.');
        }
    }
}
