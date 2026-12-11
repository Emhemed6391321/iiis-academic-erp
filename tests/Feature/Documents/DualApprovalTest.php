<?php

namespace Tests\Feature\Documents;

use App\Models\IssuedDocumentEvent;
use Illuminate\Support\Facades\DB;

/** T057 (US5): the transfer-years general transcript waits for the central director; no other type does (FR-028). */
class DualApprovalTest extends ArchiveTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->fillSignatories(['transfer_general_transcript', 'transfer_pass_form', 'conduct_cert', 'student_id_letter', 'diploma_pass_statement']);
        $this->openModule();
    }

    private function issueTranscript(?\App\Models\StudentEnrollment $e = null): array
    {
        $e ??= $this->approvedEnrollment();
        $branch = (int) $e->branch_id === (int) $this->branchB->id ? $this->branchB : $this->branchA;
        $r = $this->actingAs($this->issuer($branch))->postJson('/api/v1/documents/issue', $this->body($e, 'TRANSFER_GENERAL_TRANSCRIPT'))->assertStatus(201);

        return [$r->json('data.id'), $r->json('data.status'), $e];
    }

    public function test_the_transcript_is_pending_central_and_the_public_page_says_so(): void
    {
        [$id, $status] = $this->issueTranscript();
        $this->assertSame('PENDING_CENTRAL', $status);
        $doc = \App\Models\IssuedDocument::withoutGlobalScopes()->find($id);
        $public = $this->getJson('/api/v1/verify/' . $doc->document_uuid)->assertOk()->json('data');
        $this->assertFalse($public['is_valid']);
        $this->assertSame('PENDING_CENTRAL', $public['status']);
        $html = $this->get('/verify/' . $doc->document_uuid)->assertOk()->getContent();
        $this->assertStringContainsString('بانتظار الاعتماد المركزي', $html);
    }

    public function test_the_pending_transcript_is_not_printable_until_approved(): void
    {
        [$id] = $this->issueTranscript();
        $this->actingAs($this->issuer())->get("/api/v1/documents/{$id}/file")->assertStatus(409);
    }

    public function test_the_director_approves_once_with_event_and_audit(): void
    {
        [$id] = $this->issueTranscript();
        $this->actingAs($this->dir())->postJson("/api/v1/documents/{$id}/approve-central")->assertOk()->assertJsonPath('data.status', 'VALID');
        $this->assertSame(1, IssuedDocumentEvent::where('issued_document_id', $id)->where('event', 'CENTRAL_APPROVED')->count());
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'DOCUMENT_CENTRAL_APPROVED')->where('entity_id', (string) $id)->count());
        $this->actingAs($this->dir())->postJson("/api/v1/documents/{$id}/approve-central")->assertStatus(409);
        $this->actingAs($this->issuer())->get("/api/v1/documents/{$id}/file")->assertOk();
    }

    public function test_only_the_approver_permission_may_approve(): void
    {
        [$id] = $this->issueTranscript();
        $this->actingAs($this->issuer())->postJson("/api/v1/documents/{$id}/approve-central")->assertStatus(403);
        $this->actingAs($this->docHead())->postJson("/api/v1/documents/{$id}/approve-central")->assertStatus(403);
        $this->assertSame('PENDING_CENTRAL', \App\Models\IssuedDocument::withoutGlobalScopes()->find($id)->status);
    }

    public function test_the_directors_pending_list_spans_branches_and_only_holds_pending_documents(): void
    {
        [$a] = $this->issueTranscript($this->approvedEnrollment($this->branchA));
        [$b] = $this->issueTranscript($this->approvedEnrollment($this->branchB));
        $plain = $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($this->approvedEnrollment(), 'TRANSFER_PASS_FORM'))->json('data.id');

        $ids = array_column($this->actingAs($this->dir())->getJson('/api/v1/documents?status=PENDING_CENTRAL')->assertOk()->json('data'), 'id');
        $this->assertEqualsCanonicalizing([$a, $b], $ids);
        $this->assertNotContains($plain, $ids);

        // a branch officer lists its own branch only (2.18.3); a role without the archive permission is refused
        $this->assertNotContains($b, array_column($this->actingAs($this->issuer())->getJson('/api/v1/documents?status=PENDING_CENTRAL')->assertOk()->json('data'), 'id'));
        $this->actingAs($this->userWithRole('branch_registrar', $this->branchA))->getJson('/api/v1/documents?status=PENDING_CENTRAL')->assertStatus(403);
    }

    public function test_dual_approval_applies_to_no_other_type(): void
    {
        $e = $this->approvedEnrollment();
        foreach (['TRANSFER_PASS_FORM', 'CONDUCT_CERTIFICATE', 'STUDENT_ID_LETTER'] as $code) {
            $this->assertSame('VALID', $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e, $code))->json('data.status'), $code);
        }
        $this->assertSame('VALID', $this->actingAs($this->docHead())->postJson('/api/v1/documents/issue', $this->body($e, 'DIPLOMA_PASS_STATEMENT'))->json('data.status'));
        $this->assertSame(1, DB::table('document_types')->where('requires_central_approval', true)->count());
        $this->assertSame('TRANSFER_GENERAL_TRANSCRIPT', DB::table('document_types')->where('requires_central_approval', true)->value('code'));
    }

    public function test_the_transcript_prints_the_approved_result_and_three_signature_slots(): void
    {
        [$id] = $this->issueTranscript();
        $doc = \App\Models\IssuedDocument::withoutGlobalScopes()->find($id);
        $html = $this->archivedBytes($doc);
        $this->assertSame(12, substr_count($html, 'data-row="subject"'));
        $this->assertSame(['prepared_by', 'approved_by', 'central_approved_by'], array_column(json_decode($doc->snapshot->payload, true)['signatories'], 'slot_key'));
    }
}
