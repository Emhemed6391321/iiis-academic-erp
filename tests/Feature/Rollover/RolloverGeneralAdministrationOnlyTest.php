<?php

namespace Tests\Feature\Rollover;

use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Results\ResultsTestCase;

/** Client decision 2026-11-10: the yearly rollover stays with the general administration. */
class RolloverGeneralAdministrationOnlyTest extends ResultsTestCase
{
    public function test_the_branch_manager_sees_only_the_renewals_and_cannot_plan_the_rollover(): void
    {
        FeatureSwitch::set('results_rollover', true);
        $manager = $this->resultsUser('branch_manager', $this->branchA);

        $this->actingAs($manager)->get('/rollover')->assertOk()
            ->assertSee('intisab-renewals', false)->assertDontSee('rollover-filters', false);
        $this->actingAs($manager)->getJson('/api/v1/rollover/preview')->assertForbidden();
        $this->actingAs($manager)->postJson('/api/v1/rollover/runs', [])->assertForbidden();
    }

    public function test_the_director_keeps_both_permissions(): void
    {
        $codes = DB::table('role_permissions')
            ->join('roles', 'roles.id', '=', 'role_permissions.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('roles.name', 'hq_studies_exams_office_director')
            ->whereIn('permissions.code', ['rollover.plan', 'rollover.run'])
            ->pluck('permissions.code')->sort()->values()->all();

        $this->assertSame(['rollover.plan', 'rollover.run'], $codes);
    }
}
