<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * إعدادات التسجيل الافتراضية (002) في administrative_settings.
 * insertOrIgnore: إعادة التشغيل لا تكتب فوق أي قيمة عُدّلت من لوحة الإعدادات.
 * enforce_branch_approval_permission = 0 عند الإصدار (يُفعَّل بعد مراجعة المصفوفة).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('administrative_settings')) {
            return;
        }

        $requirements = [
            'version' => 1,
            'steps' => ['1' => 'personal', '2' => 'academic', '3' => 'photo_sig', '4' => 'health', '5' => 'documents'],
            'fields' => [
                ['key' => 'first_name', 'step' => 1, 'required' => true],
                ['key' => 'father_name', 'step' => 1, 'required' => true],
                ['key' => 'grandfather_name', 'step' => 1, 'required' => true],
                ['key' => 'family_name', 'step' => 1, 'required' => true],
                ['key' => 'mother_name', 'step' => 1, 'required' => true, 'rules' => ['min_words' => 3]],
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

        $coreFields = [
            'first_name', 'father_name', 'grandfather_name', 'family_name', 'mother_name', 'national_id', 'administrative_number',
            'passport_number', 'birth_date', 'birth_place', 'gender', 'nationality', 'nationality_category', 'department_id',
            'study_type', 'health_status', 'has_disability', 'disability_type',
        ];

        $rows = [
            ['registration.requirements', 'json', 'متطلبات التسجيل (الحقول والمستندات الإلزامية)', json_encode($requirements, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
            ['registration.core_fields', 'json', 'الحقول الأساسية المقفلة بعد القيد', json_encode($coreFields)],
            ['registration.deadline_alert_days', 'json', 'أيام تنبيه اقتراب نهاية نافذة التسجيل', json_encode([7, 3, 1])],
            ['registration.deadline_alerts_enabled', 'string', 'تفعيل تنبيهات اقتراب نهاية النافذة', '1'],
            ['registration.legacy_request_number_enabled', 'string', 'السماح برقم الطلب المعتمد القديم عند التسجيل', '1'],
            ['registration.enforce_branch_approval_permission', 'string', 'فرض صلاحية اعتماد التسجيل من الفرع', '0'],
        ];

        $now = now();
        foreach ($rows as [$key, $type, $label, $value]) {
            DB::table('administrative_settings')->insertOrIgnore([
                'setting_group' => 'registration', 'key' => $key, 'value' => $value, 'type' => $type,
                'label' => $label, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Settings are operational data: never removed by a rollback.
    }
};
