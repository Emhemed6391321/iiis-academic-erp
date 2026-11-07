<?php

namespace App\Services\Registration;

use App\Models\AdministrativeSetting;
use App\Models\StudentDocument;
use App\Models\User;
use App\Services\AdminSettingsService;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Illuminate\Support\Facades\DB;

/**
 * Loads, validates and saves the registration requirements (mandatory fields and documents) and the
 * core-field list. They are DATA in administrative_settings (research section 2): the wizard and the
 * server read the same document through RegistrationRequirementResolver, so they cannot drift.
 */
class RegistrationRequirementsRepository
{
    public const KEY = 'registration.requirements';
    public const CORE_KEY = 'registration.core_fields';

    /** Closed vocabulary of context flags a `when` clause may test. */
    public const FLAGS = ['nationality_category', 'studied_abroad', 'blind', 'has_disability', 'study_type', 'level_order'];

    /** The identity key each nationality category must always keep mandatory. */
    public const IDENTITY = [
        'LIBYAN' => 'national_id',
        'LIBYAN_NO_NATIONAL_ID' => 'administrative_number',
        'OTHER' => 'passport_number',
    ];

    /** Fields that cannot be made optional: the database column is NOT NULL, or FR-002 forbids a blank value. */
    public const LOCKED_REQUIRED = [
        'first_name', 'father_name', 'grandfather_name', 'family_name', 'gender', 'birth_date', 'birth_place',
        'department_id', 'current_study_year_id', 'study_type',
    ];

    /** Fields the requirements may reference: key => [label, default step]. */
    public const FIELD_CATALOG = [
        'first_name' => ['الاسم الأول', 1], 'father_name' => ['اسم الأب', 1], 'grandfather_name' => ['اسم الجد', 1],
        'family_name' => ['اللقب', 1], 'mother_name' => ['اسم الأم', 1], 'national_id' => ['الرقم الوطني', 1],
        'administrative_number' => ['الرقم الإداري', 1], 'passport_number' => ['رقم جواز السفر', 1],
        'birth_date' => ['تاريخ الميلاد', 1], 'birth_place' => ['مكان الميلاد', 1], 'gender' => ['الجنس', 1],
        'nationality' => ['الجنسية', 1], 'ministry_student_id' => ['رقم قيد وزارة التعليم', 1], 'religion' => ['الديانة', 1],
        'department_id' => ['الشعبة', 2], 'study_type' => ['صفة القيد', 2], 'current_study_year_id' => ['السنة الدراسية', 2],
        'phone' => ['رقم الهاتف', 2], 'guardian_phone' => ['هاتف ولي الأمر', 2], 'guardian_name' => ['اسم ولي الأمر', 2],
        'guardian_relationship' => ['صلة القرابة', 2], 'emergency_contact' => ['هاتف الطوارئ', 2], 'address' => ['العنوان', 2],
        'email' => ['البريد الإلكتروني', 2],
        'profile_photo_base64' => ['الصورة الشخصية', 3], 'signature_base64' => ['التوقيع', 3],
        'health_status' => ['الحالة الصحية', 4], 'blood_type' => ['فصيلة الدم', 4], 'allergies' => ['الحساسية', 4],
        'chronic_diseases' => ['الأمراض المزمنة', 4],
    ];

    /** Fields that may be listed as core (locked after enrolment, US7): student columns, never anything sensitive. */
    public const CORE_CATALOG = [
        'first_name', 'father_name', 'grandfather_name', 'family_name', 'mother_name', 'national_id', 'administrative_number',
        'passport_number', 'birth_date', 'birth_place', 'gender', 'nationality', 'nationality_category', 'department_id',
        'study_type', 'health_status', 'has_disability', 'disability_type', 'current_study_year_id', 'phone', 'guardian_phone',
    ];

    public function __construct(private AuditLedger $ledger)
    {
    }

