<?php

namespace App\Domain\Rules\Validation;

/** One finding of the validator. ERROR blocks publishing; WARNING does not (Q-003a). */
final readonly class Violation
{
    public const ERROR = 'ERROR';
    public const WARNING = 'WARNING';

    public function __construct(
        public string $severity,
        public string $path,
        public string $code,
        public string $messageAr,
    ) {}

    /** @return array{severity: string, path: string, code: string, message_ar: string} */
    public function toArray(): array
    {
        return ['severity' => $this->severity, 'path' => $this->path, 'code' => $this->code, 'message_ar' => $this->messageAr];
    }
}
