<?php

namespace App\Services\Academic;

use RuntimeException;

/** Thrown when an academic year has no PUBLISHED or FROZEN rule-set version (INTEGRATION 2 "Rule set resolution"). */
final class NoEffectiveRuleSet extends RuntimeException
{
    public function __construct(public readonly int $academicYearId)
    {
        parent::__construct("لا يوجد إصدار قواعد منشور للعام الدراسي رقم {$academicYearId}.");
    }
}