    /** The seeded defaults (same document as migration 2026_11_12_000006): used when the setting row is missing or corrupt. */
    public static function defaults(): array
    {
        return [
            'version' => 1,
            'steps' => ['1' => 'personal', '2' => 'academic', '3' => 'photo_sig', '4' => 'health', '5' => 'documents'],
            'fields' => [
                ['key' => 'first_name', 'step' => 1, 'required' => true],
                ['key' => 'father_name', 'step' => 1, 'required' => true],
                ['key' => 'grandfather_name', 'step' => 1, 'required' => true],
                ['key' => 'family_name', 'step' => 1, 'required' => true],
                ['key' => 'mother_name', 'step' => 1, 'required' => true],   // R-2: mandatory, no word-count rule
                ['key' => 'national_id', 'step' => 1, 'required' => true, 'when' => ['nationality_category' => ['LIBYAN']], 'rules' => ['digits' => 12]],
                ['key' => 'administrative_number', 'step' => 1, 'required' => true, 'when' => ['nationality_category' => ['LIBYAN_NO_NATIONAL_ID']]],
                ['key' => 'passport_number', 'step' => 1, 'required' => true, 'when' => ['nationality_category' => ['OTHER']]],
                ['key' => 'birth_date', 'step' => 1, 'required' => true],
                ['key' => 'birth_place', 'step' => 1, 'required' => true],
                ['key' => 'gender', 'step' => 1, 'required' => true],
                ['key' => 'nationality', 'step' => 1, 'required' => true],
                ['key' => 'department_id', 'step' => 2, 'required' => true],
                ['key' => 'study_type', 'step' => 2, 'required' => true],
                ['key' => 'current_study_year_id', 'step' => 2, 'required' => true],
                ['key' => 'phone', 'step' => 2, 'required' => true],
                ['key' => 'guardian_phone', 'step' => 2, 'required' => true],
                ['key' => 'health_status', 'step' => 4, 'required' => true],
            ],
            'documents' => [
                ['type' => 'BIRTH_CERT', 'required' => true, 'when' => ['nationality_category' => ['LIBYAN', 'LIBYAN_NO_NATIONAL_ID']]],
                ['type' => 'FOREIGN_BIRTH_CERT', 'required' => true, 'when' => ['nationality_category' => ['OTHER']]],
                ['type' => 'PASSPORT_COPY', 'required' => true, 'when' => ['nationality_category' => ['OTHER']]],
                ['type' => 'RESIDENCE_PERMIT', 'required' => true, 'when' => ['nationality_category' => ['OTHER']]],
                ['type' => 'BASIC_EDUCATION_CERT', 'required' => true, 'when' => ['studied_abroad' => [false]]],
                ['type' => 'EQUIVALENCY_CERT', 'required' => true, 'when' => ['studied_abroad' => [true]]],
                ['type' => 'DISABILITY_MEDICAL_REP', 'required' => true, 'when' => ['blind' => [true]]],
                ['type' => 'PERSONAL_PHOTO', 'required' => false],
                ['type' => 'HEALTH_CERT', 'required' => false],
                ['type' => 'OTHER', 'required' => false],
            ],
        ];
    }

    public function load(): array
    {
        $raw = AdminSettingsService::getSetting(self::KEY);
        $decoded = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);

        if (! is_array($decoded) || ! is_array($decoded['fields'] ?? null) || ! is_array($decoded['documents'] ?? null)) {
            return self::defaults();
        }

