<?php

namespace Tests\Feature\Academic;

use App\Models\RuleSetVersion;
use App\Services\Academic\EnrollmentBackfillService;
use App\Services\Academic\PeriodAvailabilityService;
use App\Services\Academic\RuleSetVersionService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\BuildsRuleSets;

/**
 * T124 / plan performance goals. Timings are meaningless on shared CI runners, so the class is skipped when CI is set.
 * Run on purpose with: php artisan test --group=performance
 */
#[Group('performance')]
class PerformanceBudgetTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;
    use BuildsRuleSets;

    protected function setUp(): void
    {
        parent::setUp();
        if (env('CI') || getenv('CI')) {
            $this->markTestSkipped('Performance budgets are not asserted on CI (shared runners).');
        }
        $this->clearStudents();
    }

    public function test_validate_and_publish_a_full_rule_set_under_two_seconds(): void
    {
        $this->actingAs($this->superAdmin());
        $service = app(RuleSetVersionService::class);
        $version = RuleSetVersion::findOrFail($this->draftFromFixture($this->yearId('2019-2020')));

        $started = microtime(true);
        $service->validate($version);
        $published = $service->publish($version);
        $elapsed = microtime(true) - $started;

        $this->assertSame('PUBLISHED', $published->status);
        $this->assertLessThan(2.0, $elapsed, sprintf('validate+publish took %.3f s (budget 2 s)', $elapsed));
    }

    public function test_availability_query_under_a_hundred_milliseconds(): void
    {
        $year = $this->currentYear();
        $service = app(PeriodAvailabilityService::class);
        $service->isOpen('S1_EXAM', $this->branchA->id, $year->id, 1); // warm the connection and caches

        $started = microtime(true);
        for ($i = 0; $i < 20; $i++) {
            $service->isOpen('S1_EXAM', $this->branchA->id, $year->id, 1);
        }
        $perCall = (microtime(true) - $started) / 20 * 1000;

        $this->assertLessThan(100.0, $perCall, sprintf('availability took %.2f ms per call (budget 100 ms)', $perCall));
    }

    public function test_backfill_runs_at_least_five_hundred_rows_per_second_in_batches_of_200(): void
    {
        $this->actingAs($this->superAdmin());
        $template = (array) DB::table('students')->where('id', $this->enrollStudent($this->branchA)->id)->first();
        DB::table('students')->delete();

        $rows = [];
        for ($i = 1; $i <= 1000; $i++) {
            $row = $template;
            unset($row['id']);
            $suffix = str_pad((string) $i, 6, '0', STR_PAD_LEFT);
            $row['national_id'] = '7' . str_pad($suffix, 11, '0', STR_PAD_LEFT);
            $row['academic_number'] = 'PERF-' . $suffix;
            $row['phone'] = '093' . str_pad($suffix, 7, '0', STR_PAD_LEFT);
            $row['guardian_phone'] = '094' . str_pad($suffix, 7, '0', STR_PAD_LEFT);
            $rows[] = $row;
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('students')->insert($chunk);
        }

        $started = microtime(true);
        $result = app(EnrollmentBackfillService::class)->run();
        $elapsed = microtime(true) - $started;

        $this->assertSame(1000, $result['created']);
        $this->assertSame(200, max($result['batch_sizes']));
        $rate = 1000 / max($elapsed, 0.001);
        $this->assertGreaterThanOrEqual(500, $rate, sprintf('backfill ran at %.0f rows/s (budget 500 rows/s)', $rate));
    }
}
