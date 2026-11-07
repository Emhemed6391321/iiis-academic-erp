<?php

namespace Tests\Feature\Academic;

use App\Models\OperationalWindow;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Academic\AcademicYearLifecycleService;
use App\Services\Academic\EnrollmentBackfillService;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;

/**
 * T123 / FR-076 / SC-012: walks EVERY route registered under api/v1/academic/ (so a route added later is covered
 * automatically). (a) each declares a specific permission middleware and answers 403 to a user without it;
 * (b) a branch user holding every read permission never receives another branch's data and cannot act on it.
 */
class RouteWalkPermissionAndIsolationTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;

    private const PREFIX = 'api/v1/academic/';

    private const SECRET = 'سري_فرع_ب';

    /** @return list<array{method: string, uri: string, permissions: list<string>}> */
    private function walk(): array
    {
        $out = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            /** @var LaravelRoute $route */
            if (! str_starts_with($route->uri(), self::PREFIX)) {
                continue;
            }
            $permissions = [];
            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && str_starts_with($middleware, 'permission:')) {
                    $permissions = array_values(array_filter(explode('|', substr($middleware, strlen('permission:')))));
                }
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $out[] = ['method' => $method, 'uri' => $route->uri(), 'permissions' => $permissions];
            }
        }

        return $out;
    }

    /** @param  array<string, int|string>  $params */
    private function url(string $uri, array $params = []): string
    {
        return '/' . preg_replace_callback('/\{(\w+)\??\}/', function (array $m) use ($params) {
            return (string) ($params[$m[1]] ?? ($m[1] === 'periodKey' ? 'S1_EXAM' : 1));
        }, $uri);
    }

    private function roleWith(string $name, array $permissionCodes, ?\App\Models\Branch $branch): User
    {
        $role = Role::create(['name' => $name, 'display_name' => $name, 'scope_type' => 'BRANCH_SCOPE', 'description' => 'probe']);
        $role->permissions()->sync(Permission::whereIn('code', $permissionCodes)->pluck('id')->all());

        return User::factory()->create(['role_id' => $role->id, 'branch_id' => $branch?->id, 'must_change_password' => false]);
    }

    public function test_the_walk_finds_the_academic_routes_and_each_names_a_permission(): void
    {
        $routes = $this->walk();
        $this->assertGreaterThan(40, count($routes), 'the academic route group is registered');

        foreach ($routes as $r) {
            $this->assertNotEmpty($r['permissions'], "{$r['method']} {$r['uri']} must declare a specific permission middleware");
            foreach ($r['permissions'] as $code) {
                $this->assertTrue(Permission::where('code', $code)->exists(), "{$r['method']} {$r['uri']}: permission '{$code}' does not exist in the catalogue");
            }
        }
    }

    public function test_every_route_is_forbidden_to_a_user_without_its_permission(): void
    {
        $nobody = $this->roleWith('probe_no_permissions', [], $this->branchA);
        $manager = $this->userWithRole('branch_manager', $this->branchA);

        foreach ($this->walk() as $r) {
            $label = "{$r['method']} {$r['uri']}";

            $this->actingAs($nobody);
            $this->json($r['method'], $this->url($r['uri']))->assertForbidden("{$label}: user with no permissions must get 403");

            // A real branch role: 403 wherever it lacks every accepted permission (the rest is covered by the isolation test).
            $this->actingAs($manager);
            if (! $manager->fresh()->hasPermission(implode('|', $r['permissions']))) {
                $this->json($r['method'], $this->url($r['uri']))->assertForbidden("{$label}: branch_manager lacks " . implode('|', $r['permissions']));
            }
        }
    }

    public function test_branch_user_never_receives_another_branchs_data(): void
    {
        $this->clearStudents();
        $this->branchB->forceFill(['name' => self::SECRET . '_فرع'])->save();
        DB::table('branches')->where('id', $this->branchA->id)->update(['exam_center_code' => 201]);
        DB::table('branches')->where('id', $this->branchB->id)->update(['exam_center_code' => 299]);
        $studentA = $this->enrollStudent($this->branchA);
        $studentB = $this->enrollStudent($this->branchB, ['family_name' => self::SECRET . '_طالب']);
        app(EnrollmentBackfillService::class)->run();
        DB::table('academic_review_items')->insert(['kind' => 'BACKFILL_EXCEPTION', 'entity_type' => 'student', 'entity_id' => $studentB->id, 'detail' => json_encode(['name' => self::SECRET]), 'created_at' => now()]);

        $all = array_values(array_unique(array_merge(...array_column($this->walk(), 'permissions'))));
        $reader = $this->roleWith('probe_wide_branch_reader', $all, $this->branchA);
        $this->actingAs($reader);

        foreach ($this->walk() as $r) {
            if ($r['method'] !== 'GET') {
                continue;
            }
            $label = "GET {$r['uri']}";
            $response = $this->getJson($this->url($r['uri'], ['student' => $studentB->id, 'id' => 1]));
            $this->assertLessThan(500, $response->getStatusCode(), "{$label} must not fail with a server error");
            $this->assertStringNotContainsString(self::SECRET, $response->getContent(), "{$label} leaks branch B data to a branch A user");
            $this->assertStringNotContainsString('"exam_center_code":299', str_replace(' ', '', $response->getContent()), "{$label} leaks branch B exam code");
        }

        // A foreign student is not found, not forbidden (no existence leak); own student is visible.
        $this->getJson("/api/v1/academic/students/{$studentB->id}/enrollments")->assertNotFound();
        $this->getJson("/api/v1/academic/students/{$studentA->id}/enrollments")->assertOk();
        $this->assertCount(0, $this->getJson('/api/v1/academic/enrollments?branch_id=' . $this->branchB->id)->assertOk()->json('data'));
    }

    public function test_branch_user_cannot_extend_a_period_for_or_revoke_another_branchs_extension(): void
    {
        $central = $this->superAdmin();
        $this->actingAs($central);
        $year = app(AcademicYearLifecycleService::class)->create([
            'code' => '2031-2032', 'name' => 'عام 2031-2032', 'start_date' => '2031-09-01', 'end_date' => '2032-06-30',
        ]);
        $window = OperationalWindow::where('academic_year_id', $year->id)->where('period_key', 'S1_EXAM')->firstOrFail();
        $centralId = $central->id;
        $extensionId = DB::table('operational_window_exceptions')->insertGetId([
            'window_id' => $window->id, 'branch_id' => $this->branchB->id, 'granted_by' => $centralId,
            'extended_until' => now()->addYear(), 'reason' => 'اختبار عزل الفروع', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->roleWith('probe_extension_branch_user', ['periods.manage', 'windows.grant_exception'], $this->branchA));

        $revoke = $this->deleteJson("/api/v1/academic/periods/extensions/{$extensionId}", ['reason' => 'محاولة سحب تمديد فرع آخر']);
        $this->assertContains($revoke->getStatusCode(), [403, 404], 'revoking another branch\'s extension must be refused');
        $this->assertDatabaseHas('operational_window_exceptions', ['id' => $extensionId]);

        $before = DB::table('operational_window_exceptions')->count();
        $extend = $this->postJson("/api/v1/academic/periods/{$window->id}/extensions", [
            'branch_id' => $this->branchB->id, 'extended_until' => now()->addYears(2)->toDateTimeString(), 'reason' => 'تمديد لفرع آخر',
        ]);
        $this->assertContains($extend->getStatusCode(), [403, 404, 422], 'a branch user must not extend a period for another branch');
        $this->assertSame($before, DB::table('operational_window_exceptions')->count());
    }

    public function test_branch_user_cannot_change_another_branchs_exam_code(): void
    {
        DB::table('branches')->where('id', $this->branchB->id)->update(['exam_center_code' => 299]);
        $this->actingAs($this->roleWith('probe_exam_code_branch_user', ['branch_exam_codes.manage'], $this->branchA));

        $res = $this->putJson("/api/v1/academic/branch-exam-codes/{$this->branchB->id}", ['exam_center_code' => 250, 'reason' => 'محاولة تغيير رمز فرع آخر']);

        $this->assertContains($res->getStatusCode(), [403, 404, 422], 'a branch user must not change another branch\'s exam code');
        $this->assertSame(299, (int) DB::table('branches')->where('id', $this->branchB->id)->value('exam_center_code'));
    }
}
