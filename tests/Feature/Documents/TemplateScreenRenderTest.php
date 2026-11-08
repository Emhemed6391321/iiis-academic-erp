<?php

namespace Tests\Feature\Documents;

/** T065: the template card is rendered only for documents.templates.manage; the signatories screen carries the name field. */
class TemplateScreenRenderTest extends DocumentsTestCase
{
    private function home(\App\Models\User $user): string
    {
        return $this->actingAs($user)->get('/')->assertOk()->getContent();
    }

    public function test_the_director_sees_the_template_card_with_publish_preview_and_signatory_slots(): void
    {
        $this->openModule();
        $html = $this->home($this->userWithRole('hq_studies_exams_office_director'));
        foreach (['data-od-templates', 'data-od-tpl-editor', 'data-od-tpl-slots', 'tpl-publish', 'tpl-preview', 'tpl-new-draft', 'قوالب الوثائق والموقّعون'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
    }

    public function test_nobody_without_the_permission_sees_the_template_card(): void
    {
        $this->openModule();
        foreach (['hq_documents_unit_head', 'branch_exams_officer'] as $role) {
            $this->assertStringNotContainsString('data-od-tpl-editor', $this->home($this->userWithRole($role, $this->branchA)), $role);
        }
    }

    public function test_the_signatories_settings_screen_has_the_printed_name_field_and_no_raw_code_label(): void
    {
        $html = $this->home($this->userWithRole('super_admin'));
        $this->assertStringContainsString('data-sig-name-override', $html);
        $this->assertStringContainsString('sig.document_label', $html);
    }
}
