<?php

namespace Tests\Feature\Documents;

use App\Exceptions\Results\GateDenied;
use App\Models\IssuedDocument;
use App\Services\Results\ResultGate;
use Illuminate\Support\Facades\DB;

/** T053 (US4): the five central documents, their own counters, the scope rule and the results gate. */
class CentralDocumentsTest extends ArchiveTestCase
{
    private const CENTRAL = ['DIPLOMA_GENERAL_TRANSCRIPT', 'DIPLOMA_PASS_STATEMENT', 'DIPLOMA_PASS_FORM', 'GRADE3_PASS_STATEMENT', 'GRADE3_TRANSCRIPT'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fillSignatories(['diploma_general_transcript', 'diploma_pass_statement', 'diploma_pass_form', 'grade3_pass_statement', 'grade3_transcript']);
        $this->openModule();
    }

    public function test_all_five_central_types_issue_for_the_documents_unit_head(): void
    {
        $e = $this->approvedEnrollment();
        foreach (self::CENTRAL as $code) {
            $r = $this->actingAs($this->docHead())->postJson('/api/v1/documents/issue', $this->body($e, $code))->assertStatus(201);
            $this->assertSame('VALID', $r->json('data.status'), $code);
            $this->assertStringStartsWith($this->docType($code)->serial_prefix . '-', $r->json('data.serial_label'));
        }
        $this->assertSame(5, IssuedDocument::withoutGlobalScopes()->count());
    }

    public function test_each_type_has_its_own_serial_counter(): void
    {
        $e = $this->approvedEnrollment();
        $a = $this->actingAs($this->docHead())->postJson('/api/v1/documents/issue', $this->body($e, 'DIPLOMA_PASS_STATEMENT'))->json('data.serial_label');
        $b = $this->actingAs($this->docHead())->postJson('/api/v1/documents/issue', $this->body($e, 'GRADE3_PASS_STATEMENT'))->json('data.serial_label');
        $c = $this->actingAs($this->docHead())->postJson('/api/v1/documents/issue', $this->body($e, 'DIPLOMA_PASS_STATEMENT'))->json('data.serial_label');
        $this->assertStringEndsWith('-00001', $a);
        $this->assertStringEndsWith('-00001', $b);
        $this->assertStringEndsWith('-00002', $c);
    }

    public function test_a_branch_user_is_refused_with_a_permission_reason_and_no_serial(): void
    {
        $e = $this->approvedEnrollment();
        foreach (self::CENTRAL as $code) {
            $r = $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e, $code))->assertStatus(422);
            $this->assertSame('SCOPE_FORBIDDEN', $r->json('gate'), $code);
            $this->assertStringContainsString('الصلاحية المركزية', $r->json('message'));
        }
        $this->assertSame(0, DB::table('issued_documents')->count());
    }

    public function test_central_results_are_gated_by_the_result_gate(): void
    {
        $e = $this->approvedEnrollment();
        $this->mock(ResultGate::class)->shouldReceive('assert')->times(5)->with($e->branch_id, $e->academic_year_id, 'FIRST', ResultGate::OFFICIAL_DOCUMENTS)
            ->andThrow(GateDenied::for(ResultGate::OFFICIAL_DOCUMENTS, 'BRANCH_READY', 'CENTRAL_APPROVED'));
        foreach (self::CENTRAL as $code) {
            $this->actingAs($this->docHead())->postJson('/api/v1/documents/issue', $this->body($e, $code))
                ->assertStatus(422)->assertJson(['gate' => 'RESULTS_NOT_APPROVED']);
        }
        $this->assertSame(0, DB::table('issued_documents')->count());
    }

    public function test_the_statement_is_text_and_the_form_is_a_table_and_they_are_separate_types(): void
    {
        $e = $this->approvedEnrollment();
        $statement = $this->actingAs($this->docHead())->postJson('/api/v1/documents/issue', $this->body($e, 'DIPLOMA_PASS_STATEMENT'))->json('data.id');
        $form = $this->actingAs($this->docHead())->postJson('/api/v1/documents/issue', $this->body($e, 'DIPLOMA_PASS_FORM'))->json('data.id');
        $this->assertNotSame(
            IssuedDocument::withoutGlobalScopes()->find($statement)->document_type_id,
            IssuedDocument::withoutGlobalScopes()->find($form)->document_type_id,
        );

        $text = $this->archivedBytes(IssuedDocument::withoutGlobalScopes()->find($statement));
        $this->assertStringContainsString('بنسبة مئوية', $text);
        $this->assertStringContainsString('71.25', $text);
        $this->assertStringContainsString('الدور الأول', $text);
        $this->assertStringNotContainsString('data-row="subject"', $text);
        $this->assertSame(12, substr_count($this->archivedBytes(IssuedDocument::withoutGlobalScopes()->find($form)), 'data-row="subject"'));
    }

    public function test_the_central_header_has_no_branch_part_and_signatories_come_from_the_server(): void
    {
        $e = $this->approvedEnrollment();
        $id = $this->actingAs($this->docHead())->postJson('/api/v1/documents/issue', $this->body($e, 'GRADE3_TRANSCRIPT'))->json('data.id');
        $doc = IssuedDocument::withoutGlobalScopes()->find($id);
        $payload = json_decode($doc->snapshot->payload, true);
        $this->assertSame('المعهد التخصصي للدراسات الإسلامية', $payload['header']['institute']);
        $this->assertSame(['prepared_by', 'approved_by'], array_column($payload['signatories'], 'slot_key'));
        $this->assertSame('اسم prepared_by', $payload['signatories'][0]['name']);
    }

    public function test_the_documents_unit_head_sees_the_central_types_and_the_branch_user_none_of_them(): void
    {
        $head = array_column($this->actingAs($this->docHead())->getJson('/api/v1/documents/types')->json('data'), 'code');
        foreach (self::CENTRAL as $code) {
            $this->assertContains($code, $head);
        }
        $branch = array_column($this->actingAs($this->issuer())->getJson('/api/v1/documents/types')->json('data'), 'code');
        $this->assertSame([], array_intersect(self::CENTRAL, $branch));
    }
}
