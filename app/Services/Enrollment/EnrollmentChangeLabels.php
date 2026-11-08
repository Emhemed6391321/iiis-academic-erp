<?php

namespace App\Services\Enrollment;

/** Arabic wording for enrollment-change codes, so no raw code reaches a page. */
final class EnrollmentChangeLabels
{
    private const TYPE = [
        'EXCEPTIONAL_YEAR' => 'سنة استثنائية',
        'SUSPENSION' => 'إيقاف قيد',
        'RESUME' => 'استئناف قيد بعد إيقاف',
        'WITHDRAWAL' => 'سحب ملف',
        'TYPE_CHANGE' => 'تغيير صفة القيد للعام القادم',
    ];

    private const STATUS = [
        'SUGGESTED' => 'مقترح تلقائياً',
        'PENDING_HQ' => 'بانتظار الإدارة العامة',
        'APPROVED' => 'معتمد ولم يُنفَّذ بعد',
        'APPLIED' => 'منفَّذ',
        'REJECTED' => 'مرفوض',
        'CANCELLED' => 'ملغى',
    ];

    private const ORIGIN = ['MANUAL' => 'طلب من الفرع', 'AUTO_SUGGESTED' => 'اقتراح تلقائي'];

    private const ENROLLMENT_TYPE = ['REGULAR' => 'نظامي', 'INTISAB' => 'انتساب'];

    private const SUGGESTION = [
        'FAIL_FAIL' => 'رسوب عامين متتاليين',
        'DROPOUT_DROPOUT' => 'انقطاع عامين متتاليين',
        'FAIL_DROPOUT' => 'رسوب وانقطاع في عامين متتاليين',
    ];

    public static function type(?string $code): string
    {
        return self::TYPE[$code] ?? '-';
    }

    public static function status(?string $code): string
    {
        return self::STATUS[$code] ?? '-';
    }

    public static function origin(?string $code): string
    {
        return self::ORIGIN[$code] ?? '-';
    }

    public static function enrollmentType(?string $code): string
    {
        return self::ENROLLMENT_TYPE[$code] ?? '-';
    }

    public static function suggestion(?string $code): string
    {
        return self::SUGGESTION[$code] ?? '-';
    }

    /** @return array<string, string> */
    public static function types(): array
    {
        return self::TYPE;
    }

    /** @return array<string, string> */
    public static function statuses(): array
    {
        return self::STATUS;
    }
}
