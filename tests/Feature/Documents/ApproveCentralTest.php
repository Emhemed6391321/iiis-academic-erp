<?php

namespace Tests\Feature\Documents;

use App\Models\IssuedDocumentEvent;
use Illuminate\Support\Facades\DB;

/** The approve-central endpoint (US5 T060 service part): PENDING_CENTRAL -> VALID once, by documents.approve_central only. */
class ApproveCentralTest extends ArchiveTestCase
{
    private function pending()
    {
        DB::table('document_types')->where('code', 'TRANSFER_PASS_FORM')->update(['requires_central_approval' => true]);

        return $this->issueBranchDoc();
    }

    public function test_a_type_that_requires_central_approval_stays_pending_and_not_valid_publicly(): void
    {
        $doc = $this->pending();
        $this->assertSame('PENDING_CENTRAL', $doc->status);
        $public = $this->getJson('/api/v1/verify/' . $doc->document_uuid)->json('data');
        $this->assertFalse($public['is_valid']);
        $this->assertSame('PENDING_CENTRAL', $public['status']);
    }

    public function test_approval_makes_it_valid_with_event_and_audit_and_only_once(): void
    {
        $doc = $this->pending();
        $this->actingAs($this->dir())->postJson("/api/v1/documents/{$doc->id}/approve-central")->assertOk();

        $fresh = $doc->fresh();
        $this->assertSame('VALID', $fresh->status);
        $this->assertNotNull($fresh->approved_central_at);
        $this->assertSame(1, IssuedDocumentEvent::where('issued_document_id', $doc->id)->where('event', 'CENTRAL_APPROVED')->count());
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'DOCUMENT_CENTRAL_APPROVED')->where('entity_id', (string) $doc->id)->count());
        $this->assertTrue($this->getJson('/api/v1/verify/' . $doc->document_uuid)->json('data.is_valid'));

        $this->actingAs($this->dir())->postJson("/api/v1/documents/{$doc->id}/approve-central")->assertStatus(409);
    }

    public function test_only_the_approver_permission_may_approve_and_a_valid_document_cannot_be_approved(): void
    {
        $doc = $this->pending();
        $this->actingAs($this->issuer())->postJson("/api/v1/documents/{$doc->id}/approve-central")->assertStatus(403);
        $this->actingAs($this->docHead())->postJson("/api/v1/documents/{$doc->id}/approve-central")->assertStatus(403);
        $this->assertSame('PENDING_CENTRAL', $doc->fresh()->status);

        DB::table('document_types')->where('code', 'TRANSFER_PASS_FORM')->update(['requires_central_approval' => false]);
        $plain = $this->issueBranchDoc();
        $this->actingAs($this->dir())->postJson("/api/v1/documents/{$plain->id}/approve-central")->assertStatus(409);
    }
}
