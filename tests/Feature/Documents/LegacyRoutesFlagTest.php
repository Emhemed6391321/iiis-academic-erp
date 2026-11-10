<?php

namespace Tests\Feature\Documents;

use App\Models\DocumentVerification;
use App\Models\IssuedDocument;
use App\Support\Documents\DocumentSettings;
use Illuminate\Support\Facades\DB;

/** T061 (R13): the legacy enrollment / conduct certificate routes are untouched while the official_documents module is CLOSED; K-3: once it is OPEN the new issuance takes over (no separate flag). */
class LegacyRoutesFlagTest extends ArchiveTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->fillSignatories(['conduct_cert', 'student_id_letter']);
    }

    public function test_the_separate_flag_is_gone(): void
    {
        $this->assertFalse(method_exists(DocumentSettings::class, 'useNewIssuance'));
    }

    public function test_with_the_module_closed_both_routes_keep_the_old_behaviour(): void
    {
        $e = $this->approvedEnrollment();
        $user = $this->userWithRole('super_admin');
        foreach (['enrollment' => 'ENROLLMENT_CERTIFICATE', 'conduct' => 'GOOD_CONDUCT_CERTIFICATE'] as $route => $legacyType) {
            $r = $this->actingAs($user)->getJson("/api/v1/students/{$e->student_id}/certificates/{$route}")->assertOk();
            $this->assertNotEmpty($r->json('certificate.document_uuid'));
            $this->assertArrayNotHasKey('new_issuance', $r->json());
            $this->assertSame(1, DocumentVerification::where('document_type', $legacyType)->count());
        }
        $this->assertSame(0, IssuedDocument::withoutGlobalScopes()->count());
    }

    public function test_with_the_module_open_both_routes_delegate_to_the_new_service(): void
    {
        $this->openModule();
        $e = $this->approvedEnrollment();
        $user = $this->userWithRole('super_admin');

        $enrol = $this->actingAs($user)->getJson("/api/v1/students/{$e->student_id}/certificates/enrollment")->assertOk();
        $this->assertTrue($enrol->json('new_issuance'));
        $this->assertStringStartsWith('SIL-', $enrol->json('data.serial_label'));
        $conduct = $this->actingAs($user)->getJson("/api/v1/students/{$e->student_id}/certificates/conduct")->assertOk();
        $this->assertStringStartsWith('CCT-', $conduct->json('data.serial_label'));
        $this->assertSame(2, IssuedDocument::withoutGlobalScopes()->count());
        $this->assertSame(0, DocumentVerification::count());
        $this->actingAs($user)->get($enrol->json('data.download_url'))->assertOk();
    }

    public function test_a_blocked_new_issuance_answers_422_with_the_reason(): void
    {
        $this->openModule();
        $loose = $this->enrollStudent($this->branchA);
        $this->actingAs($this->userWithRole('super_admin'))->getJson("/api/v1/students/{$loose->id}/certificates/enrollment")
            ->assertStatus(422)->assertJson(['success' => false, 'gate' => 'NOT_ENROLLED']);
    }

    public function test_documents_issued_by_the_legacy_flow_still_verify_after_the_module_is_opened(): void
    {
        $e = $this->approvedEnrollment();
        $user = $this->userWithRole('super_admin');
        $old = $this->actingAs($user)->getJson("/api/v1/students/{$e->student_id}/certificates/enrollment")->json('certificate.document_uuid');
        $this->openModule();
        $this->getJson('/api/v1/verify/' . $old)->assertOk();
    }

    public function test_a_missing_signing_key_is_explained_in_arabic_and_nothing_is_issued(): void
    {
        $this->openModule();
        $e = $this->approvedEnrollment();
        config(['app.document_signature_key' => '']);

        $this->actingAs($this->userWithRole('super_admin'))->getJson("/api/v1/students/{$e->student_id}/certificates/conduct")
            ->assertStatus(422)->assertJson(['success' => false, 'gate' => 'SIGNING_KEY_MISSING'])
            ->assertJsonPath('message', 'تعذر الإصدار: مفتاح توقيع الوثائق غير مضبوط على الخادم. أبلغ مسؤول النظام.');
        $this->assertSame(0, IssuedDocument::withoutGlobalScopes()->count());
    }

    public function test_an_unfilled_letter_slot_takes_the_signatory_the_office_chose_for_the_old_letter(): void
    {
        $position = (int) DB::table('job_positions')->value('id');
        $base = ['is_active' => true, 'created_at' => now(), 'updated_at' => now()];
        DB::table('official_document_signatories')->whereIn('document_code', ['student_id_letter', 'enrollment_cert'])->delete();
        DB::table('official_document_signatories')->insert([
            $base + ['document_code' => 'enrollment_cert', 'slot_key' => 'prepared_by', 'slot_label' => 'أعدّه', 'job_position_id' => $position, 'user_id' => null, 'custom_title_override' => 'رئيس قسم التسجيل', 'custom_name_override' => 'سالم علي'],
            $base + ['document_code' => 'enrollment_cert', 'slot_key' => 'approved_by', 'slot_label' => 'اعتمده', 'job_position_id' => $position, 'user_id' => null, 'custom_title_override' => 'مدير المعهد', 'custom_name_override' => 'محمد عمر'],
            $base + ['document_code' => 'student_id_letter', 'slot_key' => 'prepared_by', 'slot_label' => 'أعدّه', 'job_position_id' => null, 'user_id' => null, 'custom_title_override' => 'مسجل شؤون الطلاب', 'custom_name_override' => null],
            $base + ['document_code' => 'student_id_letter', 'slot_key' => 'approved_by', 'slot_label' => 'اعتمده', 'job_position_id' => null, 'user_id' => null, 'custom_title_override' => 'المدير', 'custom_name_override' => 'اسم اختاره المكتب'],
        ]);

        $migration = require database_path('migrations/2027_01_21_000001_fill_student_id_letter_signatories_from_enrollment_cert.php');
        $migration->up();
        $migration->up();

        $slots = DB::table('official_document_signatories')->where('document_code', 'student_id_letter')->get()->keyBy('slot_key');
        $this->assertSame('سالم علي', $slots['prepared_by']->custom_name_override);
        $this->assertSame('رئيس قسم التسجيل', $slots['prepared_by']->custom_title_override);
        $this->assertSame($position, (int) $slots['prepared_by']->job_position_id);
        $this->assertSame('اسم اختاره المكتب', $slots['approved_by']->custom_name_override, 'a slot the office filled is left alone');
        $this->assertSame('المدير', $slots['approved_by']->custom_title_override);
        $this->assertSame(2, DB::table('official_document_signatories')->where('document_code', 'enrollment_cert')->count());
    }
}
