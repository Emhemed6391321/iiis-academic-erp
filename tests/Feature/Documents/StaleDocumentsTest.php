<?php

namespace Tests\Feature\Documents;

use App\Events\ResultsChanged;
use App\Models\IssuedDocumentEvent;
use App\Models\IssuedDocumentSnapshot;

/** T048: a ResultsChanged event only flags VALID documents of those enrollments; the snapshot is never altered. */
class StaleDocumentsTest extends ArchiveTestCase
{
    private function fire($e, ?array $ids = null): void
    {
        event(new ResultsChanged((int) $e->academic_year_id, (int) $e->branch_id, null, 'FIRST', $ids ?? [$e->id], ResultsChanged::CAUSE_APPEAL));
    }

    public function test_results_changed_flags_valid_documents_without_touching_the_snapshot(): void
    {
        $e = $this->approvedEnrollment();
        $doc = $this->issueBranchDoc($e);
        $other = $this->issueBranchDoc();
        $before = IssuedDocumentSnapshot::where('issued_document_id', $doc->id)->first()->payload_sha256;

        $this->fire($e);
        $this->fire($e);

        $this->assertNotNull($doc->fresh()->source_changed_at);
        $this->assertNull($other->fresh()->source_changed_at);
        $this->assertSame('VALID', $doc->fresh()->status);
        $this->assertSame($before, IssuedDocumentSnapshot::where('issued_document_id', $doc->id)->first()->payload_sha256);
        $this->assertSame(1, IssuedDocumentEvent::where('issued_document_id', $doc->id)->where('event', 'SOURCE_CHANGED')->count());
        $this->assertTrue($this->getJson('/api/v1/verify/' . $doc->document_uuid)->json('data.is_valid'));
    }

    public function test_revoked_documents_are_not_flagged_and_stale_endpoint_lists_flagged_ones(): void
    {
        $e = $this->approvedEnrollment();
        $doc = $this->issueBranchDoc($e);
        $e2 = $this->approvedEnrollment();
        $dead = $this->issueBranchDoc($e2);
        $this->actingAs($this->dir())->postJson("/api/v1/documents/{$dead->id}/revoke", ['reason' => 'صدرت بالخطأ لطالب آخر'])->assertOk();

        $this->fire($e, [$e->id, $e2->id]);
        $this->assertNull($dead->fresh()->source_changed_at);

        $r = $this->actingAs($this->dir())->getJson('/api/v1/documents/stale')->assertOk();
        $this->assertSame([$doc->id], array_column($r->json('data'), 'id'));
        $this->actingAs($this->userWithRole('branch_registrar', $this->branchA))->getJson('/api/v1/documents/stale')->assertStatus(403);
    }

    public function test_stale_list_is_paged_with_total_and_capped_per_page(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $e = $this->approvedEnrollment();
            $this->issueBranchDoc($e);
            $this->fire($e);
        }

        $all = $this->actingAs($this->dir())->getJson('/api/v1/documents/stale')->assertOk();
        $this->assertCount(3, $all->json('data'));
        $this->assertSame(3, $all->json('meta.total'));
        $this->assertSame(50, $all->json('meta.per_page'));

        $p2 = $this->actingAs($this->dir())->getJson('/api/v1/documents/stale?per_page=2&page=2')->assertOk();
        $this->assertCount(1, $p2->json('data'));
        $this->assertSame(2, $p2->json('meta.last_page'));
        $this->assertSame(2, $p2->json('meta.current_page'));

        $this->assertSame(200, $this->actingAs($this->dir())->getJson('/api/v1/documents/stale?per_page=9999')->json('meta.per_page'));
    }
}
