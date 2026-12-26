<?php

namespace Tests\Feature\Reports;

use App\Models\Results\ResultRelease;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;

/**
 * T005 (+ per-report extensions T021/T024/T026/T030): every /api/v1/reports/* route answers 401 unauthenticated, 403 without
 * its specific permission, 423 MODULE_CLOSED while the module is closed, and a branch user can never reach another branch.
 */
class ReportsAccessTest extends ReportsTestCase
{
    /** @return array<string, array{uri: string, permission: ?string}> */
    private function reportRoutes(): array
    {
        $out = [];
        /** @var LaravelRoute $route */
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/reports/') || ! in_array('GET', $route->methods(), true) || str_contains($route->uri(), '{')) {
                continue;
            }
            $permission = collect($route->gatherMiddleware())->first(fn ($m) => is_string($m) && str_starts_with($m, 'permission:'));
            $out[$route->uri()] = ['uri' => '/' . $route->uri(), 'permission' => $permission === null ? null : substr($permission, strlen('permission:'))];
        }

        return $out;
    }

    public function test_the_expected_reports_are_routed(): void
    {
        $uris = array_keys($this->reportRoutes());
        foreach ([
            'catalog', 'comparison/branches', 'comparison/years', 'comparison/subjects', 'gender', 'subjects',
            'lists/passed', 'lists/failed', 'lists/general-result', 'grade-bands', 'top-students', 'admin/absence', 'admin/zeros', 'admin/completion',
            'admin/outliers', 'admin/student-counts', 'admin/struggling', 'admin/dropout-risk', 'reconciliation/post-promotion', 'periodic',
        ] as $path) {
            $this->assertContains('api/v1/reports/' . $path, $uris, $path);
        }
    }

    public function test_every_report_route_is_behind_the_module_switch_and_a_specific_permission(): void
    {
        foreach ($this->reportRoutes() as $uri => $r) {
            $route = Route::getRoutes()->match(\Illuminate\Http\Request::create($r['uri'], 'GET'));
            $this->assertContains('module.closed:reports_statistics', $route->gatherMiddleware(), $uri);
            if ($uri !== 'api/v1/reports/catalog') {
                $this->assertNotNull($r['permission'], "{$uri} needs a specific permission");
                $this->assertStringStartsWith('reports.', $r['permission'], $uri);
            }
        }
    }

    public function test_unauthenticated_is_401(): void
    {
        \Illuminate\Support\Facades\Auth::forgetGuards(); // setUp signed in a super admin to build the fixtures
        $this->app['auth']->shouldUse('web');
        foreach ($this->reportRoutes() as $r) {
            $this->flushSession();
            $this->getJson($r['uri'])->assertStatus(401);
        }
    }

    public function test_a_user_without_the_permission_gets_403(): void
    {
        $it = $this->userWithRole('hq_it_office');
        foreach ($this->reportRoutes() as $uri => $r) {
            if ($r['permission'] === null) {
                continue;
            }
            $this->actingAs($it)->getJson($r['uri'] . '?academic_year_id=' . $this->yearId)->assertStatus(403, $uri);
        }
    }

    public function test_a_closed_module_is_423_with_its_code_for_everybody_but_the_general_manager(): void
    {
        $this->closeModule();
        foreach ($this->reportRoutes() as $r) {
            $this->actingAs($this->hq())->getJson($r['uri'])->assertStatus(423)->assertJsonPath('code', 'MODULE_CLOSED');
            // 2.18.5: the general manager sees a closed module to prepare it
            $this->assertNotSame(423, $this->actingAs($this->superAdmin())->getJson($r['uri'])->getStatusCode());
        }
    }

    public function test_the_module_is_closed_by_default_without_any_setting(): void
    {
        $this->assertTrue(\App\Support\Modules\FeatureSwitch::isKnown('reports_statistics'));
        \Illuminate\Support\Facades\DB::table('administrative_settings')->where('key', \App\Support\Modules\FeatureSwitch::SETTING_KEY)->delete();
        $this->assertFalse(\App\Support\Modules\FeatureSwitch::state()['reports_statistics']);
    }

    public function test_a_branch_user_naming_another_branch_gets_403_on_every_branch_capable_report(): void
    {
        $this->makeResult($this->branchB);
        $this->release($this->branchB, ResultRelease::STATE_CENTRAL_APPROVED);
        $manager = $this->userWithRole('branch_manager', $this->branchA);
        $checked = 0;
        foreach ($this->reportRoutes() as $uri => $r) {
            if ($r['permission'] === null || ! $manager->hasPermission($r['permission'])) {
                continue;
            }
            $this->actingAs($manager)->getJson($r['uri'] . '?academic_year_id=' . $this->yearId . '&branch_id=' . $this->branchB->id)->assertStatus(403, $uri);
            $checked++;
        }
        $this->assertGreaterThanOrEqual(4, $checked);
    }

    public function test_the_export_route_is_behind_the_module_switch_login_and_both_permissions(): void
    {
        $route = Route::getRoutes()->match(\Illuminate\Http\Request::create('/api/v1/reports/gender/export', 'GET'));
        $this->assertContains('module.closed:reports_statistics', $route->gatherMiddleware());
        $this->assertContains('permission:reports.export', $route->gatherMiddleware());

        $this->actingAs($this->userWithRole('hq_it_office'))->getJson('/api/v1/reports/gender/export?academic_year_id=' . $this->yearId)->assertStatus(403);
        $this->closeModule();
        $this->actingAs($this->hq())->getJson('/api/v1/reports/gender/export?academic_year_id=' . $this->yearId)->assertStatus(423)->assertJsonPath('code', 'MODULE_CLOSED');
        // 2.18.5: the general manager sees a closed module to prepare it
        $this->assertNotSame(423, $this->actingAs($this->superAdmin())->getJson('/api/v1/reports/gender/export?academic_year_id=' . $this->yearId)->getStatusCode());
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->flushSession();
        $this->getJson('/api/v1/reports/gender/export')->assertStatus(401);
    }

    public function test_the_periodic_write_routes_are_gated_by_the_submit_permission(): void
    {
        foreach (['POST', 'PUT'] as $method) {
            $route = Route::getRoutes()->match(\Illuminate\Http\Request::create('/api/v1/reports/periodic', $method));
            $this->assertContains('permission:reports.stats.periodic.submit', $route->gatherMiddleware(), $method);
            $this->assertContains('module.closed:reports_statistics', $route->gatherMiddleware(), $method);
        }
    }

    public function test_the_catalog_lists_only_what_the_user_may_run(): void
    {
        $manager = $this->userWithRole('branch_manager', $this->branchA);
        $codes = collect($this->actingAs($manager)->getJson('/api/v1/reports/catalog')->assertOk()->json('data.reports'))->pluck('code')->all();
        $this->assertContains('gender', $codes);
        $this->assertNotContains('comparison.branches', $codes);

        $dir = collect($this->actingAs($this->hq())->getJson('/api/v1/reports/catalog')->json('data.reports'))->pluck('code')->all();
        $this->assertContains('comparison.branches', $dir);
        $this->assertNotContains('early-warning', $dir);
        $this->assertSame([], array_values(array_filter($dir, fn ($c) => str_contains($c, 'warning'))));

        $docs = collect($this->actingAs($this->userWithRole('hq_documents_unit_head'))->getJson('/api/v1/reports/catalog')->json('data.reports'))->pluck('code')->all();
        $this->assertContains('lists.passed', $docs);
        $this->assertNotContains('gender', $docs);
    }
}
