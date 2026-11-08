<?php

namespace App\Services\Results;

/** Arabic wording for release states and gate capabilities, so no raw code reaches a page. */
final class ReleaseLabels
{
    private const STATE = [
        'NONE' => 'لم تُرسل بعد',
        'BRANCH_READY' => 'جاهزة من الفرع (مبدئية)',
        'CENTRAL_APPROVED' => 'معتمدة مركزياً',
        'ANNOUNCED' => 'معلنة',
    ];

    private const CAPABILITY = [
        'GENERAL_SHEET' => 'الكشف العام',
        'PASS_FAIL_LISTS' => 'قوائم الناجحين والراسبين',
        'SUCCESS_SHEETS' => 'كشوف النجاح',
        'OFFICIAL_DOCUMENTS' => 'الوثائق الرسمية',
        'ROLLOVER' => 'الترحيل السنوي',
        'APPEAL_FILING' => 'تقديم الطعون',
    ];

    public static function state(?string $code): string
    {
        return self::STATE[$code ?? 'NONE'] ?? '-';
    }

    public static function capability(?string $code): string
    {
        return self::CAPABILITY[$code] ?? '-';
    }
}
