<?php

namespace App\Http\Controllers;

use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Support\Modules\TestGate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class TestGateController extends Controller
{
    public function show()
    {
        abort_unless(TestGate::enabled(), 404);
        abort_unless(TestGate::mayEnter(), 403, 'ليست لك صلاحية دخول قسم الدراسة والامتحانات.');

        return response()
            ->view('test_gate.form', ['unlocked' => TestGate::unlocked()])
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Cache-Control', 'no-store, private');
    }

    public function unlock(Request $request)
    {
        abort_unless(TestGate::enabled(), 404);
        abort_unless(TestGate::mayEnter(), 403, 'ليست لك صلاحية دخول قسم الدراسة والامتحانات.');
        $key = 'studies-test-gate:' . $request->user()->id . ':' . $request->ip();

        if (RateLimiter::tooManyAttempts($key, (int) config('test_gate.max_attempts', 5))) {
            return back()->withErrors(['password' => 'محاولات كثيرة. أعد المحاولة بعد ' . RateLimiter::availableIn($key) . ' ثانية.']);
        }
        if (! TestGate::passwordMatches((string) $request->input('password', ''))) {
            RateLimiter::hit($key, (int) config('test_gate.decay_seconds', 900));

            return back()->withErrors(['password' => 'كلمة السر غير صحيحة.']);
        }

        RateLimiter::clear($key);
        app(AuditLedger::class)->record(new AuditRecord(
            eventType: 'TEST_GATE_UNLOCKED',
            entityType: 'test_gate',
            entityId: 'studies',
            actorId: $request->user()->id,
            description: 'فتح شاشات الدراسة والامتحانات بكلمة السر في هذه الجلسة',
        ));
        $request->session()->regenerate();
        $request->session()->put(TestGate::SESSION_KEY, ['user_id' => $request->user()->id, 'at' => time()]);

        // land on the department page, where the services of this user now show
        return redirect('/?section=studies_hub');
    }

    public function lock(Request $request)
    {
        $request->session()->forget(TestGate::SESSION_KEY);

        return redirect('/');
    }
}
