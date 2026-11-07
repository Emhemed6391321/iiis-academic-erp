<?php

namespace App\Domain\Rules\Result;

/** Verdict of one subject (contracts/rule-engine.md "SubjectResult"). All marks are hundredths. */
final readonly class SubjectResult
{
    public const PASS = 'PASS';
    public const FAIL = 'FAIL';
    public const ABSENT = 'ABSENT';
    public const EXEMPT = 'EXEMPT';
    public const CHEATING = 'CHEATING';
    public const INCOMPLETE = 'INCOMPLETE';

    /**
     * @param  string[]  $reasonCodes
     * @param  TraceStep[]  $trace
     * @param  array{total_raised: bool, exam_raised: bool, points: int}|null  $raiseDetail
     */
    public function __construct(
        public int $subjectKey,
        public ?int $officialCode,
        public string $name,
        public int $max,
        public int $min,
        public ?int $mark,
        public ?int $coursework,
        public ?int $exam,
        public ?int $examMinEffective,
        public bool $exempt,
        public bool $raised,
        public ?array $raiseDetail,
        public string $status,
        public array $reasonCodes,
        public array $trace,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'subject_key' => $this->subjectKey,
            'official_code' => $this->officialCode,
            'name' => $this->name,
            'max' => $this->max,
            'min' => $this->min,
            'mark' => $this->mark,
            'coursework' => $this->coursework,
            'exam' => $this->exam,
            'exam_min_effective' => $this->examMinEffective,
            'exempt' => $this->exempt,
            'raised' => $this->raised,
            'raise_detail' => $this->raiseDetail,
            'status' => $this->status,
            'reason_codes' => $this->reasonCodes,
            'trace' => array_map(fn (TraceStep $s) => $s->toArray(), $this->trace),
        ];
    }
}
