<?php

namespace App\Domain\Rules\Snapshot;

use App\Domain\Rules\Support\Decimal;

/** One period of a subject (semester, period or the final exam). Caps are hundredths or null when not capped. */
final readonly class TermRule
{
    /** A periodic assessment of grade 3: its coursework and its exam both count inside the year coursework. */
    public const KIND_PERIOD = 'PERIOD';

    public function __construct(
        public string $key,
        public string $kind,
        public string $label,
        public ?int $maxCoursework,
        public ?int $maxExam,
        public ?int $minTotal,
        public ?int $minExam,
    ) {}

    /** @param array<string, mixed> $raw */
    public static function fromArray(array $raw): self
    {
        return new self(
            key: (string) $raw['key'],
            kind: (string) ($raw['kind'] ?? 'PERIOD'),
            label: (string) ($raw['label'] ?? ''),
            maxCoursework: Decimal::fromNullable($raw['max_coursework'] ?? null),
            maxExam: Decimal::fromNullable($raw['max_exam'] ?? null),
            minTotal: Decimal::fromNullable($raw['min_total'] ?? null),
            minExam: Decimal::fromNullable($raw['min_exam'] ?? null),
        );
    }
}
