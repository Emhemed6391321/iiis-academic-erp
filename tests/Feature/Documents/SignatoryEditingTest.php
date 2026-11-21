<?php

namespace Tests\Feature\Documents;

use App\Models\IssuedDocument;
use App\Models\OfficialDocumentSignatory;
use Illuminate\Support\Facades\DB;

/** T065 / V-3: the client edits signature-slot titles AND names (custom_name_override) from the settings screen; old archives keep theirs. */
class SignatoryEditingTest extends ArchiveTestCase
{
    private function rows(string $code): array
    {
        return OfficialDocumentSignatory::query()->where('document_code', $code)->orderBy('id')->get()->map(fn ($r) => [
            'document_code' => $r->document_code, 'slot_key' => $r->slot_key, 'slot_label' => $r->slot_label, 'job_position_id' => $r->job_position_id,
            'user_id' => $r->user_id, 'custom_title_override' => $r->custom_title_override, 'custom_name_override' => $r->custom_name_override,
            'is_active' => true, 'show_name' => true, 'show_title' => true,
        ])->all();
    }

    private function admin()
    {
        return $this->userWithRole('super_admin');
    }

    public function test_the_settings_screen_saves_and_returns_the_name_override_and_a_readable_document_label(): void
    {
        $rows = $this->rows('diploma_pass_form');
        $rows[0]['custom_name_override'] = 'الشيخ فلان الفلاني';
        $rows[0]['custom_title_override'] = 'رئيس وحدة الوثائق';
        $this->actingAs($this->admin())->postJson('/api/v1/admin/settings/signatories/save', ['signatories' => $rows])->assertOk();

        $this->assertSame('الشيخ فلان الفلاني', OfficialDocumentSignatory::where('document_code', 'diploma_pass_form')->where('slot_key', $rows[0]['slot_key'])->value('custom_name_override'));

        $list = collect($this->actingAs($this->admin())->getJson('/api/v1/admin/settings/all')->assertOk()->json('signatories'))->where('document_code', 'diploma_pass_form')->where('slot_key', $rows[0]['slot_key']);
        $this->assertSame('الشيخ فلان الفلاني', $list->first()['custom_name_override']);
        $this->assertSame('استمارة نجاح الدبلوم', $list->first()['document_label']);
    }

    public function test_every_seeded_document_code_has_an_arabic_label(): void
    {
        foreach (DB::table('official_document_signatories')->distinct()->pluck('document_code') as $code) {
            $label = (new OfficialDocumentSignatory(['document_code' => $code]))->document_label;
            $this->assertNotSame($code, $label, "no label for {$code}");
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $label);
        }
    }

    public function test_a_save_that_omits_the_name_override_keeps_it_and_a_blank_clears_it(): void
    {
        $rows = $this->rows('seat_numbers_list');
        $rows[0]['custom_name_override'] = 'اسم محفوظ';
        $this->actingAs($this->admin())->postJson('/api/v1/admin/settings/signatories/save', ['signatories' => $rows])->assertOk();

        $without = $rows;
        unset($without[0]['custom_name_override']);
        $this->actingAs($this->admin())->postJson('/api/v1/admin/settings/signatories/save', ['signatories' => $without])->assertOk();
        $this->assertSame('اسم محفوظ', OfficialDocumentSignatory::where('document_code', 'seat_numbers_list')->where('slot_key', $rows[0]['slot_key'])->value('custom_name_override'));

        $rows[0]['custom_name_override'] = '';
        $this->actingAs($this->admin())->postJson('/api/v1/admin/settings/signatories/save', ['signatories' => $rows])->assertOk();
        $this->assertNull(OfficialDocumentSignatory::where('document_code', 'seat_numbers_list')->where('slot_key', $rows[0]['slot_key'])->value('custom_name_override'));
    }

    public function test_a_changed_name_prints_on_new_documents_and_the_old_archive_keeps_the_old_one(): void
    {
        $this->fillSignatories(['transfer_pass_form']);
        $old = $this->issueBranchDoc();

        $rows = $this->rows('transfer_pass_form');
        foreach ($rows as $i => $r) {
            if ($r['slot_key'] === 'approved_by') {
                $rows[$i]['custom_name_override'] = 'الاسم الجديد';
            }
        }
        $this->actingAs($this->admin())->postJson('/api/v1/admin/settings/signatories/save', ['signatories' => $rows])->assertOk();

        $new = $this->issueBranchDoc();
        $this->assertStringContainsString('الاسم الجديد', $this->archivedBytes($new));
        $this->assertStringNotContainsString('الاسم الجديد', $this->archivedBytes(IssuedDocument::withoutGlobalScopes()->find($old->id)));
        $this->assertSame('اسم approved_by', json_decode($old->snapshot->payload, true)['signatories'][0]['name']);
    }

    public function test_a_blank_required_name_blocks_issuing_until_the_client_enters_it(): void
    {
        $this->openModule();
        $e = $this->approvedEnrollment();
        // fresh install: the slots exist with titles but no names
        DB::table('official_document_signatories')->where('document_code', 'transfer_pass_form')->update(['custom_name_override' => null]);
        $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e, 'TRANSFER_PASS_FORM'))->assertStatus(422)->assertJson(['gate' => 'SIGNATORY_MISSING']);
        $this->assertSame(0, DB::table('issued_documents')->count());
    }

    public function test_the_header_texts_are_editable_from_the_template_screen_only_through_a_new_version(): void
    {
        // the header lines of the template are the V-3 «header texts»: edited as a draft config, never in place
        $this->openModule();
        $cfg = $this->docType('TRANSFER_PASS_FORM')->publishedTemplate(null)->config;
        $cfg['header']['department_line'] = 'إدارة جديدة';
        $r = $this->actingAs($this->dir())->postJson('/api/v1/documents/templates', ['document_type' => 'TRANSFER_PASS_FORM', 'config' => $cfg])->assertStatus(201);
        $this->assertSame('إدارة جديدة', $r->json('data.config.header.department_line'));
        $this->assertNotSame('إدارة جديدة', $this->docType('TRANSFER_PASS_FORM')->publishedTemplate(null)->config['header']['department_line']);
    }
}
