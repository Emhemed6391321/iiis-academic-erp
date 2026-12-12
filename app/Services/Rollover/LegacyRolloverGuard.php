<?php

namespace App\Services\Rollover;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FR-042 / K-10: while the setting rollover_v2 is '1' the legacy progression (SettingsController::simulateStudentProgression /
 * executeStudentProgression, which rewrite the student record in place) answers 410 Gone and mutates nothing. The legacy code is
 * kept, not deleted. A missing row or any other value leaves the legacy untouched (documented as unsupported); the feature migration
 * seeds the row ON.
 */
final class LegacyRolloverGuard
{
    public const SETTING = 'rollover_v2';

    public static function active(): bool
    {
        if (! Schema::hasTable('system_central_settings')) {
            return false;
        }
        $value = DB::table('system_central_settings')->where('setting_key', self::SETTING)->value('setting_value');
        if ($value === null || ! in_array(strtolower((string) $value), ['1', 'true', 'on'], true)) {
            return false;
        }

        // The legacy screen is retired only once the new rollover is actually usable: while the results_rollover module is
        // still closed (the default after deploy), the office keeps the old yearly progression instead of having none at all.
        return \App\Support\Modules\FeatureSwitch::isOpenForEveryone('results_rollover');
    }

    public static function response(): JsonResponse
    {
        return response()->json([
            'success' => false, 'status' => 'error', 'code' => 'LEGACY_ROLLOVER_DISABLED',
            'message' => 'الترحيل السنوي القديم متوقف؛ استخدم شاشة الترحيل السنوي الجديدة (خطة، نسخة احتياطية، تنفيذ، مطابقة).',
        ], 410);
    }
}
