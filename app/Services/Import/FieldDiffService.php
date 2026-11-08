<?php

namespace App\Services\Import;

use Illuminate\Support\Facades\DB;

/**
 * Field differences between a staged student row and the live student it may be linked to (FR-019). The review screen
 * shows them; a live value is changed only for a field the reviewer explicitly marked "overwrite". Identity columns are
 * shown for information but can never be overwritten (they are unique keys of the live record).
 */
class FieldDiffService
{
    /** column => Arabic label. Overwritable personal data only. */
    public const OVERWRITABLE = [
        'first_name' => 'الاسم الأول', 'father_name' => 'اسم الأب', 'grandfather_name' => 'اسم الجد', 'family_name' => 'اللقب',
        'mother_name' => 'اسم الأم', 'birth_date' => 'تاريخ الميلاد', 'birth_place' => 'مكان الميلاد', 'nationality' => 'الجنسية',
        'phone' => 'الهاتف', 'address' => 'العنوان', 'gender' => 'الجنس',
    ];

    public const INFORMATIONAL = ['national_id' => 'الرقم الوطني', 'passport_number' => 'رقم جواز السفر', 'administrative_number' => 'الرقم الإداري'];

    public const GENDER_LABELS = ['MALE' => 'ذكر', 'FEMALE' => 'أنثى'];

    /** @var array<string, string>|null */
    private ?array $genders = null;

    /**
     * The values a staged row would write on a student, keyed by students column (empty cells are not listed).
     *
     * @param  array<string, mixed>  $v
     * @return array<string, string>
     */
    public function imported(array $v): array
    {
        $out = [];
        $names = ['first_name' => $v['first_name'] ?? '', 'father_name' => $v['father_name'] ?? '', 'grandfather_name' => $v['grandfather_name'] ?? '', 'family_name' => $v['family_name'] ?? ''];
        if (($names['first_name'] === '' && $names['family_name'] === '') && ($v['full_name_ar'] ?? '') !== '') {
            $words = preg_split('/\s+/u', trim((string) $v['full_name_ar']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (count($words) >= 4) {
                $names = ['first_name' => $words[0], 'father_name' => $words[1], 'grandfather_name' => $words[2], 'family_name' => $words[count($words) - 1]];
            } else {
                $names = ['first_name' => $words[0] ?? '', 'father_name' => $words[1] ?? '', 'grandfather_name' => '', 'family_name' => count($words) > 1 ? $words[count($words) - 1] : ''];
            }
        }
        foreach ($names as $k => $val) {
            if (trim((string) $val) !== '') {
                $out[$k] = trim((string) $val);
            }
        }
        foreach (['mother_name', 'birth_place', 'nationality', 'phone', 'address'] as $k) {
            if (trim((string) ($v[$k] ?? '')) !== '') {
                $out[$k] = trim((string) $v[$k]);
            }
        }
        if (($d = RowValidator::parseDate((string) ($v['birth_date'] ?? ''))) !== null) {
            $out['birth_date'] = $d;
        }
        if (($g = $this->gender((string) ($v['gender_code'] ?? ''))) !== null) {
            $out['gender'] = $g;
        }
        foreach (['identity_national_id' => 'national_id', 'identity_passport' => 'passport_number', 'identity_admin_no' => 'administrative_number'] as $from => $to) {
            if (trim((string) ($v[$from] ?? '')) !== '') {
                $out[$to] = trim((string) $v[$from]);
            }
        }

        return $out;
    }

    public function gender(string $code): ?string
    {
        if ($this->genders === null) {
            $this->genders = DB::table('import_code_maps')->where('map_type', 'gender')->where('is_active', true)->whereNotNull('external_code')->pluck('internal_code', 'external_code')->all();
        }

        return $this->genders[$code] ?? null;
    }

    /**
     * @param  array<string, mixed>  $v  staged values
     * @return array<int, array{field: string, label: string, live: ?string, imported: string, overwritable: bool}>
     */
    public function differences(array $v, object $student): array
    {
        $out = [];
        foreach ($this->imported($v) as $field => $new) {
            $label = self::OVERWRITABLE[$field] ?? self::INFORMATIONAL[$field] ?? null;
            if ($label === null) {
                continue;
            }
            $old = $this->liveValue($student, $field);
            if ($old === $new || ($old !== null && StudentMatcher::normalizeName($old) === StudentMatcher::normalizeName($new))) {
                continue;
            }
            $out[] = [
                'field' => $field, 'label' => $label, 'overwritable' => isset(self::OVERWRITABLE[$field]),
                'live' => $field === 'gender' ? (self::GENDER_LABELS[$old] ?? $old) : $old,
                'imported' => $field === 'gender' ? (self::GENDER_LABELS[$new] ?? $new) : $new,
            ];
        }

        return $out;
    }

    public function liveValue(object $student, string $field): ?string
    {
        $value = $student->{$field} ?? null;
        if ($value === null || $value === '') {
            return null;
        }

        return $field === 'birth_date' ? substr((string) $value, 0, 10) : (string) $value;
    }
}
