<?php

namespace App\Support\Documents;

use App\Models\AdministrativeSetting;
use Throwable;

/**
 * Effective values of the documents settings: an administrative setting row wins over config/documents.php; anything unreadable or
 * invalid falls back to the safe default (renderer `html`, legacy print flow).
 */
final class DocumentSettings
{
    public const RENDERERS = ['html', 'mpdf'];

    public static function renderer(): string
    {
        $value = self::read('documents.renderer') ?? (string) config('documents.renderer', 'html');

        return in_array($value, self::RENDERERS, true) ? $value : 'html';
    }

    public static function useNewIssuance(): bool
    {
        $value = self::read('documents.use_new_issuance');
        if ($value === null) {
            return (bool) config('documents.use_new_issuance', false);
        }

        return in_array(strtolower($value), ['1', 'true', 'on', 'yes'], true);
    }

    private static function read(string $key): ?string
    {
        try {
            $value = AdministrativeSetting::query()->where('key', $key)->value('value');

            return is_string($value) && $value !== '' ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }
}
