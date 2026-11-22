<?php

namespace App\Support;

/**
 * The logo printed on official documents, as a data URI: an archived document carries it inside its own bytes, so it prints the same
 * years later without any outside file. The file is resources/documents/logo.png (circular, transparent corners).
 */
class DocumentLogo
{
    private static ?string $uri = null;

    public static function dataUri(): string
    {
        if (self::$uri === null) {
            $file = resource_path('documents/logo.png');
            self::$uri = is_file($file) ? 'data:image/png;base64,' . base64_encode((string) file_get_contents($file)) : '';
        }

        return self::$uri;
    }
}
