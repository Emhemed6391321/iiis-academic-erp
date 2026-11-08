<?php

namespace Tests\Feature\Results;

use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * T097: a dynamic inventory of every feature-005 route under /api/v1 (and its web pages). A new route fails here until it
 * sits inside the module lock and carries a permission (or result.gate) middleware; no route accepts a computed result value.
 */
class ResultsRouteInventoryTest extends TestCase
{
    private const PREFIXES = ['results', 'recompute-runs', 'rounds', 'releases', 'appeals', 'enrollment-changes', 'rollover'];

    /** @return LaravelRoute[] */
    private function routes005(): array
    {
        return array_values(array_filter(Route::getRoutes()->getRoutes(), function (LaravelRoute $r) {
            foreach (self::PREFIXES as $p) {
                if ($r->uri() === "api/v1/{$p}" || str_starts_with($r->uri(), "api/v1/{$p}/")) {
                    return true;
                }
            }

            return false;
        }));
    }

    private function label(LaravelRoute $r): string
    {
        return implode('|', array_diff($r->methods(), ['HEAD'])) . ' /' . $r->uri();
    }

    public function test_the_inventory_is_not_empty(): void
    {
        $this->assertGreaterThan(40, count($this->routes005()));
    }

    public function test_every_route_is_behind_the_module_lock_auth_and_a_permission(): void
    {
        $problems = [];
        foreach ($this->routes005() as $route) {
            $mw = $route->gatherMiddleware();
            if (! in_array('module.closed:results_rollover', $mw, true)) {
                $problems[] = $this->label($route) . ': missing module.closed:results_rollover';
            }
            $guarded = array_filter($mw, fn ($m) => is_string($m) && (str_starts_with($m, 'permission:') || str_starts_with($m, 'result.gate:')));
            if ($guarded === []) {
                $problems[] = $this->label($route) . ': missing permission / result.gate middleware';
            }
            if (! in_array('auth', $mw, true) && ! in_array('auth:sanctum', $mw, true) && ! in_array('auth:web', $mw, true)) {
                $problems[] = $this->label($route) . ': missing auth middleware';
            }
        }
        $this->assertSame([], $problems, implode("\n", $problems));
    }

    public function test_every_web_page_of_the_module_is_locked_and_permissioned(): void
    {
        $problems = [];
        $seen = 0;
        foreach (Route::getRoutes()->getRoutes() as $r) {
            $uri = $r->uri();
            if (! preg_match('#^(results|rounds|releases|appeals|rollover|enrollment-changes)(/|$)#', $uri)) {
                continue;
            }
            $seen++;
            $mw = $r->gatherMiddleware();
            if (! in_array('module.closed:results_rollover', $mw, true)) {
                $problems[] = "/{$uri}: missing module lock";
            }
            if (array_filter($mw, fn ($m) => is_string($m) && str_starts_with($m, 'permission:')) === []) {
                $problems[] = "/{$uri}: missing permission";
            }
        }
        $this->assertGreaterThanOrEqual(7, $seen);
        $this->assertSame([], $problems, implode("\n", $problems));
    }

    public function test_no_route_writes_or_uploads_a_result_value(): void
    {
        $offenders = [];
        foreach ($this->routes005() as $route) {
            $uri = $route->uri();
            $methods = array_diff($route->methods(), ['HEAD', 'GET']);
            if (preg_match('#(upload|import|bulk|csv|xls|excel|file)#i', $uri)) {
                $offenders[] = $this->label($route);
            }
            // results are computed, never written: only POST /results/compute may live under /results
            if (str_starts_with($uri, 'api/v1/results') && $methods !== [] && $uri !== 'api/v1/results/compute') {
                $offenders[] = $this->label($route);
            }
            if (array_intersect($methods, ['PUT', 'PATCH']) && ! str_contains($uri, 'appeals/{id}/review')) {
                $offenders[] = $this->label($route);
            }
        }
        $this->assertSame([], $offenders, implode("\n", $offenders));
    }

    public function test_each_area_has_an_isolation_test(): void
    {
        foreach ([
            __DIR__ . '/ResultsIsolationTest.php', __DIR__ . '/RoundsIsolationTest.php', __DIR__ . '/ReleaseIsolationTest.php',
            __DIR__ . '/AppealsIsolationTest.php', __DIR__ . '/EnrollmentChangesIsolationTest.php', __DIR__ . '/TypeChangeIsolationTest.php',
            dirname(__DIR__) . '/Rollover/RolloverIsolationTest.php',
        ] as $file) {
            $this->assertFileExists($file);
        }
    }
}
