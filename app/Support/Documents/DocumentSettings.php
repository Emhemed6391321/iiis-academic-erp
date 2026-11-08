<?php

namespace App\Support\Documents;

use App\Models\AdministrativeSetting;
use Throwable;

/**
 * Effective values of the documents settings: an administrative setting row wins over config/documents.php; anything unreadable or
 * invalid falls back to the safe default (renderer `html`). K-3: the old `use_new_issuance` flag is gone; the module switch decides.
 */
final class DocumentSettings
{
    public const RENDERERS = ['html', 'mpdf'];

    public static function renderer(): string
    {
        $value = self::read('documents.renderer') ?? (string) config('documents.renderer', 'html');

        return in_array($value, self::RENDERERS, true) ? $value : 'html';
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
