<?php

namespace App\Services\Rollover;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * FR-042 / K-10: the legacy progression (SettingsController::simulateStudentProgression / executeStudentProgression) answers
 * 410 Gone and mutates nothing, whether or not the results_rollover module is open: it judges students by the empty legacy table
 * student_grades, so it would promote or graduate everybody. The code is kept, reachable only with an explicit rollover_v2 = 0.
 */
final class LegacyRolloverGuard
{
    public const SETTING = 'rollover_v2';

    public static function active(): bool
    {
        $value = DB::table('system_central_settings')->where('setting_key', self::SETTING)->value('setting_value');

        return ! in_array(strtolower((string) $value), ['0', 'false', 'off'], true);
    }

    public static function response(): JsonResponse
    {
        return response()->json([
            'success' => false, 'status' => 'error', 'code' => 'LEGACY_ROLLOVER_DISABLED',
            'message' => 'الترحيل السنوي القديم متوقف. الترحيل من شاشة «الترفيع السنوي وتجديد الانتساب» بعد فتح وحدتها.',
        ], 410);
    }
}
