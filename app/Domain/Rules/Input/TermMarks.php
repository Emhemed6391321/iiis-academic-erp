<?php

namespace App\Domain\Rules\Input;

use App\Domain\Rules\Support\Decimal;

/** Coursework and exam of one period, in hundredths; null when not entered. */
final readonly class TermMarks
{
    public function __construct(
        public string $termKey,
        public ?int $coursework,
        public ?int $exam,
    ) {}

    /** @param array<string, mixed> $raw */
    public static function fromArray(string $termKey, array $raw): self
    {
        return new self(
            termKey: $termKey,
            coursework: Decimal::fromNullable($raw['coursework'] ?? null),
            exam: Decimal::fromNullable($raw['exam'] ?? null),
        );
    }
}
