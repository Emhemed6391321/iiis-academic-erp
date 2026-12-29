<?php

namespace Tests\Feature;

use App\Support\InstituteClock;
use Carbon\Carbon;
use Tests\TestCase;

class InstituteClockTest extends TestCase
{
    public function test_stored_moments_are_shown_by_the_libya_clock(): void
    {
        $at = Carbon::parse('2026-12-31 22:30:00', 'UTC');

        $this->assertSame('2027-01-01 00:30', InstituteClock::show($at));
        $this->assertSame('2027/01/01 00:30', InstituteClock::show($at->toIso8601String(), 'Y/m/d H:i'));
        $this->assertSame('2026-12-31 22:30', $at->format('Y-m-d H:i'), 'the stored value is not changed');
        $this->assertNull(InstituteClock::show(null));
    }

    public function test_window_times_keep_their_hour_in_the_browser_and_back(): void
    {
        $end = Carbon::parse('2026-12-31 14:00:00', 'UTC');

        $this->assertSame('2026-12-31T14:00:00+02:00', InstituteClock::iso($end));
        $this->assertSame('2026-12-31 14:00:00', InstituteClock::parse(InstituteClock::iso($end))->format('Y-m-d H:i:s'));
        $this->assertNull(InstituteClock::iso(null));
    }
}
