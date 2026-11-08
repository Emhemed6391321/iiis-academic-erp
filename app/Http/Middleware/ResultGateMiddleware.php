<?php

namespace App\Http\Middleware;

use App\Services\Results\ReleaseScopeResolver;
use App\Services\Results\ResultGate;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `result.gate:<CAPABILITY>` (alias registered in bootstrap/app.php). Asks ResultGate whether the release of the request's
 * (branch, year, round) opens the capability; otherwise 422 `gate_denied` {capability, release_state, required_state}
 * (`deadline_passed` for an appeal after its deadline). A foreign branch is a 404 before the gate is consulted.
 */
class ResultGateMiddleware
{
    public function __construct(private readonly ResultGate $gate, private readonly ReleaseScopeResolver $scope) {}

    public function handle(Request $request, Closure $next, string $capability): Response
    {
        ['branch' => $branch, 'year' => $year, 'round' => $round] = $this->scope->resolve($request);
        $this->gate->assert($branch, $year, $round, $capability);

        return $next($request);
    }
}
