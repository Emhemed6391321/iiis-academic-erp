<?php

namespace App\Services\Reports;

/** Arabic wording for the codes the reports carry, so no raw code reaches a page (INTEGRATION: no raw codes visible). */
final class ReportLabels
{
    private const OUTCOME = [
        'PASSED' => 'ناجح', 'FAILED' => 'راسب', 'ABSENT' => 'غائب', 'ABSENT_EXCUSED' => 'غائب بعذر',
        'TRANSFERRED' => 'منقول', 'PENDING' => 'بانتظار دور لاحق',
    ];

    private const APPROVAL = ['APPROVED' => 'معتمد', 'PRELIMINARY' => 'أولي', 'NONE' => 'غير متاح'];

    private const GENDER = ['MALE' => 'ذكور', 'FEMALE' => 'إناث', 'ALL' => 'الكل', 'UNKNOWN' => 'غير مسجل'];

    public static function outcome(?string $code): string
    {
        return self::OUTCOME[$code] ?? '-';
    }

    public static function approval(?string $code): string
    {
        return self::APPROVAL[$code] ?? '-';
    }

    public static function gender(?string $code): string
    {
        return self::GENDER[$code] ?? '-';
    }
}
