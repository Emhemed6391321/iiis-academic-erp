<?php

namespace Tests\Feature\Academic;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** T034 / data-model 4.1 step 03: historical years 2015-2016 .. 2027-2028 (incl. the missing 2018-2019), insert-if-missing. */
class SeedHistoricalYearsTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2026_11_20_000003_seed_historical_academic_years.php');
    }

    public function test_missing_historical_years_are_present_and_flagged(): void
    {
        $codes = DB::table('academic_years')->where('is_historical', true)->orderBy('code')->pluck('code')->all();
        $this->assertContains('2015-2016', $codes);
        $this->assertContains('2018-2019', $codes, 'the year missing from the minutes table is added');
        $this->assertContains('2027-2028', $codes);
        $this->assertNotContains('2026-2027', $codes, 'the operational year is never seeded by the migration');
        $this->assertCount(12, $codes);
    }

    public function test_lifecycle_and_mirror_follow_the_historical_state(): void
    {
        $closed = DB::table('academic_years')->where('code', '2018-2019')->first();
        $this->assertSame('CLOSED', $closed->lifecycle);
        $this->assertSame(1, (int) $closed->is_locked);
        $this->assertSame(0, (int) $closed->is_current);
        $this->assertSame('LOCKED', $closed->status);
        $this->assertSame('2018-2019', $closed->label_gregorian);
        $this->assertSame('1440-1441', $closed->label_hijri);
        $this->assertSame(1, (int) $closed->label_hijri_is_proposed, 'proposed Hijri label is flagged');

        $future = DB::table('academic_years')->where('code', '2027-2028')->first();
        $this->assertSame('DRAFT', $future->lifecycle, 'future year is a draft');
        $this->assertSame('DRAFT', $future->status);
        $this->assertSame(0, (int) $future->is_locked);
    }

    public function test_existing_rows_are_not_modified_and_a_second_run_adds_nothing(): void
    {
        $old = DB::table('academic_years')->where('code', '2016-2017')->value('id');
        DB::table('subject_year_names')->where('academic_year_id', $old)->delete();
        DB::table('seat_number_patterns')->where('academic_year_id', $old)->delete(); // feature 004 default rows (restrict)
        DB::table('academic_year_grade_systems')->where('academic_year_id', $old)->delete();
        DB::table('academic_years')->where('id', $old)->delete();
        DB::table('academic_years')->insert([
            'code' => '2016-2017', 'name' => 'سنة محفوظة يدوياً', 'start_date' => '2016-09-01', 'end_date' => '2017-06-30',
            'is_current' => false, 'is_locked' => false, 'status' => 'DRAFT', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $before = DB::table('academic_years')->count();

        $this->migration()->up();

        $this->assertSame($before, DB::table('academic_years')->count(), 'second run adds 0 when the code exists');
        $this->assertSame('سنة محفوظة يدوياً', DB::table('academic_years')->where('code', '2016-2017')->value('name'));
        $this->assertSame(1, DB::table('academic_years')->where('code', '2016-2017')->count());
    }
}
