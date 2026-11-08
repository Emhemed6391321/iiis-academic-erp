<?php

namespace App\Services\Rollover;

/** Arabic wording for rollover codes, so no raw code reaches a page (INTEGRATION: no raw codes visible). */
final class RolloverLabels
{
    private const OUTCOME = [
        'PROMOTE' => 'نقل إلى المستوى التالي',
        'REPEAT' => 'إعادة السنة',
        'GRADUATE' => 'تخرج',
        'BLOCKED' => 'محجوب عن الترحيل',
        'EXCEPTIONAL' => 'سنة استثنائية بقرار',
        'RESUME' => 'استئناف بعد إيقاف',
        'DEFER' => 'مؤجل (قيد موقوف)',
        'NONE' => 'خارج الترحيل',
    ];

    private const BLOCK = [
        'NOT_CENTRAL_APPROVED' => 'النتيجة غير معتمدة مركزياً',
        'INCOMPLETE' => 'النتيجة غير مكتملة',
        'OPEN_APPEAL' => 'طعن مفتوح',
        'PENDING_CHANGE_REQUEST' => 'طلب تغيير قيد معلّق',
        'TWO_CONSECUTIVE_FAILS' => 'رسوب عامين متتاليين',
        'DROPOUT' => 'منقطع أو غير مؤكد القيد',
    ];

    private const ITEM_STATUS = [
        'PENDING' => 'بانتظار التنفيذ', 'DONE' => 'تم', 'ERROR' => 'خطأ', 'SKIPPED' => 'لا يُرحَّل', 'REVERTED' => 'مُتراجَع عنه',
    ];

    private const RUN_STATUS = [
        'PLANNED' => 'مخطط', 'RUNNING' => 'قيد التنفيذ', 'PAUSED' => 'متوقف مؤقتاً', 'COMPLETED' => 'مكتمل',
        'COMPLETED_WITH_ERRORS' => 'مكتمل مع أخطاء', 'CANCELLED' => 'ملغى', 'REVERTED' => 'مُتراجَع عنه',
    ];

    private const ENROLLMENT_TYPE = ['REGULAR' => 'انتظام', 'INTISAB' => 'انتساب'];

    public static function outcome(?string $code): string
    {
        return self::OUTCOME[$code] ?? '-';
    }

    public static function block(?string $code): string
    {
        return $code === null ? '' : (self::BLOCK[$code] ?? '-');
    }

    public static function itemStatus(?string $code): string
    {
        return self::ITEM_STATUS[$code] ?? '-';
    }

    public static function runStatus(?string $code): string
    {
        return self::RUN_STATUS[$code] ?? '-';
    }

    public static function enrollmentType(?string $code): string
    {
        return self::ENROLLMENT_TYPE[$code] ?? '-';
    }

    /** @return array<string, string> */
    public static function outcomes(): array
    {
        return self::OUTCOME;
    }
}
