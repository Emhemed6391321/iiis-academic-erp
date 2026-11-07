<?php

namespace App\Domain\Rules\Snapshot;

/** A grade band; its upper bound is implicit (next band's lower bound, or the top of the scale). */
final readonly class GradeBand
{
    public function __construct(
        public string $key,
        public string $label,
        public int $fromBp,
    ) {}

    /** @return array{key: string, label: string} */
    public function toArray(): array
    {
        return ['key' => $this->key, 'label' => $this->label];
    }
}
