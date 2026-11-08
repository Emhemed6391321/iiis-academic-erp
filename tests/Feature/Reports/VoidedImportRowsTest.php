<?php

namespace Tests\Feature\Reports;

use App\Contracts\Results\ResultsReadModel;
use App\Models\Branch;
use App\Models\Results\ResultRelease;
use Illuminate\Support\Facades\DB;

/** Rows voided by an import rollback (import_voided_at) never reach the reports (SC-002 / safety rule). */
class VoidedImportRowsTest extends ReportsTestCase
{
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
