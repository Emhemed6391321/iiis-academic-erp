<?php

namespace Tests\Feature\Reports;

use App\Models\Results\ResultRelease;
use Illuminate\Support\Facades\DB;

/**
 * T041 (US8): the heavy report queries are answered through the planned indexes, never by scanning a source table.
 * SQLite-specific by design (EXPLAIN QUERY PLAN lives only in this helper, never in application code); the PostgreSQL
 * equivalent is checked with EXPLAIN on the target database when the engine changes (research D14).
 */
class IndexUsageTest extends ReportsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('EXPLAIN QUERY PLAN is SQLite-only.');
        }
        [$s1] = $this->subjectIds(1);
        foreach ([$this->branchA, $this->branchB] as $b) {
            $this->makeResult($b, ['stat' => 'PASSED', 'subjects' => [$s1 => 'PASS']]);
            $this->makeResult($b, ['stat' => 'FAILED', 'subjects' => [$s1 => 'FAIL']]);
            $this->release($b, ResultRelease::STATE_CENTRAL_APPROVED);
        }
        $this->rebuildAll();
    }

    /** @return list<string> plan details of every query that touched $table while $run executed */
    private function plans(callable $run, string $table): array
    {
        $captured = [];
        DB::listen(function ($q) use (&$captured, $table): void {
            if (preg_match('/\bfrom\s+"?' . $table . '"?\b/i', $q->sql) && str_starts_with(strtolower(ltrim($q->sql)), 'select')) {
                $captured[] = [$q->sql, $q->bindings];
            }
        });
        $run();
        $plans = [];
        foreach ($captured as [$sql, $bindings]) {
            foreach (DB::select('EXPLAIN QUERY PLAN ' . $sql, $bindings) as $row) {
                $plans[] = (string) $row->detail;
            }
        }

        return $plans;
    }

    private function assertIndexed(array $plans, string $table, string $what): void
    {
        $mine = array_values(array_filter($plans, fn ($p) => str_contains($p, $table)));
        $this->assertNotEmpty($mine, "{$what}: no plan line mentions {$table}");
        foreach ($mine as $line) {
            $this->assertStringNotContainsString('SCAN ' . $table, $line, "{$what} scans {$table}: {$line}");
            $this->assertStringContainsString('INDEX', $line, "{$what}: {$line}");
        }
    }

    public function test_the_comparison_report_uses_the_aggregate_indexes(): void
    {
        $plans = $this->plans(fn () => $this->actingAs($this->hq())->getJson('/api/v1/reports/comparison/branches?academic_year_id=' . $this->yearId)->assertOk(), 'result_aggregates');

        $this->assertIndexed($plans, 'result_aggregates', 'comparison');
    }

    public function test_the_subject_report_uses_the_subject_aggregate_indexes(): void
    {
        $plans = $this->plans(fn () => $this->actingAs($this->hq())->getJson('/api/v1/reports/subjects?academic_year_id=' . $this->yearId)->assertOk(), 'subject_result_aggregates');

        $this->assertIndexed($plans, 'subject_result_aggregates', 'subjects');
    }

    public function test_the_passed_list_and_top_students_use_the_result_source_indexes(): void
    {
        $q = '?academic_year_id=' . $this->yearId . '&branch_id=' . $this->branchA->id . '&round=FIRST';
        foreach (['lists/passed', 'top-students'] as $path) {
            $plans = $this->plans(fn () => $this->actingAs($this->hq())->getJson('/api/v1/reports/' . $path . $q)->assertOk(), 'enrollment_results');

            $this->assertIndexed($plans, 'enrollment_results', $path);
        }
    }
}
