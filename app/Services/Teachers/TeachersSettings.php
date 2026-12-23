<?php

namespace App\Services\Teachers;

use App\Models\AdministrativeSetting;
use App\Services\AdminSettingsService;

/** The department's two settings, kept in administrative_settings (group `teachers`). */
class TeachersSettings
{
    public const QUOTA = 'teachers.default_weekly_quota';
    public const TRANSFER_WINDOW = 'teachers.transfer_window_open';

    /** Weekly lessons expected of a teacher whose file sets no quota of its own; editable in the settings page. */
    public static function defaultQuota(): int
    {
        return (int) (AdministrativeSetting::query()->where('key', self::QUOTA)->value('value') ?? 16);
    }

    /** While closed, branches cannot ask for a transfer; the general administration still can. */
    public static function transferWindowOpen(): bool
    {
        return (AdministrativeSetting::query()->where('key', self::TRANSFER_WINDOW)->value('value') ?? '1') === '1';
    }

    public static function save(int $quota, bool $windowOpen, int $userId): void
    {
        AdminSettingsService::setSetting(self::QUOTA, (string) $quota, 'teachers', 'النصاب الأسبوعي العام للمعلم (حصة)', 'string', $userId);
        AdminSettingsService::setSetting(self::TRANSFER_WINDOW, $windowOpen ? '1' : '0', 'teachers', 'استقبال طلبات نقل المعلمين من الفروع', 'string', $userId);
    }
}
