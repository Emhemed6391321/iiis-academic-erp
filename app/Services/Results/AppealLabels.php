<?php

namespace App\Services\Results;

/** Arabic wording for appeal statuses, review outcomes and decisions, so no raw code reaches a page. */
final class AppealLabels
{
    private const STATUS = [
        'FILED' => 'مقدّم',
        'UNDER_REVIEW' => 'قيد المراجعة في الفرع',
        'ESCALATED' => 'محال إلى الإدارة العامة',
        'DECIDED' => 'تم البت فيه',
    ];

    private const REVIEW_OUTCOME = [
        'PENDING' => 'لم تتم مراجعته',
        'CONFIRMED' => 'الدرجة صحيحة',
        'CORRECTION' => 'تصحيح الدرجة',
    ];

    private const DECISION = [
        'CONFIRMED' => 'تثبيت النتيجة',
        'CORRECTION' => 'تصحيح الدرجات المطعون فيها',
    ];

    private const UNLOCK = [
        'PENDING' => 'طلب التصحيح بانتظار القرار',
        'APPROVED' => 'الخانة مفتوحة للتصحيح',
        'CONSUMED' => 'تم التصحيح وإعادة الاحتساب',
        'REJECTED' => 'رُفض طلب التصحيح',
        'CANCELLED' => 'سُحب طلب التصحيح',
    ];

    public static function status(?string $code): string
    {
        return self::STATUS[$code] ?? '-';
    }

    public static function reviewOutcome(?string $code): string
    {
        return self::REVIEW_OUTCOME[$code] ?? '-';
    }

    public static function decision(?string $code): string
    {
        return self::DECISION[$code] ?? '-';
    }

    public static function unlock(?string $code): string
    {
        return self::UNLOCK[$code] ?? '-';
    }

    /** @return array<string, string> */
    public static function statuses(): array
    {
        return self::STATUS;
    }
}
