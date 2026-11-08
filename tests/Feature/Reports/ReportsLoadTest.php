<?php

namespace Tests\Feature\Reports;

use Database\Seeders\dev\ReportsLoadSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * T044/T045 (US8). The full-scale run (23 branches x 10 years x 3 levels x 150 students x 12 subjects) is done on purpose with
 * `reports:bench --seed` against database/perf.sqlite (numbers in specs/008-reports-statistics/quickstart.md); this test proves the
 * seeder and the bench command work end to end at a small scale and that the heavy reports stay far inside their targets there.
 * Timings are not asserted on CI (shared runners). Run on purpose with: php artisan test --group=perf
 */
#[Group('perf')]
class ReportsLoadTest extends ReportsTestCase
{
    public function test_the_seeder_builds_the_requested_volume_and_the_bench_runs_within_the_targets(): void
    {
        $stats = (new ReportsLoadSeeder())->seed(branches: 3, years: 2, perLevel: 20, subjects: 4);

        $this->assertSame(3, $stats['branches']);
        $this->assertSame(3 * 2 * 3 * 20, $stats['enrollments']);
        $this->assertSame($stats['enrollments'] * 4, $stats['subject_rows']);
        $this->assertSame($stats['enrollments'], DB::table('enrollment_results')->where('source', 'COMPUTED')->where('state', 'APPROVED')->whereIn('academic_year_id', DB::table('academic_years')->where('code', 'like', 'PERF-%')->pluck('id'))->count());

        $this->superAdmin();
        $code = Artisan::call('reports:bench', ['--rebuild' => true]);
        $out = Artisan::output();

        $this->assertStringContainsString('peak memory', $out);
        $this->assertStringContainsString('comparison (all years x all branches)', $out);
        if (! (env('CI') || getenv('CI'))) {
            $this->assertSame(0, $code, $out);
            $this->assertStringNotContainsString('OVER CEILING', $out);
        }
        $this->assertTrue(DB::table('aggregate_slices')->where('status', 'OK')->exists());
    }

    public function test_the_bench_and_the_seeder_refuse_to_run_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->assertSame(1, Artisan::call('reports:bench', ['--seed' => true]));
        $this->expectException(\RuntimeException::class);
        (new ReportsLoadSeeder())->seed(1, 1, 1, 1);
    }
}
