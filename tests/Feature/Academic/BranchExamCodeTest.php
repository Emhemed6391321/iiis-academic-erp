<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicReviewItem;
use App\Models\Branch;
use App\Services\Academic\BranchExamCodeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\AcademicTestCase;

/** T118 / research R9 / contracts/api.md "رموز الفروع": exam center codes 201..320 on branches.exam_center_code. */
class BranchExamCodeTest extends AcademicTestCase
{
    private function branch(string $code, string $name, string $city = 'ليبيا'): Branch
    {
        return Branch::create(['code' => $code, 'name' => $name, 'city' => $city, 'type' => 'branch']);
    }

    private function examCode(Branch $b): ?int
    {
        $v = DB::table('branches')->where('id', $b->id)->value('exam_center_code');

        return $v === null ? null : (int) $v;
    }

    public function test_data_file_has_the_23_official_rows_with_unique_codes_and_203_unused(): void
    {
        $rows = require database_path('data/academic/branch_exam_codes.php');
        $this->assertCount(23, $rows);
        $codes = array_column($rows, 'code');
        $this->assertCount(23, array_unique($codes));
        $this->assertNotContains(203, $codes);
        $byName = array_column($rows, 'code', 'name');
        $this->assertSame(201, $byName['الجفرة']);
        $this->assertSame(202, $byName['سبها']);
        $this->assertSame(204, $byName['أوباري']);
        $this->assertSame(320, $byName['عمر المختار']);
        foreach ($codes as $c) {
            $this->assertGreaterThanOrEqual(201, $c);
            $this->assertLessThanOrEqual(320, $c);
        }
    }

    public function test_column_is_nullable_and_branches_code_is_untouched_by_seed(): void
    {
        $this->assertTrue(Schema::hasColumn('branches', 'exam_center_code'));
        $a = $this->branch('X-JFR', 'المعهد التخصصي للدراسات الإسلامية - الجفرة');
        $strip = fn ($r) => collect((array) $r)->except('exam_center_code')->all();
        $before = DB::table('branches')->orderBy('id')->get()->map($strip)->all();

        app(BranchExamCodeService::class)->seed();

        $this->assertSame($before, DB::table('branches')->orderBy('id')->get()->map($strip)->all());
        $this->assertSame(201, $this->examCode($a));
        $this->assertSame('X-JFR', DB::table('branches')->where('id', $a->id)->value('code'));
    }

    public function test_seed_matches_only_one_to_one_normalized_names(): void
    {
        $exact = $this->branch('X-SBH', 'سَبهـا');          // tashkeel + tatweel fold to «سبها»
        $dupA = $this->branch('X-TBQ1', 'طبرق');
        $dupB = $this->branch('X-TBQ2', 'طبرق');            // two branches for one official row -> not 1:1
        $partial = $this->branch('X-BNG', 'بنغازي');         // official rows are «بنغازي بنين/بنات» -> no auto match
        $prefixed = $this->branch('X-OBR', 'المعهد التخصصي للدراسات الإسلامية - أوباري');

        $report = app(BranchExamCodeService::class)->seed();

        $this->assertSame(202, $this->examCode($exact));
        $this->assertSame(204, $this->examCode($prefixed));
        $this->assertNull($this->examCode($dupA));
        $this->assertNull($this->examCode($dupB));
        $this->assertNull($this->examCode($partial));
        $this->assertSame(2, $report['assigned']);
    }

    public function test_seed_never_overwrites_a_non_empty_value_or_steals_a_used_code(): void
    {
        $kept = $this->branch('X-A', 'سبها');
        DB::table('branches')->where('id', $kept->id)->update(['exam_center_code' => 250]);
        $other = $this->branch('X-B', 'الجفرة');
        $holder = $this->branch('X-C', 'مكان آخر');
        DB::table('branches')->where('id', $holder->id)->update(['exam_center_code' => 201]);

        app(BranchExamCodeService::class)->seed();

        $this->assertSame(250, $this->examCode($kept));   // non-empty: untouched
        $this->assertNull($this->examCode($other));       // 201 already used by another branch: not duplicated
        $this->assertSame(201, $this->examCode($holder));
    }

    public function test_unmatched_branches_get_review_items_and_rerun_changes_nothing(): void
    {
        $matched = $this->branch('X-SBH', 'سبها');
        $service = app(BranchExamCodeService::class);

        $service->seed();
        $tripoli = Branch::where('code', '01')->firstOrFail(); // demo «فرع طرابلس المركزي»
        $this->assertNull($this->examCode($tripoli));
        $this->assertSame(1, AcademicReviewItem::where('kind', 'BRANCH_CODE_UNMATCHED')->where('entity_type', 'branch')->where('entity_id', $tripoli->id)->count());
        $this->assertSame(0, AcademicReviewItem::where('kind', 'BRANCH_CODE_UNMATCHED')->where('entity_type', 'branch')->where('entity_id', $matched->id)->count());

        $snap = fn () => [json_encode(DB::table('branches')->orderBy('id')->get()), AcademicReviewItem::count(), DB::table('system_audit_trails')->count()];
        $before = $snap();
        $second = $service->seed();
        $this->assertSame(0, $second['assigned']);
        $this->assertSame($before, $snap());
    }

