<?php

namespace Tests\Feature\Documents;

use App\Models\IssuedDocument;
use App\Models\IssuedDocumentEvent;
use App\Models\IssuedDocumentSnapshot;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

/** T045: reprint streams the very archived bytes, scoped per N-3; tampering is refused; nothing can edit or delete an archived document. */
class ArchiveImmutabilityTest extends ArchiveTestCase
{
    public function test_reprint_streams_the_stored_bytes_after_signatory_template_and_rule_changes(): void
    {
        $doc = $this->issueBranchDoc();
        $original = $this->archivedBytes($doc);

        DB::table('official_document_signatories')->where('document_code', 'transfer_pass_form')->update(['custom_name_override' => 'اسم مختلف تماما']);
        DB::table('document_templates')->update(['version' => 99]);

        $r = $this->actingAs($this->issuer())->get('/api/v1/documents/' . $doc->id . '/file')->assertOk();
        $this->assertStringContainsString('inline', $r->headers->get('Content-Disposition'));
        $streamed = $r->streamedContent();
        $this->assertSame(hash('sha256', $original), hash('sha256', $streamed));
        $this->assertSame($doc->file_sha256, hash('sha256', $streamed));
    }

    public function test_reprint_increments_print_count_and_writes_event_and_audit(): void
    {
        $doc = $this->issueBranchDoc();
        $this->actingAs($this->issuer())->get('/api/v1/documents/' . $doc->id . '/file?reason=' . urlencode('طلب الطالب'))->assertOk();
        $this->actingAs($this->issuer())->get('/api/v1/documents/' . $doc->id . '/file?reason=' . urlencode('نسخة إضافية للملف'))->assertOk();

        $this->assertSame(2, $doc->fresh()->print_count);
        $this->assertSame(2, IssuedDocumentEvent::where('issued_document_id', $doc->id)->where('event', 'PRINTED')->count());
        $this->assertSame(2, DB::table('system_audit_trails')->where('event_type', 'DOCUMENT_PRINTED')->where('entity_id', (string) $doc->id)->count());
        $this->assertSame($doc->file_sha256, $doc->fresh()->file_sha256);
    }

    public function test_reprint_scope_follows_n3(): void
    {
        $branchDoc = $this->issueBranchDoc();
        $centralDoc = $this->issueCentralDoc();

        $this->actingAs($this->userWithRole('branch_manager', $this->branchA))->get("/api/v1/documents/{$branchDoc->id}/file")->assertOk();
        $this->actingAs($this->issuer($this->branchB))->get("/api/v1/documents/{$branchDoc->id}/file")->assertStatus(404);
        $this->actingAs($this->issuer())->get("/api/v1/documents/{$centralDoc->id}/file")->assertStatus(403);

        $head = $this->docHead();
        $this->actingAs($head)->get("/api/v1/documents/{$centralDoc->id}/file")->assertOk();
        $this->actingAs($head)->get("/api/v1/documents/{$branchDoc->id}/file")->assertStatus(403);

        $this->actingAs($this->userWithRole('hq_it_office'))->get("/api/v1/documents/{$branchDoc->id}/file")->assertStatus(403);
    }

    public function test_closed_module_answers_423_for_file_and_show(): void
    {
        $doc = $this->issueBranchDoc();
        FeatureSwitch::set('official_documents', false);
        $this->actingAs($this->issuer())->get("/api/v1/documents/{$doc->id}/file")->assertStatus(423);
        $this->actingAs($this->dir())->getJson("/api/v1/documents/{$doc->id}")->assertStatus(423);
    }

    public function test_reprint_only_serves_a_valid_document(): void
    {
        $doc = $this->issueBranchDoc();
        $this->actingAs($this->dir())->postJson("/api/v1/documents/{$doc->id}/revoke", ['reason' => 'خطأ في بيانات الطالب'])->assertOk();
        $this->actingAs($this->issuer())->getJson("/api/v1/documents/{$doc->id}/file")->assertStatus(409)->assertJson(['code' => 'DOCUMENT_NOT_PRINTABLE']);
    }

    public function test_a_tampered_file_is_refused_recorded_and_shown_as_tampered_publicly(): void
    {
        $doc = $this->issueBranchDoc();
        Storage::disk('issued_documents')->put($doc->file_path, $this->archivedBytes($doc) . '<!-- edited -->');

        $this->actingAs($this->issuer())->getJson("/api/v1/documents/{$doc->id}/file")->assertStatus(409)->assertJson(['code' => 'INTEGRITY_FAILED']);
        $this->assertSame(1, IssuedDocumentEvent::where('issued_document_id', $doc->id)->where('event', 'INTEGRITY_FAILED')->count());
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'DOCUMENT_INTEGRITY_FAILED')->where('entity_id', (string) $doc->id)->count());
        $this->assertSame(0, $doc->fresh()->print_count);
        $this->assertSame('TAMPERED', $this->getJson('/api/v1/verify/' . $doc->document_uuid)->json('data.status'));
    }

    public function test_a_forged_hmac_is_refused_too(): void
    {
        $doc = $this->issueBranchDoc();
        DB::table('issued_documents')->where('id', $doc->id)->update(['hash_signature' => str_repeat('a', 64)]);
        $this->actingAs($this->issuer())->getJson("/api/v1/documents/{$doc->id}/file")->assertStatus(409)->assertJson(['code' => 'INTEGRITY_FAILED']);
    }

    public function test_no_route_allows_put_patch_or_delete_on_documents(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (! str_contains($route->uri(), 'documents') || str_contains($route->uri(), 'student')) {
                continue;
            }
            $this->assertEmpty(array_intersect(['PUT', 'PATCH', 'DELETE'], $route->methods()), 'mutating verb on ' . $route->uri());
        }
    }

    public function test_even_super_admin_cannot_edit_or_delete_an_archived_document_or_snapshot(): void
    {
        $doc = $this->issueBranchDoc();
        $this->actingAs($this->superAdmin());
        $snapshot = IssuedDocumentSnapshot::where('issued_document_id', $doc->id)->firstOrFail();

        foreach ([
            fn () => $snapshot->update(['payload' => '{}']),
            fn () => $snapshot->delete(),
            fn () => IssuedDocumentSnapshot::query()->delete(),
            fn () => IssuedDocument::withoutGlobalScopes()->findOrFail($doc->id)->update(['file_sha256' => str_repeat('0', 64)]),
            fn () => IssuedDocument::withoutGlobalScopes()->findOrFail($doc->id)->update(['serial_label' => 'X-1']),
            fn () => IssuedDocument::withoutGlobalScopes()->findOrFail($doc->id)->delete(),
            fn () => IssuedDocumentEvent::query()->delete(),
        ] as $attempt) {
            $refused = false;
            try {
                $attempt();
            } catch (\Throwable) {
                $refused = true;
            }
            $this->assertTrue($refused, 'an archived record was changed');
        }
        $this->assertSame($doc->file_sha256, $doc->fresh()->file_sha256);
    }
}
