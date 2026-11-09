<?php

namespace App\Http\Middleware;

use App\Support\Modules\TestGate;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Closes a group of new routes until this session has entered the test password (see TestGate). */
class RequireTestGate
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! TestGate::allows()) {
            return response()->json([
                'success' => false,
                'code' => 'MODULE_CLOSED',
                'message' => 'هذه الوحدة مغلقة حالياً وقيد الاختبار، ولا تتاح إلا للمكلفين باختبارها.',
            ], 423);
        }

        return $next($request);
    }
}
