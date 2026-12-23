<?php

namespace App\Support\Modules;

use Illuminate\Support\Facades\Auth;

/**
 * An access code on a module that is still closed (config/feature_modules.php `code_hashes`): the general manager must type it before
 * the closed module opens, for that user, in that browser session, for eight hours. It has no effect once the module is open for everyone.
 */
final class ModuleCode
{
    private const TTL_SECONDS = 8 * 3600;

    public static function required(string $module): bool
    {
        return self::hash($module) !== '' && ! FeatureSwitch::isOpenForEveryone($module);
    }

    /** Who may type the code: only an account that would see the closed module anyway. */
    public static function mayEnter(string $module): bool
    {
        return self::required($module) && (bool) Auth::user()?->isSuperAdmin();
    }

    public static function entered(string $module): bool
    {
        if (! request()->hasSession()) {
            return false;
        }
        $entry = request()->session()->get(self::sessionKey($module));

        // the hash is part of the entry: changing the code on the server closes the sessions opened with the old one
        return is_array($entry) && Auth::id() !== null
            && (int) ($entry['user_id'] ?? 0) === (int) Auth::id()
            && hash_equals(sha1(self::hash($module)), (string) ($entry['code'] ?? ''))
            && time() < (int) ($entry['at'] ?? 0) + self::TTL_SECONDS;
    }

    public static function matches(string $module, string $code): bool
    {
        return $code !== '' && password_verify($code, self::hash($module));
    }

    public static function remember(string $module): void
    {
        request()->session()->put(self::sessionKey($module), ['user_id' => Auth::id(), 'at' => time(), 'code' => sha1(self::hash($module))]);
    }

    private static function hash(string $module): string
    {
        return (string) config("feature_modules.code_hashes.{$module}", '');
    }

    private static function sessionKey(string $module): string
    {
        return "module_code_{$module}";
    }
}