        return self::withoutRetiredRules($decoded);
    }

    /**
     * R-2 (client decision): the three-word rule (min_words) is retired. Rows saved before the decision still carry it;
     * it is dropped on load so the settings screen can save the document back, and the validator refuses it from a client.
     */
    public static function withoutRetiredRules(array $req): array
    {
        foreach ($req['fields'] as $i => $field) {
            if (! is_array($field['rules'] ?? null)) {
                continue;
            }
            unset($req['fields'][$i]['rules']['min_words']);
            if ($req['fields'][$i]['rules'] === []) {
                unset($req['fields'][$i]['rules']);
            }
        }

        return $req;
    }

    public function coreFields(): array
    {
        $raw = AdminSettingsService::getSetting(self::CORE_KEY);
        $decoded = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);

        return is_array($decoded) ? array_values($decoded) : array_values(array_intersect(self::CORE_CATALOG, [
            'first_name', 'father_name', 'grandfather_name', 'family_name', 'mother_name', 'national_id', 'administrative_number',
            'passport_number', 'birth_date', 'birth_place', 'gender', 'nationality', 'nationality_category', 'department_id',
            'study_type', 'health_status', 'has_disability', 'disability_type',
        ]));
    }

    /**
     * @return array<string,string[]> field-path => messages (empty = valid)
     */
    public function validate(array $req): array
    {
        $errors = [];
        $fail = function (string $path, string $msg) use (&$errors) {
            $errors[$path][] = $msg;
        };

        if (! is_array($req['fields'] ?? null) || ! is_array($req['documents'] ?? null)) {
            return ['requirements' => ['يجب أن تتضمن المتطلبات قائمتي الحقول والمستندات.']];
        }

        $checkWhen = function (mixed $when, string $path) use ($fail) {
            if ($when === null) {
                return;
            }
            if (! is_array($when)) {
                $fail($path, 'صيغة الشرط غير صالحة.');

                return;
            }
            foreach ($when as $flag => $values) {
                if (! in_array($flag, self::FLAGS, true)) {
                    $fail($path, "شرط غير معروف: {$flag}.");
                } elseif (! is_array($values) || $values === []) {
                    $fail($path, "قيم الشرط {$flag} يجب أن تكون قائمة غير فارغة.");
                }
            }
        };

        foreach ($req['fields'] as $i => $field) {
            $path = "fields.{$i}";
            $key = $field['key'] ?? null;
            if (! is_string($key) || ! isset(self::FIELD_CATALOG[$key])) {
                $fail($path, 'حقل غير معروف: ' . (is_scalar($key) ? $key : '?') . '.');
                continue;
            }
            $step = $field['step'] ?? null;
            if (! is_int($step) || $step < 1 || $step > 5) {
                $fail($path, "الخطوة يجب أن تكون بين 1 و5 للحقل {$key}.");
            }
            if (! is_bool($field['required'] ?? null)) {
                $fail($path, "يجب تحديد إلزامي/اختياري للحقل {$key}.");
            }
            foreach ((array) ($field['rules'] ?? []) as $rule => $value) {
                if (! in_array($rule, ['digits'], true) || ! is_int($value) || $value < 1) {
                    $fail($path, "قاعدة غير صالحة على الحقل {$key}.");
                }
            }
            $checkWhen($field['when'] ?? null, $path);

            if (in_array($key, self::LOCKED_REQUIRED, true) && ($field['required'] ?? true) === false && empty($field['when'])) {
                $fail($path, "لا يمكن جعل الحقل ({$key}) اختيارياً: هو شرط أساسي لحفظ الطالب.");
            }
        }

        foreach ($req['documents'] as $i => $doc) {
            $path = "documents.{$i}";
            $type = $doc['type'] ?? null;
            if (! is_string($type) || ! array_key_exists($type, StudentDocument::DOCUMENT_TYPES)) {
                $fail($path, 'نوع مستند غير معروف: ' . (is_scalar($type) ? $type : '?') . '.');
                continue;
            }
            if (! is_bool($doc['required'] ?? null)) {
                $fail($path, "يجب تحديد إلزامي/اختياري للمستند {$type}.");
            }
            $checkWhen($doc['when'] ?? null, $path);
        }

        if ($errors === []) {
            foreach (self::IDENTITY as $category => $identityKey) {
                $resolved = RegistrationRequirementResolver::resolveFrom($req, ['nationality_category' => $category]);
                $has = collect($resolved['fields'])->contains(fn ($f) => $f['key'] === $identityKey && $f['required']);
                if (! $has) {
                    $fail('fields', "يجب أن يبقى حقل الهوية ({$identityKey}) إلزامياً لتصنيف الجنسية {$category}.");
                }
            }
        }

        return $errors;
    }

    /**
     * Saves the requirements and writes the REGISTRATION_REQUIREMENTS_CHANGED ledger row in one transaction.
     */
    public function save(array $req, string $reason, User $actor): array
    {
        $old = $this->load();
        $req['version'] = (int) ($old['version'] ?? 1) + 1;
        $req['steps'] = $old['steps'] ?? self::defaults()['steps'];

        DB::transaction(function () use ($req, $old, $reason, $actor) {
            AdminSettingsService::setSetting(self::KEY, $req, 'registration', null, 'json', $actor->id);
            $this->ledger->record(new AuditRecord(
                eventType: 'REGISTRATION_REQUIREMENTS_CHANGED',
                entityType: 'administrative_setting',
                entityId: self::KEY,
                old: $old,
                new: $req,
                reason: $reason,
                actorId: $actor->id,
                description: 'تعديل متطلبات التسجيل (الحقول والمستندات الإلزامية).',
            ));
        });

        return $req;
    }

    /** @return string[] error messages */
    public function validateCoreFields(array $fields): array
    {
        if ($fields === [] || $fields !== array_values($fields)) {
            return ['يجب اختيار حقل واحد على الأقل.'];
        }
        $unknown = array_diff($fields, self::CORE_CATALOG);

        return $unknown ? ['حقول غير مسموحة: ' . implode('، ', $unknown)] : [];
    }

    public function saveCoreFields(array $fields, string $reason, User $actor): array
    {
        $old = $this->coreFields();
        $fields = array_values(array_unique($fields));

        DB::transaction(function () use ($fields, $old, $reason, $actor) {
            AdminSettingsService::setSetting(self::CORE_KEY, $fields, 'registration', null, 'json', $actor->id);
            $this->ledger->record(new AuditRecord(
                eventType: 'REGISTRATION_REQUIREMENTS_CHANGED',
                entityType: 'administrative_setting',
                entityId: self::CORE_KEY,
                old: ['fields' => $old],
                new: ['fields' => $fields],
                reason: $reason,
                actorId: $actor->id,
                description: 'تعديل قائمة الحقول الأساسية المقفلة بعد القيد.',
            ));
        });

        return $fields;
    }
}
