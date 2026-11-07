<?php

namespace App\Services\Academic;

/** Arabic name folding for course-to-subject matching (research R8): alef forms, taa marbuta, alef maksura, tashkeel, tatweel, spacing. */
final class SubjectNameNormalizer
{
    public static function normalize(string $name): string
    {
        $s = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $name) ?? $name; // tashkeel + tatweel
        $s = strtr($s, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ؤ' => 'و', 'ئ' => 'ي']);
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;

        return trim($s);
    }
}
