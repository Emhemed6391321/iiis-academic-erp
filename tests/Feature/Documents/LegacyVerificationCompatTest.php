<?php

namespace Tests\Feature\Documents;

use App\Services\DocumentLedgerService;

/** T040: documents issued before 006 (document_verifications) keep verifying exactly as before. */
class LegacyVerificationCompatTest extends PassFormTestCase
{
    public function test_a_legacy_row_still_verifies_with_the_old_masked_output(): void
    {
        $student = $this->enrollStudent($this->branchA);
        $legacy = app(DocumentLedgerService::class)->issueDocument('ENROLLMENT_CERTIFICATE', $student, [], 'المدير', null);

        $r = $this->getJson('/api/v1/verify/' . $legacy->document_uuid)->assertOk();
        $this->assertTrue($r->json('data.exists'));
        $this->assertSame('VALID', $r->json('data.status'));
        $this->assertArrayHasKey('document', $r->json('data'));
        $r->assertHeader('X-Robots-Tag', 'noindex');
        $this->get('/verify/' . $legacy->document_uuid)->assertOk();
    }

    public function test_the_new_archive_is_looked_up_before_the_legacy_table(): void
    {
        $this->openModule();
        $e = $this->approvedEnrollment();
        $id = $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(201)->json('data.id');
        $uuid = \Illuminate\Support\Facades\DB::table('issued_documents')->where('id', $id)->value('document_uuid');

        $doc = $this->getJson('/api/v1/verify/' . $uuid)->json('data.document');
        $this->assertArrayHasKey('student_name', $doc);
        $this->assertArrayNotHasKey('full_hash', $doc);
        $this->assertArrayNotHasKey('student_code', $doc);
    }

    public function test_the_legacy_public_answer_has_only_the_four_safe_fields(): void
    {
        $student = $this->enrollStudent($this->branchA);
        $legacy = app(DocumentLedgerService::class)->issueDocument('ENROLLMENT_CERTIFICATE', $student, [], 'المدير', null);

        $doc = $this->getJson('/api/v1/verify/' . $legacy->document_uuid)->json('data.document');
        $this->assertEqualsCanonicalizing(['document_title', 'student_name', 'issue_date', 'status'], array_keys($doc));

        app(DocumentLedgerService::class)->revokeDocument($legacy->document_uuid, 'سبب داخلي سري');
        $data = $this->getJson('/api/v1/verify/' . $legacy->document_uuid)->json('data');
        $this->assertSame('REVOKED', $data['status']);
        $this->assertArrayNotHasKey('revocation_note', $data);
        $this->assertArrayNotHasKey('revoked_at', $data);
        $this->get('/verify/' . $legacy->document_uuid)->assertOk()->assertDontSee('سبب داخلي سري');
    }
}
