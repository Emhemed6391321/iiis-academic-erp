<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicYear;
use App\Models\OperationalWindow;
use App\Services\Academic\AcademicYearLifecycleService;
use App\Services\Academic\AssessmentPeriodService;
use App\Services\Academic\PeriodAvailabilityService;
use Carbon\Carbon;
use Tests\Support\AcademicTestCase;

/** Window times are the institute's wall-clock (Africa/Tripoli); "now" is compared in that zone, not UTC. */
class InstituteTimezoneWindowTest extends AcademicTestCase
{
    private AcademicYear $year;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->superAdmin());
        $this->year = app(AcademicYearLifecycleService::class)->create([
            'code' => '2031-2032', 'name' => 'عام 2031-2032', 'start_date' => '2031-09-01', 'end_date' => '2032-06-30',
        ]);
        OperationalWindow::where('academic_year_id', $this->year->id)->where('period_key', 'REGISTRATION')
            ->firstOrFail()->forceFill(['is_active' => true, 'start_at' => '2031-11-12 08:00:00', 'end_at' => '2031-11-12 16:00:00', 'level_scope' => 'ALL'])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function reason(string $utc): string
    {
        Carbon::setTestNow(Carbon::parse($utc, 'UTC'));

        return app(PeriodAvailabilityService::class)->check('REGISTRATION', 1, $this->year->id)['reason_code'];
    }

    public function test_window_follows_tripoli_wall_clock(): void
    {
        $this->assertSame('NOT_STARTED', $this->reason('2031-11-12 05:30:00'));
        $this->assertSame('OPEN', $this->reason('2031-11-12 06:30:00'));
        $this->assertSame('CLOSED', $this->reason('2031-11-12 14:30:00'));
    }

    public function test_save_with_explicit_offset_is_converted_to_institute_time(): void
    {
        $w = app(AssessmentPeriodService::class)->update($this->year, 'REGISTRATION', [
            'start_at' => '2031-11-12T06:00:00Z', 'end_at' => '2031-11-12T14:00:00+00:00',
        ]);
        $this->assertSame('2031-11-12 08:00:00', $w->start_at->format('Y-m-d H:i:s'));
        $this->assertSame('2031-11-12 16:00:00', $w->end_at->format('Y-m-d H:i:s'));
    }

    public function test_save_without_offset_is_kept_as_typed(): void
    {
        $w = app(AssessmentPeriodService::class)->update($this->year, 'REGISTRATION', [
            'start_at' => '2031-11-12T09:15', 'end_at' => '2031-11-12T17:00',
        ]);
        $this->assertSame('2031-11-12 09:15:00', $w->start_at->format('Y-m-d H:i:s'));
    }

    public function test_model_open_check_uses_institute_time(): void
    {
        Carbon::setTestNow(Carbon::parse('2031-11-12 05:30:00', 'UTC'));
        $this->assertFalse(OperationalWindow::forPeriod($this->year->id, 'REGISTRATION')->isOpenForBranch(1));
        Carbon::setTestNow(Carbon::parse('2031-11-12 06:30:00', 'UTC'));
        $this->assertTrue(OperationalWindow::forPeriod($this->year->id, 'REGISTRATION')->isOpenForBranch(1));
    }
}
