<?php

namespace Tests\Feature\Documents;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;

class TemplatesCentralOnlyTest extends DocumentsTestCase
{
    public function test_branch_user_with_the_permission_cannot_write_templates(): void
    {
        $this->openModule();
        $role = Role::create(['name' => 'probe_branch', 'display_name' => 'probe', 'scope_type' => 'BRANCH_SCOPE', 'description' => 'probe']);
        $role->permissions()->sync(Permission::where('code', 'documents.templates.manage')->pluck('id')->all());
        $user = User::factory()->create(['role_id' => $role->id, 'branch_id' => $this->branchA->id, 'must_change_password' => false]);

        $this->actingAs($user)->getJson('/api/v1/documents/templates')->assertOk();
        $this->postJson('/api/v1/documents/templates', ['document_type' => 'TRANSFER_PASS_FORM'])->assertStatus(403);
        $this->postJson('/api/v1/documents/templates/1/publish')->assertStatus(403);
    }
}
