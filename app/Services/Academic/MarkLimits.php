<?php

namespace App\Services\Academic;

/**
 * Limits of one mark component of a subject rule, in hundredths of a mark (the engine's unit).
 * max: the largest accepted value. min: the pass threshold of that component when the rule defines one, else null.
 */
final readonly class MarkLimits
{
    public function __construct(
        public int $max,
        public ?int $min = null,
    ) {}
}
