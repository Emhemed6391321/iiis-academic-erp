<?php

namespace Tests\Feature\Documents;

use App\Models\DocumentTemplate;
use App\Models\IssuedDocument;
use App\Services\Documents\TemplateConfigValidator;
use Illuminate\Support\Facades\DB;

/** T062 (US6): template config is schema-checked, versioned, frozen once published, and previewed without consuming anything. */
class TemplateConfigTest extends ArchiveTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->fillSignatories(['transfer_pass_form', 'diploma_pass_form']);
        $this->openModule();
    }

    private function base(string $code = 'TRANSFER_PASS_FORM'): array
    {
        return $this->docType($code)->publishedTemplate(null)->config;
    }

    private function manager()
    {
        return $this->dir();
    }

    public function test_the_validator_accepts_the_seeded_defaults_of_every_type(): void
    {
        $validator = app(TemplateConfigValidator::class);
        foreach (DB::table('document_templates')->get() as $row) {
            $this->assertSame([], $validator->errors(json_decode($row->config, true)), 'template ' . $row->id);
        }
    }

    public function test_unknown_keys_html_and_foreign_variables_are_rejected(): void
    {
        $v = app(TemplateConfigValidator::class);
        $cfg = $this->base();
        $this->assertNotSame([], $v->errors($cfg + ['script' => 'x']));
        $this->assertNotSame([], $v->errors(array_replace_recursive($cfg, ['header' => ['gov_line' => '<b>x</b>']])));
        $this->assertNotSame([], $v->errors(array_replace($cfg, ['title' => 'عنوان {student_name}'])));
        $this->assertSame([], $v->errors(array_replace($cfg, ['title' => 'عنوان {level} {year_hijri} {year_gregorian} {branch_name} {enrollment_type}'])));
        $bad = array_replace_recursive($cfg, ['header' => ['institute_line_template' => 'معهد {level}']]);
        $this->assertNotSame([], $v->errors($bad));
        $this->assertNotSame([], $v->errors(array_replace($cfg, ['footer_text' => 'نص {branch_name}'])));
        $this->assertNotSame([], $v->errors(array_replace($cfg, ['unit_word' => 'قطاع'])));
        $this->assertNotSame([], $v->errors(array_replace($cfg, ['visible_columns' => ['no', 'secret']])));
        $this->assertNotSame([], $v->errors(array_replace($cfg, ['signature_slots' => []])));
        $this->assertNotSame([], $v->errors(array_replace($cfg, ['border_color' => 'red'])));
    }

    public function test_a_signature_slot_must_exist_in_the_signatory_directory_of_the_type(): void
    {
        $r = $this->actingAs($this->manager())->postJson('/api/v1/documents/templates', [
            'document_type' => 'TRANSFER_PASS_FORM',
            'config' => array_replace($this->base(), ['signature_slots' => [['slot_key' => 'no_such_slot', 'required' => true]]]),
        ]);
        $r->assertStatus(422)->assertJsonValidationErrors('config');
    }

    public function test_creating_a_draft_makes_a_new_version_copied_from_the_published_one(): void
    {
        $r = $this->actingAs($this->manager())->postJson('/api/v1/documents/templates', ['document_type' => 'TRANSFER_PASS_FORM'])->assertStatus(201);
        $this->assertSame('DRAFT', $r->json('data.status'));
        $this->assertSame(2, $r->json('data.version'));
        $this->assertEquals($this->base(), $r->json('data.config'));

        $r2 = $this->actingAs($this->manager())->postJson('/api/v1/documents/templates', ['document_type' => 'TRANSFER_PASS_FORM', 'academic_year_id' => $this->currentYear()->id])->assertStatus(201);
        $this->assertSame(1, $r2->json('data.version'), 'a year template starts its own version line');
    }

    public function test_publish_retires_the_previous_one_with_an_audit_entry_and_the_old_snapshots_keep_their_config(): void
    {
        $doc = $this->issueBranchDoc();
        $oldConfig = $doc->snapshot->template_config;

        $cfg = array_replace_recursive($this->base(), ['header' => ['ministry_line' => 'وزارة الأوقاف - تعديل']]);
        $id = $this->actingAs($this->manager())->postJson('/api/v1/documents/templates', ['document_type' => 'TRANSFER_PASS_FORM', 'config' => $cfg])->json('data.id');
        $this->actingAs($this->manager())->postJson("/api/v1/documents/templates/{$id}/publish")->assertOk()->assertJsonPath('data.status', 'PUBLISHED');

        $this->assertSame('RETIRED', DocumentTemplate::where('document_type_id', $this->docType('TRANSFER_PASS_FORM')->id)->where('version', 1)->value('status'));
        $this->assertSame(1, DocumentTemplate::where('document_type_id', $this->docType('TRANSFER_PASS_FORM')->id)->whereNull('academic_year_id')->where('status', 'PUBLISHED')->count());
        // one entry for the draft, one for the publication
        $this->assertSame(2, DB::table('system_audit_trails')->where('event_type', 'DOCUMENT_TEMPLATE_CHANGED')->where('entity_id', (string) $id)->count());
        $this->assertEquals($oldConfig, IssuedDocument::withoutGlobalScopes()->find($doc->id)->snapshot->fresh()->template_config);

        // a new document uses the new header, the archived one is untouched
        $new = $this->issueBranchDoc();
        $this->assertSame('وزارة الأوقاف - تعديل', json_decode($new->snapshot->payload, true)['header']['ministry']);
        $this->assertNotSame('وزارة الأوقاف - تعديل', json_decode($doc->snapshot->payload, true)['header']['ministry']);
    }

    public function test_only_a_draft_can_be_published_and_a_published_template_is_frozen(): void
    {
        $published = $this->docType('TRANSFER_PASS_FORM')->publishedTemplate(null);
        $this->actingAs($this->manager())->postJson("/api/v1/documents/templates/{$published->id}/publish")->assertStatus(409);

        $this->expectException(\LogicException::class);
        $published->config = array_replace($published->config, ['title' => 'تغيير']);
        $published->save();
    }

    public function test_a_retired_template_cannot_come_back(): void
    {
        $published = $this->docType('TRANSFER_PASS_FORM')->publishedTemplate(null);
        $published->forceFill(['status' => 'RETIRED'])->save();
        $this->expectException(\LogicException::class);
        $published->forceFill(['status' => 'PUBLISHED'])->save();
    }

    public function test_year_template_then_type_default_then_block(): void
    {
        $type = $this->docType('TRANSFER_PASS_FORM');
        $yearId = $this->currentYear()->id;
        $this->assertSame(1, $type->publishedTemplate($yearId)->version);
        $this->assertNull($type->publishedTemplate($yearId)->academic_year_id);

        $yearTemplate = DocumentTemplate::create(['document_type_id' => $type->id, 'academic_year_id' => $yearId, 'version' => 1, 'status' => 'PUBLISHED', 'config' => $this->base()]);
        $this->assertSame($yearTemplate->id, $type->publishedTemplate($yearId)->id);

        DocumentTemplate::query()->update(['status' => 'RETIRED']);
        $e = $this->approvedEnrollment();
        $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(422)->assertJson(['gate' => 'NO_TEMPLATE']);
    }

    public function test_the_unit_word_is_printed_as_the_section_label(): void
    {
        $cfg = array_replace($this->base(), ['unit_word' => 'وحدة']);
        $id = $this->actingAs($this->manager())->postJson('/api/v1/documents/templates', ['document_type' => 'TRANSFER_PASS_FORM', 'config' => $cfg])->json('data.id');
        $this->actingAs($this->manager())->postJson("/api/v1/documents/templates/{$id}/publish")->assertOk();
        $html = $this->archivedBytes($this->issueBranchDoc());
        $this->assertStringContainsString('<th>وحدة</th>', $html);

        $cfg = array_replace($this->base(), ['unit_word' => 'قسم']);
        $id = $this->actingAs($this->manager())->postJson('/api/v1/documents/templates', ['document_type' => 'TRANSFER_PASS_FORM', 'config' => $cfg])->json('data.id');
        $this->actingAs($this->manager())->postJson("/api/v1/documents/templates/{$id}/publish")->assertOk();
        $this->assertStringContainsString('<th>قسم</th>', $this->archivedBytes($this->issueBranchDoc()));
    }

    public function test_preview_is_watermarked_and_consumes_no_serial_and_creates_no_archive_row(): void
    {
        $id = $this->actingAs($this->manager())->postJson('/api/v1/documents/templates', ['document_type' => 'TRANSFER_PASS_FORM'])->json('data.id');
        $before = [DB::table('issued_documents')->count(), DB::table('issued_document_snapshots')->count(), DB::table('issued_document_events')->count()];

        $r = $this->actingAs($this->manager())->post("/api/v1/documents/templates/{$id}/preview")->assertOk();
        $body = $r->streamedContent();
        $this->assertStringContainsString('معاينة', $body);
        $this->assertStringContainsString('data-preview="1"', $body);
        $this->assertStringNotContainsString('TPF-', $body);

        $this->assertSame($before, [DB::table('issued_documents')->count(), DB::table('issued_document_snapshots')->count(), DB::table('issued_document_events')->count()]);
        $this->assertStringEndsWith('-00001', $this->issueBranchDoc()->serial_label, 'the preview consumed no serial number');
    }

    public function test_a_retired_or_draft_preview_does_not_touch_the_published_template(): void
    {
        $published = $this->docType('TRANSFER_PASS_FORM')->publishedTemplate(null);
        $cfg = array_replace($this->base(), ['title' => 'عنوان تجريبي {level}']);
        $id = $this->actingAs($this->manager())->postJson('/api/v1/documents/templates', ['document_type' => 'TRANSFER_PASS_FORM', 'config' => $cfg])->json('data.id');
        $body = $this->actingAs($this->manager())->post("/api/v1/documents/templates/{$id}/preview")->streamedContent();
        $this->assertStringContainsString('عنوان تجريبي', $body);
        $this->assertSame($published->config, $published->fresh()->config);
    }

    public function test_listing_shows_versions_with_their_status_and_use_count(): void
    {
        $this->issueBranchDoc();
        $rows = $this->actingAs($this->manager())->getJson('/api/v1/documents/templates?type=TRANSFER_PASS_FORM')->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame('PUBLISHED', $rows[0]['status']);
        $this->assertSame(1, $rows[0]['used_count']);
        $this->assertSame('استمارة نجاح سنوات النقل', $rows[0]['document_type_name']);
    }
}
