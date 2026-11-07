<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Every literal fetch('/api/v1/...') in the dashboard views must hit a registered route with the
 * HTTP method the page uses. Catches UI calls pointing at endpoints that do not exist
 * (e.g. /profile/password vs /user/password), which otherwise only fail at click time.
 */
class FrontendApiContractTest extends TestCase
{
    /** Known gaps with no backend implementation yet. Remove an entry when the endpoint is built. */
    private const KNOWN_MISSING = [
        'POST api/v1/settings/central-settings',
    ];

    private function normalise(string $uri): string
    {
        return preg_replace('/\{[^}]+\}/', '{p}', trim($uri, '/'));
    }

    /** @return array<string, string[]> normalised uri => methods */
    private function routeTable(): array
    {
        $table = [];
        foreach (Route::getRoutes() as $route) {
            foreach ($route->methods() as $method) {
                if ($method !== 'HEAD') {
                    $table[$this->normalise($route->uri())][] = $method;
                }
            }
        }

        return $table;
    }

    public function test_dashboard_fetch_calls_match_registered_api_routes(): void
    {
        $table = $this->routeTable();
        $problems = [];
        $checked = 0;

        $files = (new Finder())->files()->in(resource_path('views'))->name('*.blade.php');
        foreach ($files as $file) {
            $src = $file->getContents();
            preg_match_all('/fetch\(\s*([`\'"])(\/api\/v1\/[^`\'"?]*)(?:\?[^`\'"]*)?\1\s*(?:,\s*\{(.{0,260}))?/s', $src, $matches, PREG_SET_ORDER);

            foreach ($matches as $m) {
                $url = $m[2];
                // URLs built by concatenation ('/api/v1/x/' + id + '/y') or with a dynamic tail cannot be checked statically.
                if (str_ends_with($url, '/') || str_ends_with($url, '}')) {
                    continue;
                }

                $method = preg_match('/method:\s*[\'"](\w+)[\'"]/', $m[3] ?? '', $mm) ? strtoupper($mm[1]) : 'GET';
                $uri = $this->normalise(preg_replace('/\$\{[^}]+\}/', '{p}', ltrim($url, '/')));
                $checked++;

                if (in_array("{$method} {$uri}", self::KNOWN_MISSING, true)) {
                    continue;
                }

                $allowed = $table[$uri] ?? null;
                $methodOk = $allowed && (in_array($method, $allowed, true)
                    || (in_array($method, ['PUT', 'PATCH'], true) && array_intersect(['PUT', 'PATCH'], $allowed)));

                if (!$methodOk) {
                    $problems[] = "{$file->getFilename()}: {$method} /{$uri} -> " . ($allowed ? 'route allows ' . implode(',', array_unique($allowed)) : 'no such route');
                }
            }
        }

        $this->assertGreaterThan(100, $checked, 'the scanner found suspiciously few fetch calls');
        $this->assertSame([], $problems, "UI calls without a matching API route:\n" . implode("\n", $problems));
    }

    /**
     * 003 T117: the academic screens live in public/js/academic-structure.js and call the API through acReq(METHOD, path);
     * the literal-fetch scanner above cannot see those, so every acReq path is resolved here against the route table.
     */
    public function test_academic_module_api_calls_match_registered_routes(): void
    {
        $js = (string) file_get_contents(public_path('js/academic-structure.js'));
        $routes = [];
        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            foreach ($route->methods() as $method) {
                $routes[$method][] = preg_replace('/\{[^}]+\}/', '{p}', trim($route->uri(), '/'));
            }
        }

        preg_match_all("/acReq\('(GET|POST|PUT|PATCH|DELETE)',\s*/", $js, $calls, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $this->assertGreaterThan(30, count($calls), 'the scanner must see the module calls');
        foreach ($calls as $call) {
            $method = $call[1][0];
            $uri = 'api/v1/academic/' . $this->pathFromExpression($js, $call[0][1] + strlen($call[0][0]));
            $this->assertContains($uri, $routes[$method] ?? [], "{$method} {$uri} has no matching route");
        }
    }

    /** Turns the JS path expression ('/years/' + id + '/labels', optional query) into a route template with {p}. */
    private function pathFromExpression(string $js, int $offset): string
    {
        $depth = 0;
        $quote = null;
        $expr = '';
        for ($i = $offset, $n = strlen($js); $i < $n; $i++) {
            $c = $js[$i];
            if ($quote !== null) {
                $expr .= $c;
                if ($c === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($c === "'") {
                $quote = $c;
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($c === ',' && $depth === 0) {
                break;
            }
            $expr .= $c;
        }

        $path = '';
        foreach (preg_split('/\s\+\s/', trim($expr)) as $token) {
            if (preg_match("/^'([^']*)'$/", $token, $m)) {
                $path .= $m[1];
            } elseif (! str_starts_with($token, '(') && ! str_contains($token, "'")) {
                $path .= '{p}';
            } elseif (! str_ends_with($path, '/') && $path !== '') {
                // a conditional query string such as (flag ? '?x=1' : '')
                continue;
            } else {
                $path .= '{p}';
            }
        }

        return trim(preg_replace('/\?.*$/', '', $path), '/');
    }
}
