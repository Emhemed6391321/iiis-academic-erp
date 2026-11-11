<?php

namespace Tests\Feature\Reports;

use App\Models\Results\ResultRelease;
use App\Models\Subject;
use Illuminate\Support\Facades\DB;

/** كشف درجات الفرع: the values are the engine's stored marks, ordered by name, gated like the neighbouring lists. */
class BranchMarksReportTest extends ReportsTestCase
{
    private function q(array $q = []): string
    {
        return http_build_query($q + ['academic_year_id' => $this->yearId, 'branch_id' => $this->branchA->id, 'round' => 'FIRST', 'study_level_id' => $this->level(1)->id]);
    }

    private function fetch(array $q = [], $user = null)
    {
        return $this->actingAs($user ?? $this->hq())->getJson('/api/v1/reports/lists/branch-marks?' . $this->q($q));
    }

    /** a result whose stored subject marks and total are set directly (the report only reads them) */
    private function sheetRow(string $name, array $marks, int $total, float $pct, string $stat = 'PASSED', $branch = null): void
    {
        $enrollment = $this->makeResult($branch ?? $this->branchA, ['name' => $name, 'stat' => $stat, 'pct' => $pct, 'subjects' => array_map(fn () => 'PASS', $marks)]);
        foreach ($marks as $subjectId => $hundredths) {
            DB::table('subject_results')->where('enrollment_id', $enrollment->id)->where('subject_id', $subjectId)
                ->update(['detail' => json_encode(['mark' => $hundredths])]);
        }
        $row = DB::table('enrollment_results')->where('enrollment_id', $enrollment->id)->first();
        DB::table('enrollment_results')->where('enrollment_id', $enrollment->id)->update(['detail' => json_encode(array_merge(json_decode($row->detail, true), ['total_mark' => $total]))]);
    }

    private function fixture(string $state = ResultRelease::STATE_CENTRAL_APPROVED): array
    {
        [$s1, $s2] = $this->subjectIds(2);
        $this->sheetRow('يوسف', [$s1 => 7550, $s2 => 6000], 13550, 67.75);
        $this->sheetRow('أحمد', [$s1 => 9000, $s2 => 8125], 17125, 85.62);
        $this->sheetRow('خالد', [$s1 => 2000, $s2 => 3000], 5000, 25.0, 'FAILED');
        $this->release($this->branchA, $state);

        return [$s1, $s2];
    }

    public function test_content_comes_from_the_stored_results_with_one_column_per_subject(): void
    {
        [$s1, $s2] = $this->fixture();

        $r = $this->fetch()->assertOk();

        $this->assertSame('كشف درجات الفرع', $r->json('data.title'));
        $keys = collect($r->json('data.columns'))->pluck('key')->all();
        $this->assertContains('s' . $s1, $keys);
        $this->assertContains('s' . $s2, $keys);
        $this->assertSame(['total', 'percentage', 'outcome'], array_slice($keys, -3));
        $ahmed = collect($r->json('data.rows'))->first(fn ($row) => str_starts_with($row['student_name'], 'أحمد'));
        $this->assertSame('90.00', $ahmed["s{$s1}"]);
        $this->assertSame('81.25', $ahmed["s{$s2}"]);
        $this->assertSame('171.25', $ahmed['total']);
        $this->assertEquals(85.62, $ahmed['percentage']);
        $this->assertSame(3, $r->json('data.pagination.total'));
        $this->assertSame($this->branchA->name, $r->json('data.meta.context.branch'));
    }

    public function test_every_subject_of_the_level_has_a_column(): void
    {
        $this->fixture();

        $keys = collect($this->fetch()->assertOk()->json('data.columns'))->pluck('key')->filter(fn ($k) => preg_match('/^s\d+$/', $k))->all();

        $this->assertGreaterThanOrEqual(Subject::query()->where('study_year_id', $this->level(1)->id)->where('is_active', true)->count(), count($keys));
    }

    public function test_rows_are_ordered_by_name(): void
    {
        $this->fixture();

        $names = collect($this->fetch()->assertOk()->json('data.rows'))->map(fn ($r) => explode(' ', $r['student_name'])[0])->all();

        $this->assertSame(['أحمد', 'خالد', 'يوسف'], $names);
    }

