<?php

namespace Tests\Unit\Rules;

use App\Domain\Rules\Support\Rounding;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * T023 / G19 (informational): documents the intended difference from the legacy LibyanOfficialGradingEngine.
 * The legacy levels 1-2 minimum keeps 22.4 unrounded; the new engine rounds the exam minimum to whole marks
 * (NEAREST) so that 40% of 56 is 22. Rounding NONE reproduces the unrounded value on purpose.
 *
 */
#[Group('informational')]
final class LegacyEquivalenceDocTest extends TestCase
{
    public function test_exam_minimum_40_percent_of_56_is_22_when_rounded_and_22_40_when_not(): void
    {
        $rounded = Rounding::toWholeMarks(5600 * 4000 / 10000, 'NEAREST');
        $this->assertSame(2200, $rounded, 'NEAREST: 22.40 becomes 22');

        $unrounded = Rounding::toWholeMarks(2240, 'NONE');
        $this->assertSame(2240, $unrounded, 'NONE keeps 22.40 as the legacy engine did');
    }
}
