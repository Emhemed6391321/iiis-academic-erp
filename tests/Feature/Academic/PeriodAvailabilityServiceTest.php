<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicYear;
use App\Models\OperationalWindow;
use App\Models\OperationalWindowException;
use App\Services\Academic\AcademicYearLifecycleService;
use App\Services\Academic\PeriodAvailabilityService;
use Carbon\Carbon;
use Tests\Support\AcademicTestCase;

/** T056 / INTEGRATION 2 / research R7: one availability query for the twelve periods, level scope and branch extensions. */
class PeriodAvailabilityServiceTest extends AcademicTestCase
{
    private AcademicYear $year;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->superAdmin());
        $this->year = app(AcademicYearLifecycleService::class)->create([
            'code' => '2031-2032', 'name' => 'عام 2031-2032', 'start_date' => '2031-09-01', 'end_date' => '2032-06-30',
        ]);
    }

    private function service(): PeriodAvailabilityService
    {
        return app(PeriodAvailabilityService::class);
    }

    private function window(string $key): OperationalWindow
    {
        return OperationalWindow::where('academic_year_id', $this->year->id)->where('period_key', $key)->firstOrFail();
    }

    private function open(string $key, ?string $scope = null): OperationalWindow
    {
        $w = $this->window($key);
        $w->forceFill(['is_active' => true, 'start_at' => now()->subDay(), 'end_at' => now()->addDay()] + ($scope ? ['level_scope' => $scope] : []))->save();

        return $w->fresh();
    }

    public function test_year_creation_provisions_the_twelve_disabled_periods(): void
    {
        $this->assertSame(OperationalWindow::PERIOD_KEYS, OperationalWindow::where('academic_year_id', $this->year->id)->orderBy('sort_order')->pluck('period_key')->all());
        $this->assertCount(12, OperationalWindow::PERIOD_KEYS);
        $this->assertSame(0, OperationalWindow::where('academic_year_id', $this->year->id)->where('is_active', true)->count());
    }

    public function test_every_key_is_closed_until_opened_then_open_then_closed_after_the_end(): void
    {
        foreach (OperationalWindow::PERIOD_KEYS as $key) {
            $this->assertFalse($this->service()->isOpen($key, $this->branchA->id, $this->year->id), "{$key} disabled");
            $this->open($key);
            $this->assertTrue($this->service()->isOpen($key, $this->branchA->id, $this->year->id), "{$key} open");
            $this->assertFalse($this->service()->isOpen($key, $this->branchA->id, $this->year->id, null, now()->addDays(3)), "{$key} after end");
            $this->assertFalse($this->service()->isOpen($key, $this->branchA->id, $this->year->id, null, now()->subDays(3)), "{$key} before start");
        }
    }

    public function test_unknown_key_or_unprovisioned_year_is_closed(): void
    {
        $this->assertFalse($this->service()->isOpen('NOT_A_KEY', $this->branchA->id, $this->year->id));
        $other = AcademicYear::where('code', '2018-2019')->firstOrFail();
        $this->assertFalse($this->service()->isOpen('S1_EXAM', $this->branchA->id, $other->id));
    }

    public function test_level_scope_all_l12_l3(): void
    {
        $this->open('S1_EXAM', 'ALL');
        foreach ([1, 2, 3, null] as $level) {
            $this->assertTrue($this->service()->isOpen('S1_EXAM', $this->branchA->id, $this->year->id, $level), 'ALL level ' . var_export($level, true));
        }

        $this->open('S1_EXAM', 'L12');
        $this->assertTrue($this->service()->isOpen('S1_EXAM', $this->branchA->id, $this->year->id, 1));
        $this->assertTrue($this->service()->isOpen('S1_EXAM', $this->branchA->id, $this->year->id, 2));
        $this->assertFalse($this->service()->isOpen('S1_EXAM', $this->branchA->id, $this->year->id, 3));

        $this->open('S1_EXAM', 'L3');
        $this->assertTrue($this->service()->isOpen('S1_EXAM', $this->branchA->id, $this->year->id, 3));
        $this->assertFalse($this->service()->isOpen('S1_EXAM', $this->branchA->id, $this->year->id, 1));
    }

    public function test_branch_extension_opens_only_that_branch_and_expires(): void
    {
        $w = $this->window('S2_EXAM');
        $w->forceFill(['is_active' => true, 'start_at' => now()->subDays(10), 'end_at' => now()->subDay()])->save();
        $this->assertFalse($this->service()->isOpen('S2_EXAM', $this->branchA->id, $this->year->id));

        $ext = OperationalWindowException::create([
            'window_id' => $w->id, 'branch_id' => $this->branchA->id, 'granted_by' => auth()->id(),
            'extended_until' => now()->addDays(3), 'reason' => 'تمديد لظرف طارئ بالفرع',
        ]);

        $this->assertTrue($this->service()->isOpen('S2_EXAM', $this->branchA->id, $this->year->id));
        $this->assertFalse($this->service()->isOpen('S2_EXAM', $this->branchB->id, $this->year->id), 'other branch stays closed');
        $this->assertFalse($this->service()->isOpen('S2_EXAM', $this->branchA->id, $this->year->id, null, now()->addDays(4)), 'extension expired');

        $ext->forceFill(['extended_until' => now()->subHour()])->save();
        $this->assertFalse($this->service()->isOpen('S2_EXAM', $this->branchA->id, $this->year->id), 'expired extension is closed');
    }

    public function test_a_change_is_visible_immediately_without_caching(): void
    {
        $started = microtime(true);
        $this->assertFalse($this->service()->isOpen('P1_COURSEWORK', $this->branchA->id, $this->year->id));
        $this->open('P1_COURSEWORK');
        $this->assertTrue($this->service()->isOpen('P1_COURSEWORK', $this->branchA->id, $this->year->id));
        $this->window('P1_COURSEWORK')->forceFill(['is_active' => false])->save();
        $this->assertFalse($this->service()->isOpen('P1_COURSEWORK', $this->branchA->id, $this->year->id));
        $this->assertLessThan(1.0, microtime(true) - $started);
    }

    public function test_check_reports_a_reason_code_and_the_closing_time(): void
    {
        $this->assertSame('DISABLED', $this->service()->check('S1_EXAM', $this->branchA->id, $this->year->id)['reason_code']);
        $w = $this->open('S1_EXAM');
        $result = $this->service()->check('S1_EXAM', $this->branchA->id, $this->year->id);
        $this->assertTrue($result['open']);
        $this->assertSame('OPEN', $result['reason_code']);
        $this->assertSame($w->end_at->format('Y-m-d\TH:i:s') . '+02:00', $result['until'], 'the browser must read the stored wall-clock time as Libya time');
        $this->assertSame('NOT_CONFIGURED', $this->service()->check('S1_EXAM', $this->branchA->id, 999999)['reason_code']);
    }
}
