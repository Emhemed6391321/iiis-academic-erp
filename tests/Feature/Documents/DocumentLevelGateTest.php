<?php

namespace Tests\Feature\Documents;

use Illuminate\Support\Facades\DB;

/** Transfer documents are for years 1-2; diploma and grade-3 documents for year 3 only (owner decision 2026-11-22). */
class DocumentLevelGateTest extends ArchiveTestCase
{
    public function test_a_diploma_or_grade3_document_is_refused_for_a_first_year_student(): void
    {
        $this->openModule();
        $e = $this->approvedEnrollment();
        foreach (['DIPLOMA_PASS_STATEMENT', 'DIPLOMA_PASS_FORM', 'DIPLOMA_GENERAL_TRANSCRIPT', 'GRADE3_PASS_STATEMENT', 'GRADE3_TRANSCRIPT'] as $type) {
            $body = ['document_type' => $type, 'student_id' => $e->student_id, 'enrollment_id' => $e->id];
            $this->actingAs($this->docHead())->postJson('/api/v1/documents/issue', $body)
                ->assertStatus(422)->assertJson(['gate' => 'LEVEL_MISMATCH', 'message' => 'هذه الوثيقة لطلاب السنة الثالثة فقط.']);
        }
        $this->assertSame(0, DB::table('issued_documents')->count(), 'no serial is consumed');
    }

    public function test_a_transfer_document_is_refused_for_a_third_year_student(): void
    {
        $this->openModule();
        $e = $this->approvedEnrollment();
        DB::table('student_enrollments')->where('id', $e->id)->update(['study_year_id' => $this->level(3)->id]);
        $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e))
            ->assertStatus(422)->assertJson(['gate' => 'LEVEL_MISMATCH', 'message' => 'هذه الوثيقة لطلاب السنتين الأولى والثانية فقط.']);
    }

    public function test_a_third_year_student_gets_the_diploma_statement(): void
    {
        $doc = $this->issueCentralDoc();
        $this->assertSame('DPF', substr((string) $doc->serial_label, 0, 3));
    }
}
