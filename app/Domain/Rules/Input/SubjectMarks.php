<?php

namespace App\Domain\Rules\Input;

use App\Domain\Rules\Support\Decimal;
use InvalidArgumentException;

/**
 * The marks of one student in one subject. Either a single total (total_only, e.g. the reference transcript)
 * or per-period coursework/exam. absence: NONE | EXCUSED | UNEXCUSED.
 */
final readonly class SubjectMarks
{
    public const ABSENCE_NONE = 'NONE';
    public const ABSENCE_EXCUSED = 'EXCUSED';
    public const ABSENCE_UNEXCUSED = 'UNEXCUSED';

    /** @param array<string, TermMarks> $terms */
    public function __construct(
        public int $subjectId,
        public array $terms,
        public ?int $totalOnly,
        public string $absence,
        public bool $cheating,
        public bool $exemptRequested,
        public bool $secondRoundResit = false,
        /** Second-round sitting of a subject the student was excused from in round one: judged as a first-round sitting, no second-round criteria. */
        public bool $secondRoundUncapped = false,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(int $subjectId, array $data): self
    {
        $absence = (string) ($data['absence'] ?? self::ABSENCE_NONE);
        if (! in_array($absence, [self::ABSENCE_NONE, self::ABSENCE_EXCUSED, self::ABSENCE_UNEXCUSED], true)) {
            throw new InvalidArgumentException("قيمة غياب غير صالحة: {$absence}");
        }

        $terms = [];
        foreach ($data['terms'] ?? [] as $key => $termRaw) {
            $terms[(string) $key] = TermMarks::fromArray((string) $key, $termRaw);
        }

        return new self(
            subjectId: $subjectId,
            terms: $terms,
            totalOnly: Decimal::fromNullable($data['total_only'] ?? null),
            absence: $absence,
            cheating: (bool) ($data['cheating'] ?? false),
            exemptRequested: (bool) ($data['exempt_requested'] ?? false),
            secondRoundResit: (bool) ($data['second_round_resit'] ?? false),
            secondRoundUncapped: (bool) ($data['second_round_uncapped'] ?? false),
        );
    }
}
