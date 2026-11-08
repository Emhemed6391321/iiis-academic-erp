<?php

namespace Tests\Feature\Documents;

use App\Models\IssuedDocumentEvent;
use Illuminate\Support\Facades\DB;

/** K-10: the first print of a document (the original issue) needs no reason; every later reprint needs a written reason of at least 5 characters, audited. */
class ReprintReasonTest extends ArchiveTestCase
{
    public function test_the_first_print_after_issue_needs_no_reason(): void
    {
        $doc = $this->issueBranchDoc();
        $this->actingAs($this->issuer())->get('/api/v1/documents/' . $doc->id . '/file')->assertOk();
        $this->assertSame(1, $doc->fresh()->print_count);
    }

    public function test_a_reprint_without_a_reason_is_refused_in_arabic_and_changes_nothing(): void
    {
        $doc = $this->issueBranchDoc();
        $this->actingAs($this->issuer())->get('/api/v1/documents/' . $doc->id . '/file')->assertOk();

        $r = $this->actingAs($this->issuer())->getJson('/api/v1/documents/' . $doc->id . '/file')->assertStatus(422)
            ->assertJson(['success' => false, 'code' => 'REPRINT_REASON_REQUIRED']);
        $this->assertStringContainsString('سبب', $r->json('message'));
        $this->assertSame(1, $doc->fresh()->print_count);
        $this->assertSame(1, IssuedDocumentEvent::where('issued_document_id', $doc->id)->where('event', 'PRINTED')->count());
    }

    public function test_a_too_short_reason_is_refused(): void
    {
        $doc = $this->issueBranchDoc();
        $this->actingAs($this->issuer())->get('/api/v1/documents/' . $doc->id . '/file')->assertOk();
        $this->actingAs($this->issuer())->getJson('/api/v1/documents/' . $doc->id . '/file?reason=' . urlencode('  تلف '))->assertStatus(422);
        $this->assertSame(1, $doc->fresh()->print_count);
    }

    public function test_a_valid_reason_reprints_and_is_stored_in_the_event_and_the_audit(): void
    {
        $doc = $this->issueBranchDoc();
        $this->actingAs($this->issuer())->get('/api/v1/documents/' . $doc->id . '/file')->assertOk();
        $this->actingAs($this->issuer())->get('/api/v1/documents/' . $doc->id . '/file?reason=' . urlencode('تلفت النسخة الورقية'))->assertOk();

        $this->assertSame(2, $doc->fresh()->print_count);
        $this->assertSame('تلفت النسخة الورقية', IssuedDocumentEvent::where('issued_document_id', $doc->id)->where('event', 'PRINTED')->orderByDesc('id')->value('reason'));
        $this->assertSame('تلفت النسخة الورقية', DB::table('system_audit_trails')->where('event_type', 'DOCUMENT_PRINTED')->where('entity_id', (string) $doc->id)->orderByDesc('id')->value('reason'));
    }
}
