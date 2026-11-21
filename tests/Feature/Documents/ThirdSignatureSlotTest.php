<?php

namespace Tests\Feature\Documents;

use App\Models\DocumentTemplate;
use App\Models\DocumentType;
use Illuminate\Support\Facades\DB;

/** K-12: the diploma transcript and statement carry a THIRD signature slot, seeded additively; title and name come from the signatories settings. */
class ThirdSignatureSlotTest extends PassFormTestCase
{
    private const CODES = ['DIPLOMA_GENERAL_TRANSCRIPT' => 'diploma_general_transcript', 'DIPLOMA_PASS_STATEMENT' => 'diploma_pass_statement'];

    private function migration(): object
    {
        return require base_path('database/migrations/2026_12_20_000009_add_third_signature_slot.php');
    }

    public function test_the_third_slot_is_seeded_for_the_three_signature_types_only(): void
    {
        foreach (self::CODES as $typeCode => $docCode) {
            $this->assertSame(1, DB::table('official_document_signatories')->where('document_code', $docCode)->where('slot_key', 'third_signatory')->count(), $docCode);
            $this->assertContains('third_signatory', DocumentType::where('code', $typeCode)->first()->requires_signatories);
            $keys = collect(DocumentTemplate::whereHas('type', fn ($q) => $q->where('code', $typeCode))->where('status', 'PUBLISHED')->first()->config['signature_slots'])->pluck('slot_key')->all();
            $this->assertSame($typeCode === 'DIPLOMA_GENERAL_TRANSCRIPT' ? ['minister_signatory', 'approved_by', 'third_signatory'] : ['third_signatory', 'approved_by', 'prepared_by'], $keys);
        }
        $this->assertSame(0, DB::table('official_document_signatories')->where('document_code', 'grade3_transcript')->where('slot_key', 'third_signatory')->count());
    }

    public function test_the_migration_is_idempotent_and_never_overwrites_an_edited_slot(): void
    {
        DB::table('official_document_signatories')->where('document_code', 'diploma_pass_statement')->where('slot_key', 'third_signatory')
            ->update(['custom_title_override' => 'مسمى مخصص', 'custom_name_override' => 'اسم مخصص']);
        DB::table('official_document_signatories')->where('document_code', 'diploma_pass_statement')->where('slot_key', 'approved_by')->update(['custom_title_override' => 'تعديل المخدم']);

        $this->migration()->up();
        $this->migration()->up();

        $row = DB::table('official_document_signatories')->where('document_code', 'diploma_pass_statement')->where('slot_key', 'third_signatory')->get();
        $this->assertCount(1, $row);
        $this->assertSame('مسمى مخصص', $row[0]->custom_title_override);
        $this->assertSame('اسم مخصص', $row[0]->custom_name_override);
        $this->assertSame('تعديل المخدم', DB::table('official_document_signatories')->where('document_code', 'diploma_pass_statement')->where('slot_key', 'approved_by')->value('custom_title_override'));
        $slots = DocumentTemplate::whereHas('type', fn ($q) => $q->where('code', 'DIPLOMA_PASS_STATEMENT'))->where('status', 'PUBLISHED')->first()->config['signature_slots'];
        $this->assertCount(3, $slots);
    }

    public function test_issuing_is_blocked_until_the_third_signatory_is_defined_and_then_prints_all_three(): void
    {
        $this->openModule();
        $e = $this->approvedEnrollment();
        $this->fillSignatories(['diploma_pass_statement']);
        DB::table('official_document_signatories')->where('document_code', 'diploma_pass_statement')->where('slot_key', 'third_signatory')->update(['custom_name_override' => null]);
        $head = $this->userWithRole('hq_documents_unit_head');

        $this->actingAs($head)->postJson('/api/v1/documents/issue', $this->body($e, 'DIPLOMA_PASS_STATEMENT'))->assertStatus(422)->assertJson(['gate' => 'SIGNATORY_MISSING']);

        // the client sets the title and the name from the signatories settings screen
        $this->actingAs($this->userWithRole('super_admin'))->postJson('/api/v1/admin/settings/signatories/save', ['signatories' => [[
            'document_code' => 'diploma_pass_statement', 'slot_key' => 'third_signatory', 'slot_label' => 'الموقّع الثالث',
            'custom_title_override' => 'مدير الإدارة العامة', 'custom_name_override' => 'الاسم الثالث',
        ]]])->assertOk();

        $id = $this->actingAs($head)->postJson('/api/v1/documents/issue', $this->body($e, 'DIPLOMA_PASS_STATEMENT'))->assertStatus(201)->json('data.id');
        $bytes = \Storage::disk('issued_documents')->get(\App\Models\IssuedDocument::withoutGlobalScopes()->findOrFail($id)->file_path);
        $this->assertStringContainsString('الاسم الثالث', $bytes);
        $this->assertStringContainsString('data-signature="third_signatory"', $bytes);
    }
}
