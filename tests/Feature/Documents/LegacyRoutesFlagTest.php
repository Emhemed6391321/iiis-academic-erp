<?php

namespace Tests\Feature\Documents;

use App\Models\DocumentVerification;
use App\Models\IssuedDocument;
use App\Support\Documents\DocumentSettings;
use Illuminate\Support\Facades\DB;

/** T061 (R13): the legacy enrollment / conduct certificate routes are untouched unless documents.use_new_issuance is true. */
class LegacyRoutesFlagTest extends ArchiveTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->fillSignatories(['conduct_cert', 'student_id_letter']);
    }

    private function flag(bool $on): void
    {
        DB::table('administrative_settings')->updateOrInsert(['key' => 'documents.use_new_issuance'], [
            'setting_group' => 'documents', 'value' => $on ? 'true' : 'false', 'type' => 'boolean', 'label' => 'x', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_the_flag_ships_false(): void
    {
        $this->assertFalse(DocumentSettings::useNewIssuance());
    }

    public function test_with_the_flag_off_both_routes_keep_the_old_behaviour(): void
    {
        $this->openModule();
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

    public function test_with_the_flag_on_both_routes_delegate_to_the_new_service(): void
    {
        $this->openModule();
        $this->flag(true);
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

    public function test_the_flag_has_no_effect_while_the_module_is_closed(): void
    {
        $this->flag(true); // module still closed
        $e = $this->approvedEnrollment();
        $r = $this->actingAs($this->userWithRole('super_admin'))->getJson("/api/v1/students/{$e->student_id}/certificates/enrollment")->assertOk();
        $this->assertArrayNotHasKey('new_issuance', $r->json());
        $this->assertSame(0, IssuedDocument::withoutGlobalScopes()->count());
    }

    public function test_a_blocked_new_issuance_answers_422_with_the_reason(): void
    {
        $this->openModule();
        $this->flag(true);
        $loose = $this->enrollStudent($this->branchA);
        $this->actingAs($this->userWithRole('super_admin'))->getJson("/api/v1/students/{$loose->id}/certificates/enrollment")
            ->assertStatus(422)->assertJson(['success' => false, 'gate' => 'NOT_ENROLLED']);
    }

    public function test_documents_issued_by_the_legacy_flow_still_verify_after_the_flag_is_turned_on(): void
    {
        $this->openModule();
        $e = $this->approvedEnrollment();
        $user = $this->userWithRole('super_admin');
        $old = $this->actingAs($user)->getJson("/api/v1/students/{$e->student_id}/certificates/enrollment")->json('certificate.document_uuid');
        $this->flag(true);
        $this->getJson('/api/v1/verify/' . $old)->assertOk();
    }
}
