<?php

namespace Tests\Feature\Documents;

use App\Models\DocumentTemplate;

/** T063 (US6): every template endpoint needs documents.templates.manage; the module switch applies; templates are central reference data. */
class TemplatePermissionTest extends ArchiveTestCase
{
    private function draftId(): int
    {
        return $this->actingAs($this->dir())->postJson('/api/v1/documents/templates', ['document_type' => 'TRANSFER_PASS_FORM'])->assertStatus(201)->json('data.id');
    }

    /** @return array<string, array{0:string,1:string}> */
    private function endpoints(int $id): array
    {
        return [
            'list' => ['GET', '/api/v1/documents/templates'],
            'create' => ['POST', '/api/v1/documents/templates'],
            'publish' => ['POST', "/api/v1/documents/templates/{$id}/publish"],
            'preview' => ['POST', "/api/v1/documents/templates/{$id}/preview"],
        ];
    }

    public function test_the_director_holds_the_permission_and_the_others_do_not(): void
    {
        $this->openModule();
        $id = $this->draftId();
        $branchManager = $this->userWithRole('branch_manager', $this->branchA);
        foreach ($this->endpoints($id) as $name => [$method, $url]) {
            foreach ([$this->issuer(), $branchManager, $this->docHead(), $this->userWithRole('hq_it_office')] as $user) {
                $this->actingAs($user)->call($method, $url, $name === 'create' ? ['document_type' => 'TRANSFER_PASS_FORM'] : [])->assertStatus(403);
            }
        }
        $this->assertSame(DocumentTemplate::STATUS_DRAFT, DocumentTemplate::find($id)->status);
    }

    public function test_every_template_endpoint_is_closed_with_423_while_the_module_is_closed(): void
    {
        $this->openModule();
        $id = $this->draftId();
        \App\Support\Modules\FeatureSwitch::set('official_documents', false);
        foreach ($this->endpoints($id) as [$method, $url]) {
            $this->actingAs($this->dir())->call($method, $url)->assertStatus(423);
        }
    }

    public function test_super_admin_may_manage_templates(): void
    {
        $this->openModule();
        $this->actingAs($this->userWithRole('super_admin'))->getJson('/api/v1/documents/templates')->assertOk();
    }

    public function test_there_is_no_update_or_delete_route_for_templates_or_documents(): void
    {
        $this->openModule();
        $id = $this->draftId();
        foreach (['PUT', 'PATCH', 'DELETE'] as $method) {
            foreach (['/api/v1/documents/templates', "/api/v1/documents/templates/{$id}/publish", "/api/v1/documents/templates/{$id}/preview", '/api/v1/documents/1'] as $url) {
                $this->actingAs($this->dir())->call($method, $url)->assertStatus(405);
            }
        }
    }
}