    public function test_same_name_falls_back_to_the_academic_number(): void
    {
        $this->sheetRow('سالم', [], 0, 50.0);
        $this->sheetRow('سالم', [], 0, 60.0);
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);

        $rows = $this->fetch()->assertOk()->json('data.rows');

        $this->assertCount(2, $rows);
        $this->assertSame(collect($rows)->sortBy(fn ($r) => [$r['student_name'], $r['academic_number']])->pluck('academic_number')->values()->all(), collect($rows)->pluck('academic_number')->all());
    }

    public function test_a_branch_user_sees_only_the_own_branch_and_a_foreign_branch_is_refused(): void
    {
        $this->fixture();
        $this->sheetRow('زياد', [], 0, 50.0, 'PASSED', $this->branchB);
        $this->release($this->branchB, ResultRelease::STATE_CENTRAL_APPROVED);
        $manager = $this->userWithRole('branch_manager', $this->branchA);

        $own = $this->fetch(['branch_id' => ''], $manager)->assertOk();
        $this->assertSame(3, $own->json('data.pagination.total'));
        $this->assertStringNotContainsString('زياد', $own->getContent());
        $this->fetch(['branch_id' => $this->branchB->id], $manager)->assertStatus(403);
        $this->assertSame(1, $this->fetch(['branch_id' => $this->branchB->id])->assertOk()->json('data.pagination.total'));
    }

    public function test_a_user_without_the_lists_permission_is_refused(): void
    {
        $this->fixture();

        $this->fetch([], $this->userWithRole('hq_it_office'))->assertStatus(403);
    }

    public function test_a_level_is_required(): void
    {
        $this->fixture();

        $this->fetch(['study_level_id' => ''])->assertStatus(422);
    }

    public function test_only_approved_results_unless_the_preliminary_option_is_chosen(): void
    {
        $this->fixture(ResultRelease::STATE_BRANCH_READY);

        $this->fetch()->assertStatus(422)->assertJsonPath('code', 'NOT_CENTRALLY_APPROVED');

        $r = $this->fetch(['include_preliminary' => 1], $this->superAdmin())->assertOk();
        $this->assertSame(3, $r->json('data.pagination.total'));
        $this->assertSame(['PRELIMINARY'], collect($r->json('data.rows'))->pluck('state')->unique()->values()->all());
        $this->assertTrue($r->json('data.meta.includes_preliminary'));
    }

    public function test_the_preliminary_option_needs_its_permission(): void
    {
        $this->fixture(ResultRelease::STATE_BRANCH_READY);

        $this->fetch(['include_preliminary' => 1], $this->userWithRole('branch_manager', $this->branchA))->assertStatus(403);
    }

    public function test_it_is_in_the_catalog_and_prints(): void
    {
        $this->fixture();

        $codes = collect($this->actingAs($this->hq())->getJson('/api/v1/reports/catalog')->json('data.reports'))->pluck('code')->all();
        $this->assertContains('lists.branch-marks', $codes);
        $this->actingAs($this->hq())->get('/api/v1/reports/lists.branch-marks/export?format=print&' . $this->q())->assertOk();
    }

    public function test_printing_the_sheet_is_audited_as_a_named_list(): void
    {
        $this->fixture();

        $this->actingAs($this->hq())->get('/api/v1/reports/lists.branch-marks/export?format=print&' . $this->q())->assertOk();

        $run = \App\Models\ReportRun::where('report_code', 'lists.branch-marks')->sole();
        $this->assertTrue($run->is_named_list);
        $this->assertSame('REPORT_NAMED_LIST_EXPORTED', DB::table('system_audit_trails')->where('id', $run->audit_entry_id)->value('event_type'));
    }

    public function test_long_sheets_are_paged(): void
    {
        $this->fixture();

        $r = $this->fetch(['per_page' => 2])->assertOk();

        $this->assertCount(2, $r->json('data.rows'));
        $this->assertSame(3, $r->json('data.pagination.total'));
        $this->assertSame(2, $r->json('data.pagination.last_page'));
        $this->assertSame(3, $this->fetch(['per_page' => 2, 'page' => 2])->json('data.rows.0.serial'));
    }
}
