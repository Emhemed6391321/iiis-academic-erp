<?php

namespace App\Services\Documents;

use App\Models\DocumentType;
use App\Models\OfficialDocumentSignatory;

/**
 * Validates a template config against contracts/template-config.schema.json (no JSON-schema library: the schema is small and closed).
 * Free HTML is never accepted, and `{variables}` come from a fixed whitelist per field (research R5).
 */
class TemplateConfigValidator
{
    private const KEYS = ['header', 'title', 'intro_phrase', 'visible_columns', 'show_fields', 'unit_word', 'signature_slots', 'footer_text', 'margins_mm', 'border_color'];

    private const HEADER = ['gov_line' => 80, 'ministry_line' => 120, 'department_line' => 120, 'institute_line_template' => 160];

    private const COLUMNS = ['no', 'subject', 'max', 'min', 'coursework', 'round1', 'round2', 'total'];

    private const FIELDS = ['academic_number', 'mother_name', 'nationality', 'birth_date', 'national_or_passport', 'seat_no', 'branch', 'city', 'section'];

    /** The only variables a title may use; the institute line accepts {branch_name}; every other text accepts none. */
    public const TITLE_VARIABLES = ['{level}', '{year_hijri}', '{year_gregorian}', '{branch_name}', '{enrollment_type}'];

    public const INSTITUTE_VARIABLES = ['{branch_name}'];

    /**
     * @param  array<string, mixed>  $config
     * @return string[] Arabic error messages; empty when valid
     */
    public function errors(array $config, ?DocumentType $type = null): array
    {
        $errors = [];

        foreach (['header', 'title', 'signature_slots'] as $required) {
            if (! array_key_exists($required, $config)) {
                $errors[] = "إعداد القالب ينقصه الحقل: {$required}";
            }
        }
        if ($unknown = array_diff(array_keys($config), self::KEYS)) {
            $errors[] = 'حقول غير معروفة في إعداد القالب: ' . implode('، ', $unknown);
        }

        $this->header($config['header'] ?? [], $errors);
        $this->text($config['title'] ?? '', 'العنوان', 160, self::TITLE_VARIABLES, $errors);
        $this->text($config['intro_phrase'] ?? '', 'العبارة التمهيدية', 400, [], $errors);
        $this->text($config['footer_text'] ?? '', 'نص التذييل', 400, [], $errors);

        foreach (['visible_columns' => self::COLUMNS, 'show_fields' => self::FIELDS] as $key => $allowed) {
            if (array_key_exists($key, $config)) {
                $list = $config[$key];
                if (! is_array($list) || ! array_is_list($list) || count($list) !== count(array_unique($list)) || array_diff($list, $allowed)) {
                    $errors[] = "قيمة غير مسموحة في {$key}.";
                }
            }
        }
        if (array_key_exists('unit_word', $config) && ! in_array($config['unit_word'], ['قسم', 'وحدة'], true)) {
            $errors[] = 'اسم الجهة يجب أن يكون «قسم» أو «وحدة».';
        }
        if (array_key_exists('border_color', $config) && ! preg_match('/^#[0-9a-fA-F]{6}$/', (string) $config['border_color'])) {
            $errors[] = 'لون الإطار غير صالح.';
        }
        if (array_key_exists('margins_mm', $config)) {
            $this->margins($config['margins_mm'], $errors);
        }
        $this->slots($config['signature_slots'] ?? null, $type, $errors);

        return array_values(array_unique($errors));
    }

    /** @param  string[]  $errors */
    private function header(mixed $header, array &$errors): void
    {
        if (! is_array($header)) {
            $errors[] = 'الترويسة غير صالحة.';

            return;
        }
        if ($unknown = array_diff(array_keys($header), [...array_keys(self::HEADER), 'show_logos'])) {
            $errors[] = 'حقول غير معروفة في الترويسة: ' . implode('، ', $unknown);
        }
        foreach (self::HEADER as $key => $max) {
            if (array_key_exists($key, $header)) {
                $this->text($header[$key], "الترويسة ({$key})", $max, $key === 'institute_line_template' ? self::INSTITUTE_VARIABLES : [], $errors);
            }
        }
        if (array_key_exists('show_logos', $header) && ! is_bool($header['show_logos'])) {
            $errors[] = 'خيار الشعارات غير صالح.';
        }
    }

    /**
     * @param  string[]  $allowedVariables
     * @param  string[]  $errors
     */
    private function text(mixed $value, string $label, int $max, array $allowedVariables, array &$errors): void
    {
        if (! is_string($value)) {
            $errors[] = "{$label}: القيمة يجب أن تكون نصاً.";

            return;
        }
        if (mb_strlen($value) > $max) {
            $errors[] = "{$label}: لا يزيد عن {$max} حرفاً.";
        }
        if (preg_match('/[<>]/u', $value)) {
            $errors[] = "{$label}: لا يُسمح بوسوم HTML.";
        }
        if (preg_match_all('/\{[^}]*\}/u', $value, $found)) {
            foreach ($found[0] as $variable) {
                if (! in_array($variable, $allowedVariables, true)) {
                    $errors[] = "{$label}: المتغيّر {$variable} غير مسموح.";
                }
            }
        }
    }

    /** @param  string[]  $errors */
    private function margins(mixed $margins, array &$errors): void
    {
        if (! is_array($margins) || array_diff(array_keys($margins), ['top', 'side', 'bottom'])) {
            $errors[] = 'الهوامش غير صالحة.';

            return;
        }
        foreach ($margins as $value) {
            if (! is_int($value) || $value < 5 || $value > 30) {
                $errors[] = 'الهامش يجب أن يكون بين 5 و30 ملم.';
            }
        }
    }

    /** @param  string[]  $errors */
    private function slots(mixed $slots, ?DocumentType $type, array &$errors): void
    {
        if (! is_array($slots) || ! array_is_list($slots) || count($slots) < 1 || count($slots) > 4) {
            $errors[] = 'عدد خانات التوقيع يجب أن يكون بين 1 و4.';

            return;
        }
        $known = $type ? OfficialDocumentSignatory::query()->where('document_code', $type->signatory_document_code)->pluck('slot_key')->all() : null;
        $seen = [];
        foreach ($slots as $slot) {
            if (! is_array($slot) || ! isset($slot['slot_key']) || ! is_string($slot['slot_key']) || $slot['slot_key'] === '' || mb_strlen($slot['slot_key']) > 60) {
                $errors[] = 'خانة توقيع بلا مفتاح صالح.';

                continue;
            }
            if ($unknown = array_diff(array_keys($slot), ['slot_key', 'required', 'fallback_title'])) {
                $errors[] = 'حقول غير معروفة في خانة التوقيع: ' . implode('، ', $unknown);
            }
            if (array_key_exists('required', $slot) && ! is_bool($slot['required'])) {
                $errors[] = 'حقل «مطلوب» في خانة التوقيع غير صالح.';
            }
            if (array_key_exists('fallback_title', $slot)) {
                $this->text($slot['fallback_title'], 'المسمى الاحتياطي للموقّع', 120, [], $errors);
            }
            if (in_array($slot['slot_key'], $seen, true)) {
                $errors[] = 'خانة التوقيع ' . $slot['slot_key'] . ' مكررة.';
            }
            $seen[] = $slot['slot_key'];
            if ($known !== null && ! in_array($slot['slot_key'], $known, true)) {
                $errors[] = 'خانة التوقيع ' . $slot['slot_key'] . ' غير معرّفة في إعدادات الموقّعين لهذا النوع.';
            }
        }
    }
}
