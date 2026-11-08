<?php

namespace Tests\Feature\Reports;

use App\Contracts\Results\ResultsReadModel;
use App\Models\Branch;
use App\Models\Results\ResultRelease;
use Illuminate\Support\Facades\DB;

/** Rows voided by an import rollback (import_voided_at) never reach the reports (SC-002 / safety rule). */
class VoidedImportRowsTest extends ReportsTestCase
{
    public function test_a_voided_imported_enrollment_counts_nowhere_and_a_rollback_zeroes_the_aggregates(): void
    {
        $b = Branch::where('code', '01')->firstOrFail();
        $this->makeResult($b, ['stat' => 'PASSED', 'name' => 'باقٍ']);
        $gone = $this->makeResult($b, ['stat' => 'FAILED', 'name' => 'مُبطَل']);
        $this->release($b, ResultRelease::STATE_CENTRAL_APPROVED);
        $this->rebuildAll();
        $url = "/api/v1/reports/comparison/branches?academic_year_id={$this->yearId}";
        $this->assertSame(2, $this->actingAs($this->hq())->getJson($url)->json('data.totals.students'));

        // the rollback voids the ENROLLMENT row only (its results rows stay as they were)
        DB::table('student_enrollments')->where('id', $gone->id)->update(['import_voided_at' => now()]);
        $this->rebuildAll(); // a slice that only lost rows must be rebuilt (zeroed, not deleted)

        $d = $this->actingAs($this->hq())->getJson($url)->assertOk()->json('data');
        $this->assertSame(1, $d['totals']['students']);
        $this->assertSame(0, $d['totals']['failed']);
        $this->assertGreaterThan(0, DB::table('result_aggregates')->count(), 'aggregate rows are zeroed, never deleted');
        $this->assertSame(0, (int) DB::table('result_aggregates')->where('outcome', 'FAILED')->sum('students_count'));
        $failed = $this->actingAs($this->hq())->getJson("/api/v1/reports/lists/failed?academic_year_id={$this->yearId}&branch_id={$b->id}")->assertOk()->json('data');
        $this->assertSame(0, $failed['totals']['count']);
        $passed = $this->actingAs($this->hq())->getJson("/api/v1/reports/lists/passed?academic_year_id={$this->yearId}&branch_id={$b->id}")->json('data.rows');
        $this->assertStringNotContainsString('مُبطَل', json_encode($passed, JSON_UNESCAPED_UNICODE));
    }

    public function test_a_voided_enrollment_is_not_an_unapproved_candidate_in_the_approval_note(): void
    {
        $c = Branch::where('code', '03')->firstOrFail();
        $e = $this->makeResult($c, ['stat' => 'PASSED']);
        $this->makeResult($this->branchA, ['stat' => 'PASSED']);
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);
        $this->rebuildAll();
        $url = "/api/v1/reports/gender?academic_year_id={$this->yearId}";
        $this->assertContains($c->name, $this->actingAs($this->hq())->getJson($url)->json('data.meta.approval.unapproved_names'));

        DB::table('student_enrollments')->where('id', $e->id)->update(['import_voided_at' => now()]);
        \Illuminate\Support\Facades\Cache::flush(); // the cached payload (<= 10 min) would otherwise still carry the old note

        $this->assertNotContains($c->name, $this->actingAs($this->hq())->getJson($url)->json('data.meta.approval.unapproved_names'));
    }

    public function test_a_voided_result_is_outside_the_read_model_the_aggregates_and_the_lists(): void
    {
        $b = Branch::where('code', '01')->firstOrFail();
        $s1 = $this->subjectIds(1)[0];
        $keep = $this->makeResult($b, ['stat' => 'PASSED', 'subjects' => [$s1 => 'PASS']]);
        $void = $this->makeResult($b, ['stat' => 'FAILED', 'subjects' => [$s1 => 'FAIL']]);
        $this->release($b, ResultRelease::STATE_CENTRAL_APPROVED);
        DB::table('enrollment_results')->where('enrollment_id', $void->id)->update(['import_voided_at' => now()]);
        DB::table('subject_results')->where('enrollment_id', $void->id)->update(['import_voided_at' => now()]);

        $read = app(ResultsReadModel::class);
        $ids = collect(iterator_to_array($read->slice($this->yearId, $b->id, null, 'FIRST'), false))->pluck('enrollment_id')->all();
        $this->assertSame([$keep->id], $ids);
        $this->assertSame([], iterator_to_array($read->subjectRows($void->id, 'FIRST'), false));

        $this->rebuildAll();
        $d = $this->actingAs($this->hq())->getJson("/api/v1/reports/comparison/branches?academic_year_id={$this->yearId}")->assertOk()->json('data');
        $this->assertSame(1, $d['totals']['students']);
        $this->assertSame(0, $d['totals']['failed']);

        $list = $this->actingAs($this->hq())->getJson("/api/v1/reports/lists/failed?academic_year_id={$this->yearId}&branch_id={$b->id}")->assertOk()->json('data');
        $this->assertSame(0, $list['totals']['count']);
    }
}
