<?php

namespace Tests\Feature\Academic;

use App\Models\Permission;
use App\Models\Role;
use App\Services\Academic\RuleSetSnapshotBuilder;
use App\Models\RuleSetVersion;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsRuleSets;

/**
 * 003 UI contract gaps: light lookups the academic screens need without leaning on curriculum.view / branches.view,
 * and the rule id + row_version in the version document (needed to delete a rule and to save with a per-rule row_version).
 */
class AcademicLookupsEndpointsTest extends AcademicTestCase
{
    use BuildsRuleSets;

    private const BASE = '/api/v1/academic';

    private function grant(string $role, string $code): void
    {
        DB::table('role_permissions')->insertOrIgnore([
            'role_id' => Role::where('name', $role)->value('id'),
            'permission_id' => Permission::where('code', $code)->value('id'),
        ]);
    }

    public function test_version_document_carries_rule_id_and_row_version(): void
    {
        $versionId = $this->draftFromFixture($this->yearId('2019-2020'));
        $this->actingAs($this->userWithRole('hq_exams_director'));

        $levels = $this->getJson(self::BASE . "/rule-versions/{$versionId}")->assertOk()->json('data.levels');
        $rules = collect($levels)->flatten(1);
        $this->assertNotEmpty($rules);
        foreach ($rules as $rule) {
            $this->assertIsInt($rule['id']);
            $this->assertGreaterThanOrEqual(1, $rule['row_version']);
            $this->assertSame($versionId, (int) DB::table('subject_rules')->where('id', $rule['id'])->value('rule_set_version_id'));
        }
    }

    public function test_the_snapshot_content_and_hash_do_not_carry_the_new_fields(): void
    {
        $versionId = $this->draftFromFixture($this->yearId('2019-2020'));
        $content = app(RuleSetSnapshotBuilder::class)->content(RuleSetVersion::findOrFail($versionId));

        $this->assertNotEmpty($content['rules']);
        $this->assertArrayNotHasKey('row_version', $content['rules'][0]);
        $this->assertArrayNotHasKey('id', $content['rules'][0]);
    }

    public function test_study_levels_lookup_returns_id_name_order_for_catalog_or_rules_viewers(): void
    {
        foreach (['super_admin', 'hq_exams_director'] as $role) {
            $this->actingAs($this->userWithRole($role));
            $rows = $this->getJson(self::BASE . '/study-levels')->assertOk()->json('data');
            $this->assertCount(DB::table('study_years')->count(), $rows);
            $this->assertSame(['id', 'name', 'order'], array_keys($rows[0]));
            $this->assertSame(range(1, count($rows)), array_column($rows, 'order'));
        }
        // branch users hold rules.view: allowed, and the payload carries no branch data to isolate
        $this->actingAs($this->userWithRole('branch_manager', $this->branchA));
        $this->getJson(self::BASE . '/study-levels')->assertOk();
    }

    public function test_study_levels_lookup_is_forbidden_without_catalog_or_rules_permission(): void
    {
        foreach (['hq_it_office', 'hq_student_affairs', 'hq_documents_unit_head'] as $role) {
            $this->actingAs($this->userWithRole($role));
            $this->getJson(self::BASE . '/study-levels')->assertForbidden();
        }
    }

    public function test_branches_lookup_lists_all_branches_for_central_holders(): void
    {
        $this->actingAs($this->userWithRole('super_admin'));
        $rows = $this->getJson(self::BASE . '/branches-lookup')->assertOk()->json('data');

        $this->assertSame(['id', 'name'], array_keys($rows[0]));
        $ids = array_column($rows, 'id');
        $this->assertContains($this->branchA->id, $ids);
        $this->assertContains($this->branchB->id, $ids);
    }

    public function test_branches_lookup_shows_a_branch_user_only_their_own_branch(): void
    {
        $this->grant('branch_manager', 'windows.grant_exception');
        $this->actingAs($this->userWithRole('branch_manager', $this->branchA));

        $rows = $this->getJson(self::BASE . '/branches-lookup')->assertOk()->json('data');
        $this->assertSame([$this->branchA->id], array_column($rows, 'id'));
    }

    public function test_branches_lookup_is_forbidden_without_periods_or_exception_permission(): void
    {
        foreach (['hq_it_office', 'hq_student_affairs'] as $role) {
            $this->actingAs($this->userWithRole($role));
            $this->getJson(self::BASE . '/branches-lookup')->assertForbidden();
        }
        DB::table('role_permissions')
            ->where('role_id', Role::where('name', 'branch_manager')->value('id'))
            ->where('permission_id', Permission::where('code', 'windows.grant_exception')->value('id'))->delete();
        $this->actingAs($this->userWithRole('branch_manager', $this->branchA));
        $this->getJson(self::BASE . '/branches-lookup')->assertForbidden();
    }

    public function test_courses_lookup_requires_catalog_manage_and_filters_by_year(): void
    {
        $this->actingAs($this->userWithRole('super_admin'));
        $year = DB::table('academic_years')->where('code', '2026-2027')->value('id');
        DB::table('courses')->update(['academic_year_id' => $year]);
        $first = DB::table('courses')->orderBy('id')->first();

        $rows = $this->getJson(self::BASE . "/courses-lookup?year_id={$year}")->assertOk()->json('data');
        $this->assertSame(DB::table('courses')->count(), count($rows));
        $this->assertSame(['id', 'code', 'name', 'level', 'subject_id', 'academic_year_id'], array_keys($rows[0]));
        $this->assertSame($first->id, $rows[0]['id']);
        $this->assertSame([], $this->getJson(self::BASE . '/courses-lookup?year_id=999999')->assertOk()->json('data'));

        foreach (['branch_manager', 'hq_exams_director', 'hq_it_office'] as $role) {
            $this->actingAs($this->userWithRole($role, $role === 'branch_manager' ? $this->branchA : null));
            $this->getJson(self::BASE . '/courses-lookup')->assertForbidden();
        }
    }
}
