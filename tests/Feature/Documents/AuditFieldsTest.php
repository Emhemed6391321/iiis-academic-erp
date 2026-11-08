<?php

namespace Tests\Feature\Documents;

use Illuminate\Support\Facades\DB;

/** T071: every lifecycle action writes an audit entry with actor, entity, old/new, reason, branch and a verifiable chain (SC-008); bench is dev only. */
class AuditFieldsTest extends ArchiveTestCase
{
    public function test_every_lifecycle_action_is_audited_with_its_fields_and_the_chain_verifies(): void
    {
        $this->fillSignatories(['transfer_pass_form']);
        $doc = $this->issueBranchDoc();
        $officer = $this->issuer();
        $this->actingAs($officer)->get("/api/v1/documents/{$doc->id}/file?reason=طباعة")->assertOk();
        $new = $this->actingAs($this->docHead())->postJson("/api/v1/documents/{$doc->id}/reissue", ['reason' => 'تصحيح البيانات'])->assertStatus(201)->json('data.id');
        $this->actingAs($this->dir())->postJson("/api/v1/documents/{$new}/revoke", ['reason' => 'إلغاء لأسباب إدارية'])->assertOk();
        $tid = $this->actingAs($this->dir())->postJson('/api/v1/documents/templates', ['document_type' => 'TRANSFER_PASS_FORM'])->json('data.id');
        $this->actingAs($this->dir())->postJson("/api/v1/documents/templates/{$tid}/publish")->assertOk();

        foreach (['DOCUMENT_ISSUED', 'DOCUMENT_PRINTED', 'DOCUMENT_REISSUED', 'DOCUMENT_REVOKED', 'DOCUMENT_TEMPLATE_CHANGED'] as $event) {
            $row = DB::table('system_audit_trails')->where('event_type', $event)->orderByDesc('id')->first();
            $this->assertNotNull($row, $event);
            $this->assertNotEmpty($row->user_id, "{$event} has an actor");
            $this->assertNotEmpty($row->entity_type, "{$event} has an entity");
            $this->assertNotEmpty($row->entity_id, "{$event} has an entity id");
            $this->assertNotEmpty($row->new_values, "{$event} records the new values");
        }
        foreach (['DOCUMENT_REISSUED', 'DOCUMENT_REVOKED'] as $event) {
            $row = DB::table('system_audit_trails')->where('event_type', $event)->first();
            $this->assertNotEmpty($row->reason, "{$event} has a reason");
        }
        $this->artisan('audit:verify-chain')->assertSuccessful();
    }

    public function test_central_approval_is_audited_with_the_approver(): void
    {
        $this->fillSignatories(['transfer_general_transcript']);
        $this->openModule();
        $e = $this->approvedEnrollment();
        $id = $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e, 'TRANSFER_GENERAL_TRANSCRIPT'))->json('data.id');
        $this->actingAs($this->dir())->postJson("/api/v1/documents/{$id}/approve-central")->assertOk();
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'DOCUMENT_CENTRAL_APPROVED')->where('entity_id', (string) $id)->count());
        $this->artisan('audit:verify-chain')->assertSuccessful();
    }

    public function test_bench_runs_in_development_and_refuses_in_production(): void
    {
        $this->artisan('documents:bench', ['--count' => 2, '--type' => 'DIPLOMA_PASS_FORM'])->assertSuccessful();
        $this->assertSame(0, DB::table('issued_documents')->count());

        $this->app['env'] = 'production';
        $this->artisan('documents:bench', ['--count' => 1])->assertFailed();
    }
}
