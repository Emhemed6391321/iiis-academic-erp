<?php

namespace Tests\Feature\Academic;

use App\Models\OperationalWindow;
use App\Services\Academic\AcademicYearLifecycleService;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;

/** 2.18.0: years that already own P1_COURSEWORK / P2_COURSEWORK windows get P1_EXAM / P2_EXAM beside them, once. */
class PeriodExamWindowsMigrationTest extends AcademicTestCase
{
    private int $yearId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->superAdmin());
        $this->yearId = app(AcademicYearLifecycleService::class)->create([
            'code' => '2031-2032', 'name' => 'عام 2031-2032', 'start_date' => '2031-09-01', 'end_date' => '2032-06-30',
        ])->id;
    }

    private function migrate(): void
    {
        (require database_path('migrations/2027_02_19_000001_add_period_exam_assessment_periods.php'))->up();
    }

    private function row(string $key): ?object
    {
        return DB::table('operational_windows')->where('academic_year_id', $this->yearId)->where('period_key', $key)->first();
    }

    public function test_the_exam_periods_are_added_beside_their_siblings_and_the_run_is_idempotent(): void
    {
        // a year as it was before this release: no exam windows, old numbering
        DB::table('operational_windows')->where('academic_year_id', $this->yearId)->whereIn('period_key', ['P1_EXAM', 'P2_EXAM'])->delete();
        $start = now()->subDay()->startOfSecond();
        $end = now()->addDays(5)->startOfSecond();
        DB::table('operational_windows')->where('academic_year_id', $this->yearId)->where('period_key', 'P1_COURSEWORK')
            ->update(['is_active' => true, 'start_at' => $start, 'end_at' => $end, 'level_scope' => 'L3', 'sort_order' => 99]);
        $this->assertNull($this->row('P1_EXAM'));

        $this->migrate();

        $sibling = $this->row('P1_COURSEWORK');
        $added = $this->row('P1_EXAM');
        $this->assertNotNull($added);
        $this->assertNotNull($this->row('P2_EXAM'));
        $this->assertSame('L3', $added->level_scope);
        $this->assertEquals((bool) $sibling->is_active, (bool) $added->is_active);
        $this->assertTrue((bool) $added->is_active);
        $this->assertSame($sibling->start_at, $added->start_at);
        $this->assertSame($sibling->end_at, $added->end_at);
        $this->assertSame('P1_EXAM', $added->window_type);
        $this->assertNotSame('', (string) $added->title);

        $order = OperationalWindow::where('academic_year_id', $this->yearId)->orderBy('sort_order')->pluck('period_key')->all();
        $this->assertSame(OperationalWindow::PERIOD_KEYS, $order);
        $this->assertSame(range(1, 12), OperationalWindow::where('academic_year_id', $this->yearId)->orderBy('sort_order')->pluck('sort_order')->map(fn ($n) => (int) $n)->all());

        $before = DB::table('operational_windows')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $this->migrate();
        $this->assertSame($before, DB::table('operational_windows')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'a second run changes nothing');
    }
}
