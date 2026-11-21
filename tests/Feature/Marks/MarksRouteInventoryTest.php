<?php

namespace Tests\Feature\Marks;

use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * T089 / Constitution III / Q-004b: a dynamic inventory of every /api/v1/marks/* route. It needs no edit when a later
 * batch adds a route; instead the new route fails here until it carries the module lock, a permission middleware and a
 * registered isolation test.
 *
 * Registering an isolation test: put `@isolates <METHOD> <uri>` in the docblock of the test method that exercises the
 * route as (a) own branch, (b) other branch (404, no mutation) and (c) a user without the permission (403). The uri may
 * use any parameter names ({id}, {sheet}, ...) and may omit the leading slash.
 */
class MarksRouteInventoryTest extends TestCase
{
    private const PREFIX = 'api/v1/marks';

    /** @return LaravelRoute[] */
    private function marksRoutes(): array
    {
        return array_values(array_filter(
            Route::getRoutes()->getRoutes(),
            fn (LaravelRoute $r) => str_starts_with($r->uri(), self::PREFIX . '/') || $r->uri() === self::PREFIX
        ));
    }

    /** @return string[] */
    private function methods(LaravelRoute $route): array
    {
        return array_values(array_diff($route->methods(), ['HEAD']));
    }

    private function normalise(string $uri): string
    {
        return preg_replace('/\{[^}]+\}/', '{}', '/' . ltrim($uri, '/'));
    }

    /** @return array<string, string> "METHOD /uri" => "File::method" for every `@isolates` annotation on a test method */
    private function registeredIsolationTests(): array
    {
        $found = [];
        foreach (glob(__DIR__ . '/*Test.php') as $file) {
            if (realpath($file) === realpath(__FILE__)) {
                continue;
            }
            $src = (string) file_get_contents($file);
            if (preg_match_all('#/\*\*((?:(?!\*/).)*?)\*/\s*public function (test_\w+)#s', $src, $blocks, PREG_SET_ORDER)) {
                foreach ($blocks as [, $doc, $fn]) {
                    if (preg_match_all('#@isolates\s+([A-Z]+)\s+(\S+)#', $doc, $m, PREG_SET_ORDER)) {
                        foreach ($m as [, $method, $uri]) {
                            $found[$method . ' ' . $this->normalise($uri)] = basename($file) . '::' . $fn;
                        }
                    }
                }
            }
        }

        return $found;
    }

    public function test_the_marks_route_group_is_not_empty(): void
    {
        $this->assertNotEmpty($this->marksRoutes(), 'no /api/v1/marks/* route is registered');
    }

    public function test_every_marks_route_is_behind_the_module_lock_and_a_permission(): void
    {
        $problems = [];
        foreach ($this->marksRoutes() as $route) {
            $mw = $route->gatherMiddleware();
            $label = implode('|', $this->methods($route)) . ' /' . $route->uri();
            if (! in_array('module.closed:marks_entry', $mw, true)) {
                $problems[] = "{$label}: missing module.closed:marks_entry";
            }
            $perms = array_filter($mw, fn ($m) => is_string($m) && str_starts_with($m, 'permission:marks.'));
            if ($perms === []) {
                $problems[] = "{$label}: missing a permission:marks.* middleware";
            }
            if (! in_array('auth', $mw, true) && ! in_array('auth:sanctum', $mw, true) && ! in_array('auth:web', $mw, true)) {
                $problems[] = "{$label}: missing auth middleware";
            }
        }

        $this->assertSame([], $problems, implode("\n", $problems));
    }

    public function test_every_marks_route_has_a_registered_isolation_test(): void
    {
        $registered = $this->registeredIsolationTests();
        $missing = [];
        foreach ($this->marksRoutes() as $route) {
            foreach ($this->methods($route) as $method) {
                $key = $method . ' ' . $this->normalise($route->uri());
                if (! isset($registered[$key])) {
                    $missing[] = $key;
                }
            }
        }

        $this->assertSame([], $missing, "routes without an `@isolates` test:\n" . implode("\n", $missing));
    }

    public function test_every_isolation_registration_points_at_a_real_route(): void
    {
        $actual = [];
        foreach ($this->marksRoutes() as $route) {
            foreach ($this->methods($route) as $method) {
                $actual[$method . ' ' . $this->normalise($route->uri())] = true;
            }
        }
        $stale = array_values(array_filter(array_keys($this->registeredIsolationTests()), fn ($k) => ! isset($actual[$k])));

        $this->assertSame([], $stale, "@isolates annotations naming no route:\n" . implode("\n", $stale));
    }

    public function test_no_bulk_file_upload_route_exists(): void
    {
        $offenders = [];
        foreach ($this->marksRoutes() as $route) {
            // the JSON batch actions (open a level, approve several sheets) take ids, not files
            if (preg_match('#(sheets/bulk|sheets/approve-bulk)$#', $route->uri())) {
                continue;
            }
            if (preg_match('#(upload|import|bulk|csv|xls|excel|file)#i', $route->uri())) {
                $offenders[] = '/' . $route->uri();
            }
        }

        $this->assertSame([], $offenders, 'Q-004b: marks are entered cell by cell, never from an uploaded file: ' . implode(', ', $offenders));
    }
}
