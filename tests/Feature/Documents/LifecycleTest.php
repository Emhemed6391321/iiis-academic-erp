<?php

namespace Tests\Feature\Documents;

use App\Models\IssuedDocument;
use App\Models\IssuedDocumentEvent;
use App\Services\Audit\AuditLedger;
use App\Services\Documents\DocumentSerialAssigner;
use Illuminate\Support\Facades\DB;

/** T046 + show/index + SERIAL_BUSY: reissue links a new document, revoke needs a real reason, forbidden transitions, audit atomicity. */
class LifecycleTest extends ArchiveTestCase
{
    public function test_reissue_creates_a_new_serial_links_the_old_and_marks_it_reissued(): void
    {
        $old = $this->issueBranchDoc();
        $r = $this->actingAs($this->docHead())->postJson("/api/v1/documents/{$old->id}/reissue", ['reason' => 'تصحيح اسم الطالب'])->assertStatus(201);
        $new = IssuedDocument::withoutGlobalScopes()->findOrFail($r->json('data.id'));

        $this->assertNotSame($old->serial_label, $new->serial_label);
        $this->assertSame($old->id, (int) $new->supersedes_id);
        $this->assertSame('VALID', $new->status);
        $this->assertSame('REISSUED', $old->fresh()->status);
        $this->assertSame($old->file_sha256, $old->fresh()->file_sha256);
        $this->assertSame(1, IssuedDocumentEvent::where('issued_document_id', $old->id)->where('event', 'REISSUED')->count());
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'DOCUMENT_REISSUED')->count());

        $public = $this->getJson('/api/v1/verify/' . $old->document_uuid)->json('data');
        $this->assertSame('REISSUED', $public['status']);
        $this->assertFalse($public['is_valid']);
        $this->assertTrue($public['document']['reissued']);
    }

    public function test_reissue_needs_permission_and_a_reason(): void
    {
        $old = $this->issueBranchDoc();
        $this->actingAs($this->docHead())->postJson("/api/v1/documents/{$old->id}/reissue", [])->assertStatus(422);
        $this->actingAs($this->docHead())->postJson("/api/v1/documents/{$old->id}/reissue", ['reason' => 'abc'])->assertStatus(422);
        $this->actingAs($this->issuer())->postJson("/api/v1/documents/{$old->id}/reissue", ['reason' => 'تصحيح اسم الطالب'])->assertStatus(403);
        $this->assertSame('VALID', $old->fresh()->status);
        $this->assertSame(1, IssuedDocument::withoutGlobalScopes()->count());
    }

    public function test_revoke_requires_a_reason_of_ten_characters_and_never_deletes(): void
    {
        $doc = $this->issueBranchDoc();
        $this->actingAs($this->dir())->postJson("/api/v1/documents/{$doc->id}/revoke", ['reason' => 'قصير'])->assertStatus(422);
        $this->actingAs($this->docHead())->postJson("/api/v1/documents/{$doc->id}/revoke", ['reason' => 'سبب كافي وطويل'])->assertStatus(403);
        $this->assertSame('VALID', $doc->fresh()->status);

        $this->actingAs($this->dir())->postJson("/api/v1/documents/{$doc->id}/revoke", ['reason' => 'صدرت بالخطأ لطالب آخر'])->assertOk();
        $fresh = $doc->fresh();
        $this->assertSame('REVOKED', $fresh->status);
        $this->assertSame('صدرت بالخطأ لطالب آخر', $fresh->revoke_reason);
        $this->assertNotNull($fresh->revoked_at);
        $this->assertNotNull($fresh->file_path);

        $public = $this->getJson('/api/v1/verify/' . $doc->document_uuid)->assertOk()->json('data');
        $this->assertSame('REVOKED', $public['status']);
        $this->assertFalse($public['is_valid']);
        $this->assertStringNotContainsString('صدرت بالخطأ', json_encode($public, JSON_UNESCAPED_UNICODE));
    }

    public function test_forbidden_transitions_are_rejected_by_the_model(): void
    {
        $doc = $this->issueBranchDoc();
        $this->actingAs($this->dir())->postJson("/api/v1/documents/{$doc->id}/revoke", ['reason' => 'سبب الإلغاء الأول'])->assertOk();
        $this->expectException(\LogicException::class);
        $doc->fresh()->forceFill(['status' => 'VALID'])->save();
    }

    public function test_actions_on_a_dead_document_answer_409(): void
    {
        $revoked = $this->issueBranchDoc();
        $reissued = $this->issueBranchDoc();
        $voided = $this->issueBranchDoc();
        $this->actingAs($this->dir())->postJson("/api/v1/documents/{$revoked->id}/revoke", ['reason' => 'سبب الإلغاء الأول'])->assertOk();
        $this->actingAs($this->docHead())->postJson("/api/v1/documents/{$reissued->id}/reissue", ['reason' => 'سبب إعادة الإصدار'])->assertStatus(201);
        DB::table('issued_documents')->where('id', $voided->id)->update(['status' => 'VOID']);

        $this->actingAs($this->dir())->postJson("/api/v1/documents/{$revoked->id}/revoke", ['reason' => 'سبب الإلغاء الثاني'])->assertStatus(409);
        $this->actingAs($this->dir())->postJson("/api/v1/documents/{$reissued->id}/revoke", ['reason' => 'سبب الإلغاء الثاني'])->assertStatus(409);
        $this->actingAs($this->docHead())->postJson("/api/v1/documents/{$revoked->id}/reissue", ['reason' => 'سبب إعادة الإصدار'])->assertStatus(409);
        $this->actingAs($this->dir())->postJson("/api/v1/documents/{$voided->id}/revoke", ['reason' => 'سبب الإلغاء الثاني'])->assertStatus(409);
    }

    public function test_revoke_writes_the_audit_fields(): void
    {
        $doc = $this->issueBranchDoc();
        $dir = $this->dir();
        $this->actingAs($dir)->postJson("/api/v1/documents/{$doc->id}/revoke", ['reason' => 'صدرت بالخطأ لطالب آخر'])->assertOk();
        $row = DB::table('system_audit_trails')->where('event_type', 'DOCUMENT_REVOKED')->where('entity_id', (string) $doc->id)->first();
        $this->assertNotNull($row);
        $this->assertSame($dir->id, (int) $row->user_id);
        $this->assertSame('issued_document', $row->entity_type);
        $this->assertSame('صدرت بالخطأ لطالب آخر', $row->reason);
        $this->assertStringContainsString('VALID', (string) $row->old_values);
        $this->assertStringContainsString('REVOKED', (string) $row->new_values);
        $this->assertNotNull($row->created_at);
    }

    public function test_an_audit_failure_leaves_no_state_change(): void
    {
        $doc = $this->issueBranchDoc();
        $this->mock(AuditLedger::class, fn ($m) => $m->shouldReceive('record')->andThrow(new \RuntimeException('ledger down')));
        $this->actingAs($this->dir())->postJson("/api/v1/documents/{$doc->id}/revoke", ['reason' => 'صدرت بالخطأ لطالب آخر'])->assertStatus(500);

        $this->assertSame('VALID', $doc->fresh()->status);
        $this->assertNull($doc->fresh()->revoked_at);
        $this->assertSame(0, IssuedDocumentEvent::where('issued_document_id', $doc->id)->where('event', 'REVOKED')->count());
    }

    public function test_a_failed_reissue_keeps_the_old_document_valid_and_voids_the_new_row(): void
    {
        $old = $this->issueBranchDoc();
        $this->mock(AuditLedger::class, fn ($m) => $m->shouldReceive('record')->andThrow(new \RuntimeException('ledger down')));
        $this->actingAs($this->docHead())->postJson("/api/v1/documents/{$old->id}/reissue", ['reason' => 'تصحيح اسم الطالب'])->assertStatus(500);

        $this->assertSame('VALID', $old->fresh()->status);
        $new = IssuedDocument::withoutGlobalScopes()->where('supersedes_id', $old->id)->first();
        $this->assertNotNull($new);
        $this->assertSame('VOID', $new->status);
    }

    public function test_serial_numbers_are_never_reused_after_revoke(): void
    {
        $a = $this->issueBranchDoc();
        $this->actingAs($this->dir())->postJson("/api/v1/documents/{$a->id}/revoke", ['reason' => 'صدرت بالخطأ لطالب آخر'])->assertOk();
        $b = $this->issueBranchDoc();
        $this->assertGreaterThan($a->serial_no, $b->serial_no);
    }

    public function test_show_returns_details_with_events_and_respects_isolation(): void
    {
        $doc = $this->issueBranchDoc();
        $r = $this->actingAs($this->dir())->getJson("/api/v1/documents/{$doc->id}")->assertOk();
        $this->assertSame($doc->serial_label, $r->json('data.serial_label'));
        $this->assertSame('ISSUED', $r->json('data.events.0.event'));
        $this->assertArrayNotHasKey('file_path', $r->json('data'));
        $this->assertArrayNotHasKey('hash_signature', $r->json('data'));

        $this->actingAs($this->userWithRole('hq_it_office'))->getJson("/api/v1/documents/{$doc->id}")->assertStatus(403);
        $this->actingAs($this->dir())->getJson('/api/v1/documents/999999')->assertStatus(404);
    }

    public function test_index_filters_and_paginates(): void
    {
        $a = $this->issueBranchDoc();
        $this->issueBranchDoc();
        $this->actingAs($this->dir())->getJson('/api/v1/documents?per_page=1')->assertOk()->assertJsonPath('meta.total', 2);
        $this->actingAs($this->dir())->getJson('/api/v1/documents?serial=' . urlencode($a->serial_label))->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($this->dir())->getJson('/api/v1/documents?status=REVOKED')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->userWithRole('branch_registrar', $this->branchA))->getJson('/api/v1/documents')->assertStatus(403);
    }

    public function test_issue_maps_serial_exhaustion_to_409_serial_busy(): void
    {
        $this->openModule();
        $e = $this->approvedEnrollment();
        $this->mock(\App\Services\Safety\SerialNumberAllocator::class)->shouldReceive('issueInt')->andThrow(new \RuntimeException('تعذّر إصدار رقم تسلسلي فريد بعد عدة محاولات بسبب تزاحم الطلبات. أعد المحاولة.'));
        $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(409)->assertJson(['code' => 'SERIAL_BUSY']);
        $this->assertSame(0, IssuedDocument::withoutGlobalScopes()->count());
    }
}
