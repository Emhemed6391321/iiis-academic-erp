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
}
