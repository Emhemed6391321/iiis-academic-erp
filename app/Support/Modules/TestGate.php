<?php

namespace App\Support\Modules;

use Illuminate\Support\Facades\Auth;

/**
 * Temporary password gate for the new studies-and-exams screens (config/test_gate.php). Unlocking belongs to one signed-in user
 * in one browser session and expires; it never changes stored module state, so everyone else keeps the screens they have today.
 */
final class TestGate
{
    public const SESSION_KEY = 'studies_test_gate';

    public static function enabled(): bool
    {
        return (bool) config('test_gate.enabled', false);
    }

    /** True when the gate does not stand in the way of this request. */
    public static function allows(): bool
    {
        return ! self::enabled() || self::unlocked();
    }

    /** The matrix permission that lets a role see the department and type the password while the gate is on. */
    public const ACCESS_PERMISSION = 'studies.access';

    /** True when this user may type the password: the gate is on and their role holds the department permission. */
    public static function mayEnter(): bool
    {
        return self::enabled() && (bool) Auth::user()?->hasPermission(self::ACCESS_PERMISSION);
    }

    public static function unlocked(): bool
    {
        if (! self::enabled() || ! request()->hasSession()) {
            return false;
        }
        $entry = request()->session()->get(self::SESSION_KEY);
        $userId = Auth::id();

        // the permission is asked again on every request: unticking it in the matrix closes an open session at once
        return is_array($entry) && $userId !== null && self::mayEnter()
            && (int) ($entry['user_id'] ?? 0) === (int) $userId
            && time() < (int) ($entry['at'] ?? 0) + ((int) config('test_gate.ttl_hours', 8) * 3600);
    }

    public static function passwordMatches(string $password): bool
    {
        $hash = (string) config('test_gate.password_hash', '');

        return $hash !== '' && $password !== '' && password_verify($password, $hash);
    }
}
