<?php

namespace Tests\Feature\Documents;

use App\Models\DocumentTemplate;
use App\Models\DocumentType;
use App\Models\IssuedDocument;
use Illuminate\Support\Facades\DB;

/** Decision 2026-11-21: director-only institute documents, the minister slot on the diploma general transcript. */
class DirectorOnlySignaturesTest extends PassFormTestCase
{
    private function migration(): object
    {
        return require base_path('database/migrations/2027_01_25_000001_director_only_signatures_and_minister_slot.php');
    }

    private function keys(string $typeCode): array
    {
        $t = DocumentTemplate::whereHas('type', fn ($q) => $q->where('code', $typeCode))->where('status', 'PUBLISHED')->first();

        return array_column($t->config['signature_slots'], 'slot_key');
    }

    public function test_the_final_slot_lists_per_document_type(): void
    {
        foreach (['CONDUCT_CERTIFICATE', 'STUDENT_ID_LETTER', 'SEAT_NUMBERS_LIST', 'MARK_SHEET', 'TRANSFER_PASS_FORM'] as $code) {
            $this->assertSame(['approved_by'], $this->keys($code), $code);
            $this->assertSame(['approved_by'], DocumentType::where('code', $code)->first()->requires_signatories, $code);
        }
        $this->assertSame(['minister_signatory', 'approved_by', 'third_signatory'], $this->keys('DIPLOMA_GENERAL_TRANSCRIPT'));
        $this->assertSame(['prepared_by', 'approved_by', 'central_approved_by'], $this->keys('TRANSFER_GENERAL_TRANSCRIPT'));
        $this->assertSame(['prepared_by', 'approved_by', 'third_signatory'], $this->keys('DIPLOMA_PASS_STATEMENT'));
        $this->assertSame(['prepared_by', 'approved_by'], $this->keys('GRADE3_PASS_STATEMENT'));
        $this->assertSame(['prepared_by', 'approved_by'], $this->keys('GRADE3_TRANSCRIPT'));
    }

    public function test_titles_of_the_printed_slots_match_the_decision(): void
    {
        $title = fn (string $doc, string $slot) => DB::table('official_document_signatories')->where('document_code', $doc)->where('slot_key', $slot)->value('custom_title_override');
        $this->assertSame('وزير الأوقاف والشؤون الإسلامية', $title('diploma_general_transcript', 'minister_signatory'));
        $this->assertSame('مدير مكتب الدراسة والامتحانات', $title('diploma_general_transcript', 'approved_by'));
        $this->assertSame('مدير الإدارة العامة للمعاهد الدينية', $title('diploma_general_transcript', 'third_signatory'));
        $this->assertSame('رئيس وحدة الوثائق', $title('grade3_transcript', 'prepared_by'));
        $this->assertSame('مدير مكتب الدراسة والامتحانات', $title('grade3_pass_statement', 'approved_by'));
    }

    public function test_the_migration_is_idempotent_and_keeps_directory_rows(): void
    {
        $before = DB::table('official_document_signatories')->where('document_code', 'seat_numbers_list')->count();
        DB::table('official_document_signatories')->where('document_code', 'diploma_general_transcript')->where('slot_key', 'minister_signatory')
            ->update(['custom_name_override' => 'اسم الوزير']);
        $this->migration()->up();
        $this->migration()->up();
        $this->assertSame(1, DB::table('official_document_signatories')->where('document_code', 'diploma_general_transcript')->where('slot_key', 'minister_signatory')->count());
        $this->assertSame('اسم الوزير', DB::table('official_document_signatories')->where('slot_key', 'minister_signatory')->value('custom_name_override'));
        $this->assertSame($before, DB::table('official_document_signatories')->where('document_code', 'seat_numbers_list')->count());
        $this->assertSame(['approved_by'], $this->keys('CONDUCT_CERTIFICATE'));
        $this->assertSame(['minister_signatory', 'approved_by', 'third_signatory'], $this->keys('DIPLOMA_GENERAL_TRANSCRIPT'));
    }

    public function test_the_transfer_pass_form_issues_with_only_the_director_and_prints_a_stamp_box(): void
    {
        $this->openModule();
        $e = $this->approvedEnrollment();
        DB::table('official_document_signatories')->where('document_code', 'transfer_pass_form')->where('slot_key', 'approved_by')
            ->update(['custom_title_override' => 'مدير المعهد', 'custom_name_override' => 'اسم المدير']);
        DB::table('official_document_signatories')->where('document_code', 'transfer_pass_form')->where('slot_key', 'prepared_by')->update(['custom_name_override' => null]);

        $id = $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e, 'TRANSFER_PASS_FORM'))->assertStatus(201)->json('data.id');
        $bytes = \Storage::disk('issued_documents')->get(IssuedDocument::withoutGlobalScopes()->findOrFail($id)->file_path);
        $this->assertStringContainsString('data-signature="approved_by"', $bytes);
        $this->assertStringNotContainsString('data-signature="prepared_by"', $bytes);
        $this->assertStringContainsString('border: 1px dashed', $bytes);
        $this->assertStringContainsString('مدير المعهد', $bytes);
    }

    public function test_the_mark_sheet_prints_teacher_then_director_with_a_stamp_only_for_the_director(): void
    {
        $html = view('documents.mark_sheet', ['p' => [
            'title' => 'كشف', 'header' => ['gov' => '', 'ministry' => '', 'department' => '', 'institute' => ''],
            'context' => ['subject' => 'م', 'level' => 'م', 'year' => 'م', 'branch' => 'م', 'period' => '', 'component' => '', 'round' => '', 'status' => '', 'teacher' => 'الأستاذ سالم', 'max' => '40'],
            'rows' => [], 'signatories' => [['title' => 'مدير المعهد', 'name' => 'اسم المدير']], 'printed_by' => 'x', 'printed_at' => 'y',
        ]])->render();
        $this->assertStringContainsString('الأستاذ سالم', $html);
        $this->assertLessThan(strpos($html, 'مدير المعهد'), strpos($html, 'data-signature="teacher"'));
        $this->assertSame(1, substr_count($html, 'data-stamp="1"'));
    }
}
