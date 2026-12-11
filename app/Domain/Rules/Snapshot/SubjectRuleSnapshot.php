<?php

namespace App\Domain\Rules\Snapshot;

use App\Domain\Rules\Support\Decimal;

/**
 * One subject rule of one level and enrollment type, frozen in a rule-set snapshot.
 * Every mark value is hundredths; exam minimum percentage is basis points.
 */
final readonly class SubjectRuleSnapshot
{
    /** @param TermRule[] $terms */
    public function __construct(
        public int $level,
        public int $subjectId,
        public ?int $officialCode,
        public string $name,
        public string $enrollmentType,
        public int $sortOrder,
        public int $maxMark,
        public int $minMark,
        public int $maxCoursework,
        public int $maxExam,
        public string $examMinMode,
        public ?int $examMinPercentBp,
        public ?string $examMinRounding,
        public ?int $examMinValue,
        public bool $requireTotalMin,
        public bool $requireExamMin,
        public ?int $raisePoints,
        public string $raiseScope,
        public bool $raiseInSecondRound,
        public ?int $secondRoundMaxExam,
        public bool $isExemptible,
        public string $termScheme,
        public string $combineMethod,
        public array $terms,
        public ?int $maxPeriod = null,
        public ?int $secondRoundMinMark = null,
        public ?int $secondRoundExamMin = null,
    ) {}

    /**
     * The cap of one field ('coursework' or 'exam') of one term, in hundredths; null when the term or its cap is not set.
     * A cap of 0 means the field does not exist for this enrollment type (Intisab has no coursework and no first-semester exam).
     */
    public function capOf(string $termKey, string $field): ?int
    {
        foreach ($this->terms as $term) {
            if ($term->key === $termKey) {
                return $field === 'exam' ? $term->maxExam : $term->maxCoursework;
            }
        }

        return null;
    }

    /**
     * Whether a mark is entered for one field ('coursework' or 'exam') of one term. A cap of 0 never has a cell. An unset cap has one,
     * except the exam of a PERIOD term: a period holds an exam mark only when the rule gives it a cap (grade 3, set per subject).
     */
    public function hasCell(string $termKey, string $field): bool
    {
        foreach ($this->terms as $term) {
            if ($term->key === $termKey) {
                $cap = $field === 'exam' ? $term->maxExam : $term->maxCoursework;

                return $cap === null ? ! ($field === 'exam' && $term->kind === TermRule::KIND_PERIOD) : $cap > 0;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $raw */
    public static function fromArray(array $raw): self
    {
        $terms = array_map(fn (array $t) => TermRule::fromArray($t), $raw['terms'] ?? []);

        return new self(
            level: (int) $raw['level'],
            subjectId: (int) $raw['subject_id'],
            officialCode: isset($raw['official_code']) ? (int) $raw['official_code'] : null,
            name: (string) ($raw['name'] ?? ''),
            enrollmentType: (string) $raw['enrollment_type'],
            sortOrder: (int) ($raw['sort_order'] ?? 0),
            maxMark: Decimal::fromScalar($raw['max_mark']),
            minMark: Decimal::fromScalar($raw['min_mark']),
            maxCoursework: Decimal::fromScalar($raw['max_coursework']),
            maxExam: Decimal::fromScalar($raw['max_exam']),
            examMinMode: (string) ($raw['exam_min_mode'] ?? 'NONE'),
            examMinPercentBp: isset($raw['exam_min_percent_bp']) ? (int) $raw['exam_min_percent_bp'] : null,
            examMinRounding: isset($raw['exam_min_rounding']) ? (string) $raw['exam_min_rounding'] : null,
            examMinValue: Decimal::fromNullable($raw['exam_min_value'] ?? null),
            requireTotalMin: (bool) ($raw['require_total_min'] ?? true),
            requireExamMin: (bool) ($raw['require_exam_min'] ?? false),
            raisePoints: Decimal::fromNullable($raw['raise_points'] ?? null),
            raiseScope: (string) ($raw['raise_scope'] ?? 'NONE'),
            raiseInSecondRound: (bool) ($raw['raise_in_second_round'] ?? false),
            secondRoundMaxExam: Decimal::fromNullable($raw['second_round_max_exam'] ?? null),
            isExemptible: (bool) ($raw['is_exemptible'] ?? false),
            termScheme: (string) ($raw['term_scheme'] ?? 'SINGLE'),
            combineMethod: (string) ($raw['combine_method'] ?? 'SUM_TERMS'),
            terms: $terms,
            maxPeriod: Decimal::fromNullable($raw['max_period'] ?? null),
            secondRoundMinMark: Decimal::fromNullable($raw['second_round_min_mark'] ?? null),
            secondRoundExamMin: Decimal::fromNullable($raw['second_round_exam_min'] ?? null),
        );
    }
}
