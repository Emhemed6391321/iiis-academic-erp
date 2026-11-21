<?php

namespace Tests\Unit;

use App\Services\Documents\Payloads\FirstSemesterVerdict;
use PHPUnit\Framework\TestCase;

class FirstSemesterVerdictTest extends TestCase
{
    public function test_forty_of_eighty_needs_twenty_in_the_semester(): void
    {
        $this->assertFalse(FirstSemesterVerdict::passes(1999, 8000, 4000, 4000));
        $this->assertTrue(FirstSemesterVerdict::passes(2000, 8000, 4000, 4000));
        $this->assertSame(2000, FirstSemesterVerdict::threshold(8000, 4000, 4000));
    }

    public function test_a_one_hour_subject_of_twenty_with_a_pass_mark_of_ten_needs_five_of_ten(): void
    {
        $this->assertFalse(FirstSemesterVerdict::passes(499, 2000, 1000, 1000));
        $this->assertTrue(FirstSemesterVerdict::passes(500, 2000, 1000, 1000));
    }

    public function test_a_fractional_share_is_exact(): void
    {
        // min 32 of 80 with a 40 semester max: 16 of 40
        $this->assertFalse(FirstSemesterVerdict::passes(1599, 8000, 3200, 4000));
        $this->assertTrue(FirstSemesterVerdict::passes(1600, 8000, 3200, 4000));
        $this->assertSame(1600, FirstSemesterVerdict::threshold(8000, 3200, 4000));
    }

    public function test_a_zero_maximum_never_passes(): void
    {
        $this->assertFalse(FirstSemesterVerdict::passes(100, 0, 0, 0));
    }
}
