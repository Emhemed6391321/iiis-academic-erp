<?php

namespace App\Support\Modules;

use App\Models\AdministrativeSetting;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Fail-closed on/off switch for the new studies-and-exams modules (INTEGRATION 2, finding K-4).
 * State: administrative_settings key `modules.feature_switches`, a JSON map {"marks_entry": true}. Only the literal
 * boolean true opens a key; anything else (no row, bad JSON, wrong type, database error) leaves it closed.
 * A module that is not listed in config/feature_modules.php is not decided here (the legacy CLOSED_MODULES constant
 * and open modules stay as they are).
 */
final class FeatureSwitch
{
    public const SETTING_KEY = 'modules.feature_switches';

    /** @return string[] */
    public static function keys(): array
    {
        return array_keys((array) config('feature_modules.keys', []));
    }

    public static function isKnown(string $module): bool
    {
        return in_array($module, self::keys(), true);
    }

    /** True for a listed key that is not explicitly open; false for any module this switch does not own. */
    public static function isClosed(string $module): bool
    {
        if (! self::isKnown($module)) {
            return false;
        }

        if (self::readMap()[$module] ?? false) {
            return false;
        }

        // 2.18.5: the general manager sees a closed module, to prepare it, while it stays closed for everyone else.
        // A module with an access code (ModuleCode) asks for it first.
        if (self::viewerIsGeneralManager()) {
            return ModuleCode::required($module) && ! ModuleCode::entered($module);
        }

        // A tester who entered the temporary password sees the module open in their own session only; the stored state is untouched.
        return ModuleCode::required($module) || ! TestGate::unlocked();
    }

    private static function viewerIsGeneralManager(): bool
    {
        try {
            return (bool) Auth::user()?->isSuperAdmin();
        } catch (Throwable) {
            return false;
        }
    }

    public static function isOpen(string $module): bool
    {
        return self::isKnown($module) && ! self::isClosed($module);
    }

    /**
     * 2.18.5: the stored state alone, whoever is looking. For behaviour that touches everybody rather than what one user sees:
     * retiring a legacy flow, handing legacy certificates to the new issuance, listeners that compute on approval.
     */
    public static function isOpenForEveryone(string $module): bool
    {
        return self::isKnown($module) && (self::readMap()[$module] ?? false) === true;
    }

    /** @return array<string, bool> every known key with its effective state (true = open) */
    public static function state(): array
    {
        $map = self::readMap();
        $out = [];
        foreach (self::keys() as $key) {
            $out[$key] = ($map[$key] ?? false) === true;
        }

        return $out;
    }

    /** Stores the new state of one key. Callers audit it (FeatureSwitchController) inside the same transaction. */
    public static function set(string $module, bool $open, ?int $userId = null): void
    {
        $map = self::readMap();
        $map[$module] = $open;
        $row = AdministrativeSetting::firstOrNew(['key' => self::SETTING_KEY]);
        $row->forceFill([
            'value' => json_encode($map, JSON_UNESCAPED_UNICODE),
            'setting_group' => 'modules',
            'type' => 'json',
            'label' => 'مفاتيح تفعيل الوحدات الجديدة',
            'updated_by' => $userId,
        ])->save();
    }

    /** @return array<string, bool> only the entries whose value is a real boolean; any failure yields an empty map */
    private static function readMap(): array
    {
        try {
            $raw = AdministrativeSetting::query()->where('key', self::SETTING_KEY)->value('value');
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (! is_array($decoded)) {
                return [];
            }

            return array_filter($decoded, fn ($v) => is_bool($v));
        } catch (Throwable) {
            return [];
        }
    }
}
