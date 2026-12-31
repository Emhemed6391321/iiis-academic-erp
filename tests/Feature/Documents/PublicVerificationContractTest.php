<?php

namespace Tests\Feature\Documents;

use App\Models\IssuedDocument;
use App\Services\Documents\VerificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** T039: the public verdict is a fixed whitelist; nothing sensitive can appear, whatever the document state. */
class PublicVerificationContractTest extends PassFormTestCase
{
    private function issued(): IssuedDocument
    {
        $this->openModule();
        $e = $this->approvedEnrollment();
        DB::table('students')->where('id', $e->student_id)->update(['national_id' => '119900123456', 'phone' => '0911234567']);
        $id = $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(201)->json('data.id');

        return IssuedDocument::withoutGlobalScopes()->findOrFail($id);
    }

    public function test_a_valid_document_returns_exactly_the_whitelist_and_no_pii(): void
    {
        $doc = $this->issued();
        $r = $this->getJson('/api/v1/verify/' . $doc->document_uuid)->assertOk();
        $r->assertHeader('X-Robots-Tag', 'noindex');
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));

        $data = $r->json('data');
        $this->assertTrue($data['exists']);
        $this->assertSame('VALID', $data['status']);
        $this->assertTrue($data['is_valid']);
        $this->assertSame(VerificationService::WHITELIST, array_keys($data['document']));
        $this->assertSame($doc->serial_label, $data['document']['serial']);
        $this->assertSame('استمارة نجاح سنوات النقل', $data['document']['type']);
        $this->assertSame('ناجح - منقول للمستوى التالي', $data['document']['result']);
        $this->assertFalse($data['document']['reissued']);

        $body = $r->getContent();
        foreach (['119900123456', '0911234567', 'national', 'phone', 'address', 'hash', 'student_id', 'revoke_reason', $doc->file_sha256, $doc->hash_signature, '70.10'] as $secret) {
            $this->assertStringNotContainsStringIgnoringCase((string) $secret, $body, "leaked: {$secret}");
        }
        $page = $this->get('/verify/' . $doc->document_uuid)->assertOk();
        foreach (['119900123456', '0911234567', $doc->file_sha256, '70.10'] as $secret) {
            $this->assertStringNotContainsString($secret, $page->getContent());
        }
        $this->assertStringContainsString('وثيقة صحيحة وسارية', $page->getContent());
        $page->assertHeader('X-Robots-Tag', 'noindex');
    }

    /** 2.46.2: the printed date and the verification date are the day in Libya, also just after midnight */
    public function test_a_document_issued_after_midnight_carries_that_day(): void
    {
        \Carbon\Carbon::setTestNow('2026-12-31 22:30:00'); // 00:30 on 1 January in Libya
        $doc = $this->issued();
        $this->assertSame('2027-01-01', $this->getJson('/api/v1/verify/' . $doc->document_uuid)->json('data.document.issued_on'));
        $payload = json_decode((string) DB::table('issued_document_snapshots')->where('issued_document_id', $doc->id)->value('payload'), true);
        $this->assertSame('2027-01-01', $payload['doc']['issued_gregorian']);
        \Carbon\Carbon::setTestNow();
    }

    public function test_statuses_pending_revoked_reissued_follow_the_archive_at_once(): void
    {
        $doc = $this->issued();
        foreach ([
            [IssuedDocument::STATUS_PENDING_CENTRAL, false], [IssuedDocument::STATUS_VALID, true], [IssuedDocument::STATUS_REVOKED, false], [IssuedDocument::STATUS_REISSUED, false],
        ] as [$status, $valid]) {
            DB::table('issued_documents')->where('id', $doc->id)->update(['status' => $status, 'revoked_at' => $status === 'REVOKED' ? now() : null, 'revoke_reason' => 'سبب سري طويل جداً']);
            $d = $this->getJson('/api/v1/verify/' . $doc->document_uuid)->assertOk()->json('data');
            $this->assertSame($status, $d['status']);
            $this->assertSame($valid, $d['is_valid']);
            $this->assertStringNotContainsString('سبب سري', json_encode($d, JSON_UNESCAPED_UNICODE));
        }
        $this->assertSame(true, $d['document']['reissued']);
    }

    public function test_a_changed_archive_file_is_tampered_and_shows_no_content(): void
    {
        $doc = $this->issued();
        Storage::disk('issued_documents')->put($doc->file_path, 'altered');
        $d = $this->getJson('/api/v1/verify/' . $doc->document_uuid)->assertOk()->json('data');
        $this->assertSame('TAMPERED', $d['status']);
        $this->assertFalse($d['is_valid']);
        $this->assertNull($d['document']);
    }

    public function test_a_forged_signature_is_tampered(): void
    {
        $doc = $this->issued();
        DB::table('issued_documents')->where('id', $doc->id)->update(['hash_signature' => str_repeat('a', 64)]);
        $this->assertSame('TAMPERED', $this->getJson('/api/v1/verify/' . $doc->document_uuid)->json('data.status'));
    }

    public function test_unknown_and_malformed_codes_answer_the_same_404_and_a_void_row_is_not_found(): void
    {
        $doc = $this->issued();
        DB::table('issued_documents')->where('id', $doc->id)->update(['status' => 'VOID']);
        $bodies = [];
        foreach (['00000000-0000-4000-8000-000000000000', 'not-a-uuid', $doc->document_uuid] as $code) {
            $r = $this->getJson('/api/v1/verify/' . $code)->assertStatus(404);
            $bodies[] = $r->getContent();
        }
        $this->assertSame($bodies[0], $bodies[1]);
        $this->assertSame($bodies[0], $bodies[2]);
        $this->assertSame('NOT_FOUND', json_decode($bodies[0], true)['data']['status']);
    }

    public function test_the_verdict_arrives_well_inside_the_three_second_goal(): void
    {
        $doc = $this->issued();
        $t = microtime(true);
        $this->getJson('/api/v1/verify/' . $doc->document_uuid)->assertOk();
        $this->assertLessThan(3.0, microtime(true) - $t);
    }
}
