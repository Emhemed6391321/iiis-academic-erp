<?php

namespace App\Domain\Rules\Result;

/** One explained decision. Params are integers in engine units (hundredths or basis points) so the trace is exact. */
final readonly class TraceStep
{
    /** @param array<string, int|string|bool|null> $params */
    public function __construct(
        public string $code,
        public ?int $subjectKey,
        public array $params,
        public string $messageAr,
    ) {}

    /** @return array{code: string, subject_key: ?int, params: array, message_ar: string} */
    public function toArray(): array
    {
        return ['code' => $this->code, 'subject_key' => $this->subjectKey, 'params' => $this->params, 'message_ar' => $this->messageAr];
    }
}
