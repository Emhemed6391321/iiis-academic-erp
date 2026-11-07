<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * فحص شامل: كل مسار GET في /api/v1 بلا معاملات يُستدعى بحساب المدير العام وبحساب مدير فرع،
 * ولا يجوز أن يعيد أي منهما خطأ خادم (5xx). الوحدات المغلقة تعيد 423 وهذا مقبول.
 */
class ApiRoutesSmokeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\AcademicSystemSeeder::class);
        User::query()->update(['must_change_password' => false]);
    }

    private function parameterlessGetRoutes(): array
    {
        $uris = [];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (!str_starts_with($uri, 'api/v1/') || str_contains($uri, '{') || !in_array('GET', $route->methods(), true)) {
                continue;
            }
            $uris[] = '/' . $uri;
        }

        return array_values(array_unique($uris));
    }

    public function test_no_parameterless_api_route_answers_with_a_server_error(): void
    {
        $uris = $this->parameterlessGetRoutes();
        $this->assertGreaterThan(40, count($uris), 'The smoke test must cover the API surface.');

        $failures = [];
        foreach (['admin@iiis.sch.ly', 'manager.tip@iiis.sch.ly', 'registrar.tip@iiis.sch.ly', 'students.hq@iiis.sch.ly'] as $email) {
            $user = User::where('email', $email)->firstOrFail();
            foreach ($uris as $uri) {
                $status = $this->actingAs($user)->getJson($uri)->getStatusCode();
                if ($status >= 500) {
                    $failures[] = "$email $uri => $status";
                }
            }
        }

        $this->assertSame([], $failures, "Server errors:\n" . implode("\n", $failures));
    }

    public function test_the_dashboard_pages_render_for_every_seeded_role(): void
    {
        foreach (User::all() as $user) {
            $status = $this->actingAs($user)->get('/')->getStatusCode();
            $this->assertContains($status, [200, 302], $user->email . ' answered ' . $status);
        }
    }

    /**
     * 003 T117: the /api/v1/academic/* routes are part of the smoke surface (parameterless GETs are walked above for four accounts)
     * and the screens' own read endpoints answer by permission: the GM reads everything, a branch manager reads rules only.
     */
    public function test_academic_read_routes_are_covered_and_answer_by_permission(): void
    {
        $uris = $this->parameterlessGetRoutes();
        foreach (['/api/v1/academic/years', '/api/v1/academic/subjects', '/api/v1/academic/sections', '/api/v1/academic/rule-sets', '/api/v1/academic/review-items', '/api/v1/academic/periods/availability', '/api/v1/academic/rule-versions/compare'] as $uri) {
            $this->assertContains($uri, $uris, "{$uri} must be in the smoke surface");
        }

        $failures = [];
        $admin = User::where('email', 'admin@iiis.sch.ly')->firstOrFail();
        foreach (['/api/v1/academic/years', '/api/v1/academic/subjects', '/api/v1/academic/rule-sets', '/api/v1/academic/sections', '/api/v1/academic/review-items'] as $uri) {
            $status = $this->actingAs($admin)->getJson($uri)->getStatusCode();
            if ($status !== 200) {
                $failures[] = "admin {$uri} => {$status}";
            }
        }
        $manager = User::where('email', 'manager.tip@iiis.sch.ly')->firstOrFail();
        foreach (['/api/v1/academic/rule-sets' => 200, '/api/v1/academic/subjects' => 200, '/api/v1/academic/review-items' => 403] as $uri => $expected) {
            $got = $this->actingAs($manager)->getJson($uri)->getStatusCode();
            if ($got !== $expected) {
                $failures[] = "manager.tip {$uri} => {$got}, expected {$expected}";
            }
        }

        $this->assertSame([], $failures, implode("\n", $failures));
    }

    /** 003 UI batch 2: the simulator / ledger / lookup read routes are in the smoke surface and answer by permission. */
    public function test_academic_lookup_simulator_and_ledger_routes_answer_by_permission(): void
    {
        $uris = $this->parameterlessGetRoutes();
        foreach (['/api/v1/academic/study-levels', '/api/v1/academic/branches-lookup', '/api/v1/academic/courses-lookup', '/api/v1/academic/simulation-cases', '/api/v1/academic/enrollments', '/api/v1/academic/enrollments/review'] as $uri) {
            $this->assertContains($uri, $uris, "{$uri} must be in the smoke surface");
        }

        $failures = [];
        $admin = User::where('email', 'admin@iiis.sch.ly')->firstOrFail();
        foreach (['/api/v1/academic/study-levels', '/api/v1/academic/branches-lookup', '/api/v1/academic/courses-lookup', '/api/v1/academic/simulation-cases', '/api/v1/academic/enrollments'] as $uri) {
            $status = $this->actingAs($admin)->getJson($uri)->getStatusCode();
            if ($status !== 200) {
                $failures[] = "admin {$uri} => {$status}";
            }
        }
        $manager = User::where('email', 'manager.tip@iiis.sch.ly')->firstOrFail();
        foreach (['/api/v1/academic/study-levels' => 200, '/api/v1/academic/simulation-cases' => 200, '/api/v1/academic/enrollments' => 200, '/api/v1/academic/courses-lookup' => 403] as $uri => $expected) {
            $got = $this->actingAs($manager)->getJson($uri)->getStatusCode();
            if ($got !== $expected) {
                $failures[] = "manager.tip {$uri} => {$got}, expected {$expected}";
            }
        }

        $this->assertSame([], $failures, implode(PHP_EOL, $failures));
    }
}
