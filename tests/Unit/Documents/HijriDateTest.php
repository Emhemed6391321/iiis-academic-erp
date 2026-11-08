<?php

namespace Tests\Unit\Documents;

use App\Support\Documents\HijriDate;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

/** R10: Latin digits; the pure-PHP fallback is shifted by a configurable day offset to match the client sample. */
class HijriDateTest extends TestCase
{
    public function test_the_tabular_fallback_with_the_day_offset_matches_the_client_sample(): void
    {
        $date = Carbon::parse('2026-11-01', 'Africa/Tripoli');

        $this->assertSame('1448/05/20', HijriDate::tabular($date, 0));
        $this->assertSame('1448/05/21', HijriDate::tabular($date, 1), '21 Jumada I 1448 = 2026/11/01');
    }

    public function test_the_output_uses_latin_digits_only(): void
    {
        $this->assertMatchesRegularExpression('/^[0-9]{4}\/[0-9]{2}\/[0-9]{2}$/', HijriDate::tabular(Carbon::parse('2027-03-15', 'Africa/Tripoli'), 1));
    }
}
