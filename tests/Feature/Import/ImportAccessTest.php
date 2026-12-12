<?php

namespace Tests\Feature\Import;

use App\Models\Permission;
use App\Models\User;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\AcademicTestCase;

/**
 * T010: every route under /api/v1/import is data-driven through these checks (extended as stories add routes):
 * 401 anonymous, 423 while the module is closed, 403 for a branch user even holding the permission, 403 without the
 * specific permission, allowed for hq_it_office.
 */
class ImportAccessTest extends AcademicTestCase
{
    /** The legacy-number search is the single route outside the central-only group: it follows students.view and BranchScope instead. */
    private const LEGACY_SEARCH = 'api/v1/import/students/search';

    public function test_the_legacy_search_route_is_read_only_and_guarded_by_students_view(): void
    {
        $route = collect(Route::getRoutes())->first(fn ($r) => $r->uri() === self::LEGACY_SEARCH);
        $this->assertNotNull($route);
        $this->assertSame(['GET', 'HEAD'], $route->methods());
        $this->assertContains('permission:students.view', $route->gatherMiddleware());
    }

    /** @return array<int, array{method: string, uri: string, permission: string}> */
    private function importRoutes(): array
    {
        $out = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/import')) {
                continue;
            }
            if ($route->uri() === self::LEGACY_SEARCH) {
                continue; // the one read-only route meant for branch users too (US8); covered by LegacyNumberSearchTest
            }
            $permission = collect($route->gatherMiddleware())->first(fn ($m) => is_string($m) && str_starts_with($m, 'permission:'));
            $this->assertNotNull($permission, $route->uri() . ' must name its permission');
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $uri = preg_replace('/\{[^}]+\}/', '1', '/' . $route->uri());
                $out[] = ['method' => $method, 'uri' => $uri, 'permission' => explode('|', substr($permission, 11))[0], 'middleware' => $route->gatherMiddleware()];
            }
        }

        return $out;
    }

    private function open(): void
    {
        FeatureSwitch::set('historical_import', true);
    }

    private function grant(User $user, string $permission): void
    {
        $id = Permission::where('code', $permission)->value('id');
        DB::table('user_permissions')->insertOrIgnore(['user_id' => $user->id, 'permission_id' => $id, 'is_granted' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_the_route_group_exists_and_is_guarded_by_the_module_switch_and_the_central_policy(): void
    {
        $routes = $this->importRoutes();
        $this->assertNotEmpty($routes, 'the /api/v1/import group has routes');
        foreach ($routes as $r) {
            $this->assertContains('module.closed:historical_import', $r['middleware'], $r['uri']);
        }
    }

    public function test_anonymous_callers_get_401_on_every_route(): void
    {
        $this->open();
        foreach ($this->importRoutes() as $r) {
            $this->json($r['method'], $r['uri'])->assertStatus(401);
        }
    }

    public function test_a_closed_module_answers_423_module_closed_to_everybody_but_the_general_manager(): void
    {
        $this->assertTrue(FeatureSwitch::isClosed('historical_import'), 'closed by default');
        foreach ($this->importRoutes() as $r) {
            foreach (['hq_it_office'] as $role) {
                $this->actingAs($this->userWithRole($role))->json($r['method'], $r['uri'])
                    ->assertStatus(423)->assertJson(['code' => 'MODULE_CLOSED', 'feature' => 'historical_import']);
            }
            // 2.18.5: the general manager sees a closed module to prepare it
            $this->assertNotSame(423, $this->actingAs($this->superAdmin())->json($r['method'], $r['uri'])->getStatusCode());
        }
    }

    public function test_a_branch_user_is_refused_even_when_the_permission_was_granted_by_mistake(): void
    {
        $this->open();
        foreach (['branch_manager', 'branch_exams_officer'] as $role) {
            $user = $this->userWithRole($role, $this->branchA);
            foreach ($this->importRoutes() as $r) {
                $this->grant($user, $r['permission']);
            }
            foreach ($this->importRoutes() as $r) {
                $this->actingAs($user)->json($r['method'], $r['uri'])->assertStatus(403);
            }
        }
    }

    public function test_a_central_user_without_the_specific_permission_gets_403(): void
    {
        $this->open();
        $user = $this->userWithRole('hq_student_affairs');
        foreach ($this->importRoutes() as $r) {
            $this->actingAs($user)->json($r['method'], $r['uri'])->assertStatus(403);
        }
    }

    public function test_hq_it_office_passes_the_gates_on_every_route(): void
    {
        $this->open();
        $user = $this->userWithRole('hq_it_office');
        foreach ($this->importRoutes() as $r) {
            $status = $this->actingAs($user)->json($r['method'], $r['uri'])->getStatusCode();
            $this->assertNotContains($status, [401, 403, 423], $r['method'] . ' ' . $r['uri'] . ' answered ' . $status);
        }
    }

    public function test_the_director_reaches_only_the_view_and_review_routes(): void
    {
        $this->open();
        $director = $this->userWithRole('hq_studies_exams_office_director');
        foreach ($this->importRoutes() as $r) {
            $status = $this->actingAs($director)->json($r['method'], $r['uri'])->getStatusCode();
            if (in_array($r['permission'], ['import.view', 'import.discrepancies.review'], true)) {
                $this->assertNotContains($status, [401, 403, 423], $r['uri']);
            } else {
                $this->assertSame(403, $status, $r['method'] . ' ' . $r['uri']);
            }
        }
    }
}
