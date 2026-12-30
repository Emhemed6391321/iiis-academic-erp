<?php

namespace App\Services\Import;

/**
 * The validation codes of contracts/validation-codes.md: severity and the Arabic wording. Every message names the row of
 * the ORIGINAL file, the column, the value and the reason (FR-008). Blockers stop approval; warnings need an
 * acknowledgement. The code itself is for support and sorting; screens show the Arabic text.
 */
final class ValidationCatalog
{
    public const BLOCKER = 'blocker';

    public const WARNING = 'warning';

    /** code => [severity, short Arabic label] */
    public const CODES = [
        'E_TEMPLATE_VERSION' => ['blocker', 'قالب غير متوافق'],
        'E_MISSING_COLUMN' => ['blocker', 'عمود ناقص'],
        'E_SCI_NOTATION' => ['blocker', 'رقم بصيغة علمية'],
        'E_TYPE' => ['blocker', 'قيمة غير صالحة'],
        'E_CODE_UNKNOWN' => ['blocker', 'رمز غير معروف'],
        'E_SUBJECT_UNMAPPED' => ['blocker', 'مقرر قديم غير مربوط'],
        'E_DUP_IN_FILE' => ['blocker', 'تكرار داخل الملف'],
        'E_DUP_LIVE' => ['blocker', 'سجل موجود مسبقاً في النظام'],
        'E_MARK_GT_MAX' => ['blocker', 'درجة أكبر من الدرجة الكبرى'],
        'E_IDENTITY_CONFLICT' => ['blocker', 'تعارض في الهوية'],
        'E_NATIONAL_ID_FORMAT' => ['blocker', 'صيغة الرقم الوطني'],
        'E_ENROLLMENT_MISSING' => ['blocker', 'قيد أو طالب غير موجود'],
        'E_FUTURE_YEAR' => ['blocker', 'عام خارج النطاق'],
        'E_YEAR_ORDER' => ['blocker', 'مستوى لا يتسق'],
        'E_EXEC_CONFLICT' => ['blocker', 'تعذّر التنفيذ بسبب تعارض'],
        'E_VOIDED_PERSON' => ['blocker', 'شخص من دفعة جرى التراجع عنها'],
        'E_RESULT_UNKNOWN' => ['blocker', 'نتيجة رسمية غير معروفة'],
        'W_RESULT_UNMAPPED' => ['warning', 'نتيجة رسمية غير مصنّفة'],
        'W_STATUS_BLANK' => ['warning', 'حالة القيد السنوية فارغة'],
        'W_LEGACY_FORMAT' => ['warning', 'صيغة الرقم القديم'],
        'W_LEGACY_ONLY' => ['warning', 'الهوية بالرقم القديم فقط'],
        'W_NO_RULESET' => ['warning', 'لا قواعد منشورة للعام'],
        'W_MISSING_SUBJECTS' => ['warning', 'مقررات ناقصة'],
        'W_EXTRA_SUBJECTS' => ['warning', 'مقررات خارج حزمة القواعد'],
        'W_NAME_DATE_MATCH' => ['warning', 'تطابق مقارب بالاسم والميلاد'],
        'W_DUP_FILE' => ['warning', 'ملف مكرر'],
        'W_ABSENCE_FLAG' => ['warning', 'رمز غياب للمراجعة'],
        'W_BRANCH_CLOSED' => ['warning', 'معهد مغلق حالياً'],
        'W_NO_ACADEMIC_NUMBER' => ['warning', 'بلا رقم أكاديمي جديد'],
    ];

    public static function severity(string $code): string
    {
        return self::CODES[$code][0] ?? self::BLOCKER;
    }

    public static function label(string $code): string
    {
        return self::CODES[$code][1] ?? $code;
    }

    public static function severityLabel(string $severity): string
    {
        return $severity === self::WARNING ? 'تحذير' : 'خطأ حاجب';
    }

    /** "الصف 12، العمود branch_code، القيمة «999»: السبب" (row 0 = a problem with the whole file). */
    public static function message(int $fileRow, ?string $column, ?string $value, string $reason): string
    {
        $where = $fileRow > 0 ? "الصف {$fileRow}" : 'الملف';
        if ($column !== null && $column !== '') {
            $where .= "، العمود {$column}";
        }
        if ($value !== null && $value !== '') {
            $where .= '، القيمة «' . mb_substr($value, 0, 120) . '»';
        }

        return $where . ': ' . $reason;
    }
}
