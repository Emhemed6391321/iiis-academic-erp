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
        $this->assertSame(1, (int) \Illuminate\Support\Facades\DB::table('issued_document_snapshots')->where('issued_document_id', $doc->id)->value('rule_set_version_id'), 'FR-019: the rule version of the result is archived');
        $this->assertSame('71.25', $p['totals']['percentage']);
        $this->assertSame('847.30', $p['totals']['mark']);
        $this->assertSame('1200', $p['totals']['max']);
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
        $this->assertSame('31', $p['rows'][0]['round1']);
        $this->assertTrue($p['rows'][0]['round1_excluded']);
        $this->assertSame('50.10', $p['rows'][0]['round2']);
        $this->assertStringContainsString('مستبعد', $html);
    }

    public function test_a_subject_passed_in_the_first_round_keeps_its_mark_under_the_first_round(): void
    {
        $subjects = [array_merge($this->twelve()[0], ['first_round_exam' => ['round' => 'FIRST', 'value' => 0, 'absence' => 'UNEXCUSED', 'excluded' => true]]), $this->twelve()[1]];
        [, $p, $html] = $this->issue($this->approvedEnrollment(null, 'REGULAR', $subjects, [], 'SECOND'), 'TRANSFER_PASS_FORM', 'SECOND');
        $this->assertSame(['غائب', false], [$p['rows'][0]['round1'], $p['rows'][0]['round1_excluded']]);
        $this->assertNotSame('', $p['rows'][0]['round2']);
        $this->assertNotSame('', $p['rows'][1]['round1']);
        $this->assertSame(['', false], [$p['rows'][1]['round2'], $p['rows'][1]['round1_excluded']]);
        $this->assertStringContainsString('<th>الدور</th><td colspan="3">الدور الثاني</td>', $html);
    }

    public function test_the_general_result_is_the_label_of_the_stored_outcome(): void
    {
        $this->fillSignatories(['transfer_transcript']);
        [, $p] = $this->issue($this->approvedEnrollment(null, 'REGULAR', null, ['outcome' => 'SECOND_ROUND']), 'TRANSFER_TRANSCRIPT');
        $this->assertSame('مؤهل للدور الثاني', $p['totals']['result']);
    }

    /** 2.23.4: a document that says the student passed is refused, before a serial, unless the stored outcome is a pass. */
    public function test_a_pass_document_is_refused_for_a_student_who_did_not_pass(): void
    {
        $this->openModule();
        $this->fillSignatories(['diploma_pass_statement', 'grade3_pass_statement', 'grade3_transcript']);
        $central = $this->userWithRole('hq_documents_unit_head');
        foreach (['TRANSFER_PASS_FORM' => 'SECOND_ROUND', 'DIPLOMA_PASS_FORM' => 'FAILED', 'DIPLOMA_PASS_STATEMENT' => 'FAILED', 'GRADE3_PASS_STATEMENT' => 'SUPPLEMENTARY'] as $type => $outcome) {
            $e = $this->approvedEnrollment(null, 'REGULAR', null, ['outcome' => $outcome]);
            $user = $type === 'TRANSFER_PASS_FORM' ? $this->issuer() : $central;
            $this->actingAs($user)->postJson('/api/v1/documents/issue', $this->body($e, $type))->assertStatus(422)->assertJson(['gate' => 'NOT_PASSED']);
        }
        $this->assertSame(0, IssuedDocument::withoutGlobalScopes()->count());

        $e = $this->approvedEnrollment(null, 'REGULAR', null, ['outcome' => 'FAILED']);
        $this->actingAs($central)->postJson('/api/v1/documents/issue', $this->body($e, 'GRADE3_TRANSCRIPT'))->assertStatus(201);
    }

    public function test_the_statement_wording_follows_the_students_gender(): void
    {
        $this->openModule();
        $this->fillSignatories(['diploma_pass_statement']);
        foreach (['FEMALE' => ['المولودة', 'قد نجحت في امتحانات', 'أُعطيت لها هذه الإفادة بناءً على طلبها'], 'MALE' => ['المولود', 'قد نجح في امتحانات', 'أُعطيت له هذه الإفادة بناءً على طلبه']] as $gender => $phrases) {
            $e = $this->approvedEnrollment(null, 'REGULAR', null, ['outcome' => 'GRADUATED']);
            DB::table('students')->where('id', $e->student_id)->update(['gender' => $gender]);
            $id = $this->actingAs($this->userWithRole('hq_documents_unit_head'))->postJson('/api/v1/documents/issue', $this->body($e, 'DIPLOMA_PASS_STATEMENT'))->assertStatus(201)->json('data.id');
            $text = preg_replace('/\s+/u', ' ', strip_tags(Storage::disk('issued_documents')->get(IssuedDocument::withoutGlobalScopes()->findOrFail($id)->file_path)));
            foreach ($phrases as $phrase) {
                $this->assertStringContainsString($phrase, $text);
            }
        }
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
