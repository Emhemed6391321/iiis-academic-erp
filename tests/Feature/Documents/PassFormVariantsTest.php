<?php

namespace Tests\Feature\Documents;

use App\Models\IssuedDocument;
use App\Models\StudentEnrollment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** T031: what the issued pass form holds. Values come from the read model; nothing is computed by the document. */
class PassFormVariantsTest extends PassFormTestCase
{
    private function issue(StudentEnrollment $e, string $type = 'TRANSFER_PASS_FORM', ?string $round = null): array
    {
        $this->openModule();
        $r = $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e, $type, $round ? ['round' => $round] : []));
        $r->assertStatus(201);
        $doc = IssuedDocument::withoutGlobalScopes()->findOrFail($r->json('data.id'));
        $payload = json_decode(DB::table('issued_document_snapshots')->where('issued_document_id', $doc->id)->value('payload'), true);

        return [$doc, $payload, Storage::disk('issued_documents')->get($doc->file_path), $r];
    }

    public function test_a_regular_student_gets_twelve_rows_with_coursework_serial_qr_and_totals(): void
    {
        [$doc, $p, $html, $r] = $this->issue($this->approvedEnrollment());
        $this->assertCount(12, $p['rows']);
        $this->assertContains('coursework', $p['columns']);
        $this->assertSame('TPF-2026-00001', $doc->serial_label);
        $this->assertSame('71.25', $p['totals']['percentage']);
        $this->assertSame('847.30', $p['totals']['mark']);
        $this->assertSame('1200.00', $p['totals']['max']);
        $this->assertSame('70.10', $p['rows'][0]['total']);
        $this->assertStringContainsString('<svg', $html);
        $this->assertStringContainsString($doc->serial_label, $html);
        $this->assertStringContainsString('مادة رقم 12', $html);
        $this->assertStringContainsString('أعمال السنة', $html);
        $this->assertStringContainsString('71.25', $html);
        $this->assertStringContainsString('اسم approved_by', $html);
        $this->assertNotEmpty($r->json('data.download_url'));
    }

    public function test_intisab_hides_coursework_and_the_title_says_intisab(): void
    {
        [, $p, $html] = $this->issue($this->approvedEnrollment(null, 'INTISAB'));
        $this->assertNotContains('coursework', $p['columns']);
        $this->assertStringContainsString('انتساب', $p['doc']['title']);
        $this->assertStringNotContainsString('أعمال السنة', $html);
    }

    public function test_a_blind_students_eleven_rows_are_printed_as_given(): void
    {
        $eleven = array_slice($this->twelve(), 0, 11);
        [, $p] = $this->issue($this->approvedEnrollment(null, 'REGULAR', $eleven, ['totals' => ['total_mark' => 77000, 'total_max' => 110000]]));
        $this->assertCount(11, $p['rows']);
    }

    public function test_second_round_shows_the_first_round_exam_as_excluded(): void
    {
        $subjects = [array_merge($this->twelve()[0], ['first_round_exam' => ['round' => 'FIRST', 'value' => 3100, 'excluded' => true]])];
        $e = $this->approvedEnrollment(null, 'REGULAR', $subjects, [], 'SECOND');
        [, $p, $html] = $this->issue($e, 'TRANSFER_PASS_FORM', 'SECOND');
        $this->assertSame('31.00', $p['rows'][0]['round1']);
        $this->assertTrue($p['rows'][0]['round1_excluded']);
        $this->assertSame('50.10', $p['rows'][0]['round2']);
        $this->assertStringContainsString('مستبعد', $html);
    }

    public function test_the_general_result_is_the_label_of_the_stored_outcome(): void
    {
        [, $p] = $this->issue($this->approvedEnrollment(null, 'REGULAR', null, ['outcome' => 'SECOND_ROUND']));
        $this->assertSame('مؤهل للدور الثاني', $p['totals']['result']);
    }

    public function test_the_diploma_form_is_issued_by_a_central_issuer_only(): void
    {
        $this->openModule();
        $e = $this->approvedEnrollment();
        $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e, 'DIPLOMA_PASS_FORM'))->assertStatus(422)->assertJson(['gate' => 'SCOPE_FORBIDDEN']);
        $dir = $this->userWithRole('hq_documents_unit_head');
        $this->actingAs($dir)->postJson('/api/v1/documents/issue', $this->body($e, 'DIPLOMA_PASS_FORM'))->assertStatus(201);
        $this->assertSame('DPF-2026-00001', DB::table('issued_documents')->value('serial_label'));
    }
}
