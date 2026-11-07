<?php

namespace App\Domain\Rules\Result;

/** Collects the explanation steps of one evaluation, in the order the decisions were taken. */
final class Trace
{
    /** @var TraceStep[] */
    private array $steps = [];

    /** @param array<string, int|string|bool|null> $params */
    public function add(string $code, ?int $subjectKey, array $params, string $messageAr): void
    {
        $this->steps[] = new TraceStep($code, $subjectKey, $params, $messageAr);
    }

    /** @return TraceStep[] */
    public function steps(): array
    {
        return $this->steps;
    }
}