    public function test_put_enforces_range_uniqueness_and_allows_null(): void
    {
        $this->actingAs($this->superAdmin());
        $a = $this->branchA;
        $b = $this->branchB;

        $this->putJson("/api/v1/academic/branch-exam-codes/{$a->id}", ['exam_center_code' => 200])->assertStatus(422);
        $this->putJson("/api/v1/academic/branch-exam-codes/{$a->id}", ['exam_center_code' => 321])->assertStatus(422);
        $this->putJson("/api/v1/academic/branch-exam-codes/{$a->id}", ['exam_center_code' => 'abc'])->assertStatus(422);
        $this->putJson("/api/v1/academic/branch-exam-codes/{$a->id}", [])->assertStatus(422);

        $this->putJson("/api/v1/academic/branch-exam-codes/{$a->id}", ['exam_center_code' => 305])
            ->assertOk()->assertJsonPath('data.exam_center_code', 305);
        $this->putJson("/api/v1/academic/branch-exam-codes/{$b->id}", ['exam_center_code' => 305])->assertStatus(422);
        $this->putJson("/api/v1/academic/branch-exam-codes/{$a->id}", ['exam_center_code' => 305])->assertOk(); // same branch, same value
        $this->putJson("/api/v1/academic/branch-exam-codes/{$a->id}", ['exam_center_code' => null])->assertOk();
        $this->assertNull($this->examCode($a));
        $this->putJson('/api/v1/academic/branch-exam-codes/999999', ['exam_center_code' => 210])->assertNotFound();
        $this->assertSame('01', DB::table('branches')->where('id', $a->id)->value('code'));
    }

    public function test_change_is_audited_with_old_and_new_values(): void
    {
        $this->actingAs($this->superAdmin());
        $this->putJson("/api/v1/academic/branch-exam-codes/{$this->branchA->id}", ['exam_center_code' => 310, 'reason' => 'اعتماد المحضر'])->assertOk();
        $this->putJson("/api/v1/academic/branch-exam-codes/{$this->branchA->id}", ['exam_center_code' => 311])->assertOk();

        $rows = DB::table('system_audit_trails')->where('event_type', 'BRANCH_EXAM_CODE_CHANGED')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertStringContainsString('310', json_encode($rows[1]));
        $this->assertStringContainsString('311', json_encode($rows[1]));
    }

    public function test_setting_a_code_resolves_the_open_review_item(): void
    {
        $this->actingAs($this->superAdmin());
        app(BranchExamCodeService::class)->seed();
        $item = AcademicReviewItem::where('kind', 'BRANCH_CODE_UNMATCHED')->where('entity_id', $this->branchA->id)->firstOrFail();
        $this->assertNull($item->resolved_at);

        $this->putJson("/api/v1/academic/branch-exam-codes/{$this->branchA->id}", ['exam_center_code' => 230])->assertOk();
        $this->assertNotNull($item->fresh()->resolved_at);
    }

    public function test_permissions_branch_manager_reads_but_cannot_write(): void
    {
        $this->actingAs($this->userWithRole('branch_manager', $this->branchA));
        $this->getJson('/api/v1/academic/branch-exam-codes')->assertOk()->assertJsonPath('status', 'success');
        $this->putJson("/api/v1/academic/branch-exam-codes/{$this->branchA->id}", ['exam_center_code' => 215])->assertForbidden();
        $this->assertNull($this->examCode($this->branchA));

        $this->actingAs($this->userWithRole('hq_documents_unit_head'));
        $this->getJson('/api/v1/academic/branch-exam-codes')->assertForbidden();
    }

    public function test_get_lists_branches_with_code_and_official_suggestions(): void
    {
        $this->branch('X-SBH', 'سبها');
        $this->actingAs($this->superAdmin());
        $res = $this->getJson('/api/v1/academic/branch-exam-codes')->assertOk();
        $res->assertJsonCount(23, 'data.official');
        $branches = collect($res->json('data.branches'));
        $row = $branches->firstWhere('code', 'X-SBH');
        $this->assertNull($row['exam_center_code']);
        $this->assertSame(202, $row['suggestion']['code']);
        $this->assertNull($branches->firstWhere('code', '01')['suggestion']);
    }

    public function test_branches_list_view_warns_about_missing_exam_code(): void
    {
        $view = file_get_contents(resource_path('views/dashboard/sections/branches_directory.blade.php'));
        $this->assertStringContainsString('بلا رمز امتحاني', $view);
        $this->assertStringContainsString('exam_center_code', $view);
    }

    public function test_branches_directory_payload_exposes_the_exam_code(): void
    {
        DB::table('branches')->where('id', $this->branchA->id)->update(['exam_center_code' => 225]);
        $this->actingAs($this->superAdmin());
        $data = $this->getJson('/api/v1/branches/directory')->assertOk()->json('data');
        $this->assertSame(225, collect($data)->firstWhere('id', $this->branchA->id)['exam_center_code']);
    }
}
