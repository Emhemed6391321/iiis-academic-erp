<?php

namespace Tests\Feature\Reports;

use App\Models\Results\ResultRelease;
use Illuminate\Support\Facades\Route;
use Tests\Support\CountsWrites;
use Tests\Support\DbSnapshot;

/** T049 / SC-011: reports only READ academic data. A GET on any report route writes nothing at all, and the sources are touched only through the contract. */
class ReadOnlyGuaranteeTest extends ReportsTestCase
{
    use CountsWrites;

    private const ACADEMIC = [
        'students', 'student_enrollments', 'enrollment_results', 'subject_results', 'result_releases', 'mark_sheets', 'marks',
        'academic_years', 'branches', 'users', 'aggregate_slices', 'result_aggregates', 'subject_result_aggregates', 'report_settings',
        'report_runs', 'periodic_branch_reports', 'system_audit_trails',
    ];

    public function test_no_report_route_writes_anything_and_the_tables_are_byte_identical(): void
    {
        [$s1] = $this->subjectIds(1);
        $this->makeResult($this->branchA, ['subjects' => [$s1 => 'PASS']]);
        $this->makeResult($this->branchA, ['stat' => 'FAILED', 'subjects' => [$s1 => 'FAIL']]);
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);
        $this->rebuildAll();
        $hq = $this->hq();
        $before = DbSnapshot::capture(self::ACADEMIC);
        $this->startWriteCounter();
        $hit = 0;

        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/reports/') || ! in_array('GET', $route->methods(), true) || str_contains($route->uri(), '{')) {
                continue;
            }
            $this->actingAs($hq)->getJson('/' . $route->uri() . '?' . http_build_query([
                'academic_year_id' => $this->yearId, 'year_from' => $this->yearId, 'year_to' => $this->yearId,
                'branch_id' => $this->branchA->id, 'round' => 'FIRST', 'include_preliminary' => 1,
            ]));
            $hit++;
        }

        $this->assertGreaterThanOrEqual(8, $hit);
        $this->assertSame([], $this->writes(), 'a report read must not issue a single write statement');
        $this->assertSame([], DbSnapshot::changed($before, DbSnapshot::capture(self::ACADEMIC)));
    }

    public function test_queries_never_bypass_the_results_contract(): void
    {
        $forbidden = ['enrollment_results', 'subject_results', 'EnrollmentResult', 'SubjectResult', 'ResultRelease', 'result_releases'];
        foreach (glob(app_path('Services/Reports/Queries/*.php')) as $file) {
            $source = (string) file_get_contents($file);
            foreach ($forbidden as $word) {
                $this->assertStringNotContainsString($word, $source, basename($file) . ' must read results only through ResultsReadModel / aggregates');
            }
        }
        $this->assertNotSame([], glob(app_path('Services/Reports/Queries/*.php')));
    }
}
