<?php

namespace App\Services\Import;

use ZipArchive;

/**
 * The columns of the three official import templates (contracts/templates.md, template_version 1). The header row of
 * every template is these English keys, in this order; the Arabic text is the hidden description row and the
 * instructions sheet. No total or percentage column exists for marks (Principle V: the system computes them).
 *
 * `required` columns must be PRESENT in the header of an uploaded file; a missing one rejects the file before any
 * processing. Optional columns may be absent (an older template that did not have them stays acceptable). `text`
 * columns are formatted as text in the template so Excel never turns a long number into a float.
 */
final class TemplateSpec
{
    public const ROW_TYPE = ['students' => 'student', 'enrollments' => 'enrollment', 'marks' => 'mark'];

    public const LABELS = ['students' => 'الطلبة', 'enrollments' => 'القيود السنوية', 'marks' => 'الدرجات'];

    /** Marker written into the workbook's keywords so the version can be read without opening a sheet. */
    public const MARKER = 'iiis-import-template';

    /** @return array<string, array<string, array{ar: string, required: bool, text: bool}>> */
    public static function columns(string $type): array
    {
        $c = static fn (string $ar, bool $required = false, bool $text = false) => ['ar' => $ar, 'required' => $required, 'text' => $text];

        return match ($type) {
            'students' => [
                'identity_national_id' => $c('الرقم الوطني (12 رقماً لليبي) - نص', true, true),
                'identity_passport' => $c('رقم جواز السفر لغير الليبي', false, true),
                'identity_admin_no' => $c('الرقم الإداري', false, true),
                'legacy_study_number' => $c('الرقم الدراسي القديم (9 أو 8 خانات بأصفاره) - نص', true, true),
                'full_name_ar' => $c('الاسم الكامل بالعربية (بديل عن الأسماء المنفصلة)'),
                'first_name' => $c('الاسم الأول', true),
                'father_name' => $c('اسم الأب', true),
                'grandfather_name' => $c('اسم الجد'),
                'family_name' => $c('اللقب', true),
                'mother_name' => $c('اسم الأم'),
                'gender_code' => $c('رمز الجنس (من ورقة الرموز)', true),
                'birth_date' => $c('تاريخ الميلاد (سنة-شهر-يوم) - إلزامي', true),
                'birth_place' => $c('مكان الميلاد'),
                'nationality' => $c('الجنسية'),
                'phone' => $c('الهاتف', false, true),
                'address' => $c('العنوان'),
                'status_note' => $c('ملاحظات الحالة'),
            ],
            'enrollments' => [
                'student_key' => $c('هوية الطالب: الوطني ثم الجواز ثم الإداري ثم القديم - نص', true, true),
                'academic_year' => $c('العام الدراسي مثل 2018-2019', true),
                'study_level' => $c('المستوى (1 إلى 3)', true),
                'branch_code' => $c('رمز المعهد (من ورقة الرموز)', true),
                'enrollment_type_code' => $c('رمز صفة القيد (1 نظامي، 2 انتساب)', true),
                'section_code' => $c('رمز الشعبة'),
                'seat_number' => $c('رقم الجلوس', false, true),
                'annual_status' => $c('حالة القيد السنوية'),
                'official_result' => $c('النتيجة الرسمية المعلنة (للحفظ كما صدرت)'),
                'official_percentage' => $c('النسبة الرسمية (للمقارنة فقط)'),
                'official_total' => $c('المجموع الرسمي (للمقارنة فقط)'),
            ],
            'marks' => [
                'student_key' => $c('هوية الطالب: الوطني ثم الجواز ثم الإداري ثم القديم - نص', true, true),
                'academic_year' => $c('العام الدراسي مثل 2018-2019', true),
                'study_level' => $c('المستوى (1 إلى 3)', true),
                'subject_code' => $c('رمز المقرر الرسمي (من ورقة الرموز)', true),
                'subject_name_historical' => $c('اسم المقرر القديم عند غياب الرمز'),
                'subject_max_mark' => $c('الدرجة الكبرى للمقرر القديم'),
                'term' => $c('الفصل: S1 أو S2 أو ANNUAL', true),
                'round' => $c('الدور: 1 أول، 2 ثانٍ', true),
                'coursework_mark' => $c('درجة أعمال السنة', true),
                'exam_mark' => $c('درجة الامتحان', true),
                'absence_flag' => $c('رمز الغياب كما ورد في الملف القديم (يُحفظ للمرجعية فقط ولا يؤثر في أي حساب أو حالة)', true),
            ],
            default => throw new \InvalidArgumentException("نوع قالب غير معروف: {$type}"),
        };
    }

    /** @return string[] */
    public static function headers(string $type): array
    {
        return array_keys(self::columns($type));
    }

    /** @return string[] */
    public static function required(string $type): array
    {
        return array_keys(array_filter(self::columns($type), static fn (array $c) => $c['required']));
    }

    /** @return string[] columns that hold long numbers and must stay text */
    public static function textColumns(string $type): array
    {
        return array_keys(array_filter(self::columns($type), static fn (array $c) => $c['text']));
    }

    /** What the keywords of a generated workbook say: "iiis-import-template;type=students;version=1". */
    public static function marker(string $type, int $version): string
    {
        return self::MARKER . ';type=' . $type . ';version=' . $version;
    }

    /**
     * The template version written into an .xlsx, or null when the file has no marker (a CSV, or a workbook not made
     * from our template). Reads only docProps/core.xml, never a sheet.
     *
     * @return array{type: string, version: int}|null
     */
    public static function probe(string $path): ?array
    {
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'xlsx') {
            return null;
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return null;
        }
        $core = $zip->getFromName('docProps/core.xml');
        $zip->close();
        if (! is_string($core) || preg_match('/' . preg_quote(self::MARKER, '/') . ';type=([a-z]+);version=(\d+)/', $core, $m) !== 1) {
            return null;
        }

        return ['type' => $m[1], 'version' => (int) $m[2]];
    }
}
