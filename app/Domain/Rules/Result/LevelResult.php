<?php

namespace App\Domain\Rules\Result;

use App\Domain\Rules\Snapshot\GradeBand;
use App\Domain\Rules\Support\Decimal;

/** Year-level verdict of one student for one level, round and enrollment type (contracts/rule-engine.md). */
final readonly class LevelResult
{
    /**
     * @param  SubjectResult[]  $subjects
     * @param  int[]  $failedSubjectKeys
     * @param  array{unexcused: int, excused: int, limit: ?int, blocks_second_round: bool}  $absence
     * @param  string[]  $warnings
     * @param  TraceStep[]  $trace
     */
    public function __construct(
        public int $ruleSetVersionId,
        public string $contentHash,
        public int $level,
        public string $enrollmentType,
        public string $round,
        public array $subjects,
        public int $totalMark,
        public int $totalMax,
        public ?int $percentBp,
        public ?GradeBand $gradeBand,
        public bool $passedAllSubjects,
        public array $failedSubjectKeys,
        public array $absence,
        public bool $secondRoundEligible,
        public string $secondRoundReason,
        public string $outcome,
        public array $warnings,
        public array $trace,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'rule_set_version_id' => $this->ruleSetVersionId,
            'content_hash' => $this->contentHash,
            'level' => $this->level,
            'enrollment_type' => $this->enrollmentType,
            'round' => $this->round,
            'subjects' => array_map(fn (SubjectResult $s) => $s->toArray(), $this->subjects),
            'total_mark' => $this->totalMark,
            'total_max' => $this->totalMax,
            'percent_bp' => $this->percentBp,
            'percent_display' => $this->percentBp === null ? null : Decimal::format($this->percentBp),
            'grade_band' => $this->gradeBand?->toArray(),
            'passed_all_subjects' => $this->passedAllSubjects,
            'failed_subject_keys' => $this->failedSubjectKeys,
            'absence' => $this->absence,
            'second_round_eligibility' => ['eligible' => $this->secondRoundEligible, 'reason_code' => $this->secondRoundReason],
            'outcome' => $this->outcome,
            'warnings' => $this->warnings,
            'trace' => array_map(fn (TraceStep $s) => $s->toArray(), $this->trace),
        ];
    }
}
