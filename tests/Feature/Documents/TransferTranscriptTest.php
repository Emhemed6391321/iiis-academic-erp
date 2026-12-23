<?php

namespace Tests\Feature\Documents;

use App\Models\DocumentType;
use App\Models\IssuedDocument;
use Illuminate\Support\Facades\DB;

/** Administration decision 2026-12-14: the years 1-2 transcript, signed by the institute's head of studies and exams and the director. */
class TransferTranscriptTest extends PassFormTestCase
{
    public function test_the_type_and_its_own_two_signature_slots_exist(): void
    {
        $type = DocumentType::where('code', 'TRANSFER_TRANSCRIPT')->firstOrFail();
        $this->assertSame('BRANCH', $type->scope);
        $this->assertSame(['prepared_by', 'approved_by'], $type->requires_signatories);
        $this->assertSame('transfer_transcript', $type->signatory_document_code);
        $this->assertSame(2, DB::table('official_document_signatories')->where('document_code', 'transfer_transcript')->where('is_active', true)->count());
    }

    public function test_it_prints_the_approved_result_with_head_of_exams_then_director(): void
    {
        $this->openModule();
        $this->fillSignatories(['transfer_transcript']);
        $e = $this->approvedEnrollment();

        $id = $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e, 'TRANSFER_TRANSCRIPT'))->assertStatus(201)->json('data.id');
        $html = \Storage::disk('issued_documents')->get(IssuedDocument::withoutGlobalScopes()->findOrFail($id)->file_path);

        $this->assertStringContainsString('بطاقة تقدير الدرجات', $html);
        $this->assertStringContainsString('المقرر', $html);
        $this->assertStringContainsString('مادة رقم 12', $html);
        $this->assertLessThan(strpos($html, 'data-signature="approved_by"'), strpos($html, 'data-signature="prepared_by"'));
        $this->assertStringContainsString('TTR', (string) IssuedDocument::withoutGlobalScopes()->findOrFail($id)->serial_label);
    }

    public function test_a_year_three_student_is_refused(): void
    {
        $this->openModule();
        $this->fillSignatories(['transfer_transcript']);
        $e = $this->approvedEnrollment();
        DB::table('student_enrollments')->where('id', $e->id)->update(['study_year_id' => $this->level(3)->id]);

        $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e, 'TRANSFER_TRANSCRIPT'))->assertStatus(422);
    }
}
