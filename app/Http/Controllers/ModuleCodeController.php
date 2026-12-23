<?php

namespace App\Http\Controllers;

use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Support\Modules\ModuleCode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/** The page that asks the general manager for the access code of the teachers department while it is closed (see ModuleCode). */
class ModuleCodeController extends Controller
{
    private const MODULE = 'teachers_affairs';
    private const HOME = '/?section=service_frame&open=/teachers';

    public function show()
    {
        if (! ModuleCode::required(self::MODULE) || ModuleCode::entered(self::MODULE)) {
            return redirect(self::HOME);
        }
        abort_unless(ModuleCode::mayEnter(self::MODULE), 403, 'القسم مغلق حالياً.');

        return response()->view('module_code')->header('X-Robots-Tag', 'noindex, nofollow')->header('Cache-Control', 'no-store, private');
    }

    public function enter(Request $request)
    {
        abort_unless(ModuleCode::mayEnter(self::MODULE), 403, 'القسم مغلق حالياً.');
        $key = 'module-code:' . self::MODULE . ':' . $request->user()->id;

        if (RateLimiter::tooManyAttempts($key, 5)) {
            return redirect()->route('teachers-code.show')->withErrors(['code' => 'محاولات كثيرة. أعد المحاولة بعد ' . (int) ceil(RateLimiter::availableIn($key) / 60) . ' دقيقة.']);
        }
        $code = $request->input('code');
        if (! is_string($code) || ! ModuleCode::matches(self::MODULE, trim($code))) {
            RateLimiter::hit($key, 900);

            return redirect()->route('teachers-code.show')->withErrors(['code' => 'الرمز غير صحيح.']);
        }

        RateLimiter::clear($key);
        app(AuditLedger::class)->record(new AuditRecord(
            eventType: 'TEST_GATE_UNLOCKED', entityType: 'test_gate', entityId: self::MODULE, actorId: $request->user()->id,
            description: 'دخول قسم شؤون المعلمين بالرمز في هذه الجلسة',
        ));
        $request->session()->regenerate();
        ModuleCode::remember(self::MODULE);

        return redirect(self::HOME);
    }
}
