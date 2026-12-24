<?php

namespace Tests\Feature\Documents;

use App\Models\IssuedDocument;
use Illuminate\Support\Facades\Storage;

/** 2.31.0: «وثيقة رسوب» for a third-year student whose final result is a fail. */
class FailDocumentTest extends PassFormTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->openModule();
        $this->fillSignatories(['grade3_fail_form']);
    }

    public function test_it_prints_the_marks_and_the_result_of_a_failed_student(): void
    {
        foreach (['FAILED', 'REPEAT'] as $outcome) {
            $e = $this->approvedEnrollment(null, 'REGULAR', null, ['outcome' => $outcome], 'SECOND');
            $id = $this->actingAs($this->userWithRole('hq_documents_unit_head'))
                ->postJson('/api/v1/documents/issue', $this->body($e, 'GRADE3_FAIL_FORM', ['round' => 'SECOND']))->assertStatus(201)->json('data.id');
            $document = IssuedDocument::withoutGlobalScopes()->findOrFail($id);
            $html = Storage::disk('issued_documents')->get($document->file_path);

            $this->assertStringStartsWith('G3F-', $document->serial_label);
            $this->assertStringContainsString('وثيقة رسوب', $html);
            $this->assertStringContainsString('<td><strong>راسب</strong></td>', $html);
            $this->assertStringContainsString('<th>التقدير</th><td>-</td>', $html, 'no grade on a fail document');
            $this->assertSame(12, substr_count($html, 'data-row="subject"'));
            $this->assertSame(2, substr_count($html, 'data-signature'));
        }
    }

    public function test_it_is_refused_while_a_round_is_left_and_for_a_student_who_passed(): void
    {
        foreach (['SECOND_ROUND', 'SUPPLEMENTARY', 'SPECIAL_EXAM', 'GRADUATED'] as $outcome) {
            $e = $this->approvedEnrollment(null, 'REGULAR', null, ['outcome' => $outcome]);
            $this->actingAs($this->userWithRole('hq_documents_unit_head'))
                ->postJson('/api/v1/documents/issue', $this->body($e, 'GRADE3_FAIL_FORM'))->assertStatus(422)->assertJson(['gate' => 'NOT_FAILED']);
        }
        $this->assertDatabaseCount('issued_documents', 0);
    }

    public function test_it_is_for_the_third_year_and_the_central_office_only(): void
    {
        $e = $this->approvedEnrollment(null, 'REGULAR', null, ['outcome' => 'FAILED']);
        $body = ['document_type' => 'GRADE3_FAIL_FORM', 'student_id' => $e->student_id, 'enrollment_id' => $e->id];
        $this->actingAs($this->userWithRole('hq_documents_unit_head'))->postJson('/api/v1/documents/issue', $body)->assertStatus(422)->assertJson(['gate' => 'LEVEL_MISMATCH']);
        $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e, 'GRADE3_FAIL_FORM'))->assertStatus(422)->assertJson(['gate' => 'SCOPE_FORBIDDEN']);
    }
}
