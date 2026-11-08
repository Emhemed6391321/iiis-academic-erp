<?php

namespace App\Services\Results;

/** Arabic wording for stored result codes, so no raw code reaches a page (INTEGRATION: no raw codes visible). */
final class ResultLabels
{
    private const OUTCOME = [
        'PROMOTED' => 'ناجح - منقول للمستوى التالي',
        'GRADUATED' => 'ناجح - متخرج',
        'FAILED' => 'راسب',
        'SECOND_ROUND' => 'مؤهل للدور الثاني',
        'SPECIAL_EXAM' => 'مؤهل للامتحان الخاص',
        'SUPPLEMENTARY' => 'مؤهل لامتحان الملحق',
        'REPEAT' => 'إعادة السنة',
    ];

    private const STATE = [
        'COMPUTED' => 'محتسبة',
        'STALE' => 'تحتاج إلى إعادة احتساب',
        'APPROVED' => 'معتمدة',
    ];

    private const SUBJECT_OUTCOME = [
        'PASS' => 'ناجح',
        'FAIL' => 'راسب',
        'ABSENT' => 'غائب',
        'EXEMPT' => 'معفى',
        'PENDING_ROUND' => 'بانتظار الدور',
    ];

    private const ROUND = [
        'FIRST' => 'الدور الأول',
        'SECOND' => 'الدور الثاني',
        'SPECIAL' => 'الامتحان الخاص',
        'SUPPLEMENTARY' => 'امتحان الملحق',
        'FINAL' => 'النتيجة النهائية',
    ];

    private const ENROLLMENT_TYPE = ['REGULAR' => 'انتظام', 'INTISAB' => 'انتساب'];

    private const SUGGESTION = [
        'INTISAB_CONVERSION' => 'اقتراح: التحويل إلى الانتساب',
        'EXCEPTIONAL_YEAR' => 'اقتراح: سنة استثنائية',
    ];

    private const ASSIGNMENT_STATUS = ['PROPOSED' => 'بانتظار التأكيد', 'CONFIRMED' => 'مؤكدة', 'CANCELLED' => 'ملغاة'];

    private const ASSIGNMENT_REASON = [
        'FAILED' => 'رسوب في المقررات',
        'EXCUSED_ABSENCE' => 'غياب بعذر مقبول',
        'POLICY_SUPPLEMENTARY' => 'رسوب في الدور الثاني - دور تكميلي حسب إعداد العام',
    ];

    public static function assignmentStatus(?string $code): string
    {
        return self::ASSIGNMENT_STATUS[$code] ?? '-';
    }

    public static function assignmentReason(?string $code): string
    {
        return self::ASSIGNMENT_REASON[$code] ?? '-';
    }

    public static function outcome(?string $code): string
    {
        return self::OUTCOME[$code] ?? '-';
    }

    public static function state(?string $code): string
    {
        return self::STATE[$code] ?? '-';
    }

    public static function subjectOutcome(?string $code): string
    {
        return self::SUBJECT_OUTCOME[$code] ?? '-';
    }

    public static function round(?string $code): string
    {
        return self::ROUND[$code] ?? '-';
    }

    public static function enrollmentType(?string $code): string
    {
        return self::ENROLLMENT_TYPE[$code] ?? '-';
    }

    public static function suggestion(?string $code): string
    {
        return self::SUGGESTION[$code] ?? 'اقتراح للمراجعة';
    }

    /** @return array<string, string> outcome code => Arabic label (for filters) */
    public static function outcomes(): array
    {
        return self::OUTCOME;
    }
}
