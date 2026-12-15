<?php

namespace Tests\Feature\Security;

use Illuminate\Support\Facades\Route;
use Tests\Support\AcademicTestCase;

class ReviewFixesXssAndThrottleTest extends AcademicTestCase
{
    public function test_course_id_query_is_not_reflected_into_scripts(): void
    {
        $html = $this->actingAs($this->superAdmin())->get('/?course_id=alert(1)||1')->assertOk()->getContent();
        $this->assertStringNotContainsString('alert(1)', $html);
        $this->assertStringContainsString('initialCourseId\\u0022:1,', $html);
    }

    public function test_quote_breaking_course_id_is_not_reflected(): void
    {
        $html = $this->actingAs($this->superAdmin())->get("/?id=';alert(2);//")->assertOk()->getContent();
        $this->assertStringNotContainsString('alert(2)', $html);
    }

    public function test_heavy_routes_carry_named_limiters(): void
    {
        $expect = [
            'api/v1/results/compute' => 'throttle:results-compute',
            'api/v1/rollover/runs/{id}/advance' => 'throttle:rollover-advance',
            'api/v1/reports/{code}/export' => 'throttle:reports-export',
            'api/v1/rollover/intisab/confirm' => 'throttle:intisab-confirm',
        ];
        foreach ($expect as $uri => $mw) {
            $route = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === $uri);
            $this->assertNotNull($route, $uri);
            $this->assertContains($mw, $route->gatherMiddleware(), $uri);
        }
    }

    public function test_compute_returns_429_after_limit(): void
    {
        $user = $this->superAdmin();
        $this->actingAs($user)->putJson('/api/v1/system/feature-switches/results_rollover', ['open' => true, 'reason' => 'اختبار وحدة النتائج'])->assertOk();
        for ($i = 0; $i < 6; $i++) {
            $this->actingAs($user)->postJson('/api/v1/results/compute', [])->assertStatus(422);
        }
        $this->actingAs($user)->postJson('/api/v1/results/compute', [])->assertStatus(429);
    }
}
