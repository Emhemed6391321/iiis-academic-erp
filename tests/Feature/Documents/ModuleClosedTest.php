<?php

namespace Tests\Feature\Documents;

use Illuminate\Support\Facades\Route;

/** T008: the documents API answers 423 MODULE_CLOSED until a super_admin opens `official_documents`; public verification never closes. */
class ModuleClosedTest extends DocumentsTestCase
{
    /** @return array<int, array{0:string,1:string}> */
    private function routes(): array
    {
        return [
            ['GET', '/api/v1/documents/types'],
            ['POST', '/api/v1/documents/preflight'],
            ['POST', '/api/v1/documents/issue'],
            ['POST', '/api/v1/documents/batch'],
            ['GET', '/api/v1/documents/batch/1'],
            ['GET', '/api/v1/documents'],
            ['GET', '/api/v1/documents/stale'],
            ['GET', '/api/v1/documents/1'],
            ['GET', '/api/v1/documents/1/file'],
            ['POST', '/api/v1/documents/1/reissue'],
            ['POST', '/api/v1/documents/1/revoke'],
            ['POST', '/api/v1/documents/1/approve-central'],
        ];
    }

    public function test_every_documents_route_is_closed_by_default_for_everyone_but_the_general_manager(): void
    {
        $admin = $this->userWithRole('branch_manager', $this->branchA);
        foreach ($this->routes() as [$method, $uri]) {
            $this->actingAs($admin)->json($method, $uri)
                ->assertStatus(423)->assertJson(['success' => false, 'code' => 'MODULE_CLOSED', 'feature' => 'official_documents']);
        }
        // 2.18.5: the general manager sees a closed module to prepare it
        $this->assertNotSame(423, $this->actingAs($this->superAdmin())->getJson('/api/v1/documents/types')->getStatusCode());
    }

    public function test_opening_the_key_makes_the_routes_reachable(): void
    {
        $this->openModule();
        $admin = $this->superAdmin();
        foreach ($this->routes() as [$method, $uri]) {
            $this->assertNotSame(423, $this->actingAs($admin)->json($method, $uri)->getStatusCode(), "{$method} {$uri}");
        }
        $this->actingAs($admin)->getJson('/api/v1/documents/types')->assertOk()->assertJsonPath('success', true);
    }

    public function test_an_open_module_still_enforces_the_permission_of_each_route(): void
    {
        $this->openModule();
        $this->actingAs($this->userWithRole('branch_registrar', $this->branchA))->getJson('/api/v1/documents/types')->assertForbidden();
        $this->actingAs($this->userWithRole('branch_registrar', $this->branchA))->getJson('/api/v1/documents/stale')->assertForbidden();
        $this->actingAs($this->userWithRole('branch_manager', $this->branchA))->getJson('/api/v1/documents/stale')->assertOk();
        $this->actingAs($this->userWithRole('branch_manager', $this->branchA))->getJson('/api/v1/documents/types')->assertOk();
    }

    public function test_the_public_verification_stays_reachable_while_the_module_is_closed(): void
    {
        $uuid = '3f2c1c9a-6d5e-4b5f-9a43-0d1d2f3a4b5c';
        $this->assertNotSame(423, $this->get("/verify/{$uuid}")->getStatusCode());
        $this->assertNotSame(423, $this->getJson("/api/v1/verify/{$uuid}")->getStatusCode());
    }

    public function test_no_put_patch_or_delete_route_exists_under_documents(): void
    {
        $methods = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => str_starts_with($r->uri(), 'api/v1/documents'))
            ->flatMap(fn ($r) => $r->methods())->unique()->values()->all();

        $this->assertNotEmpty($methods);
        $this->assertSame([], array_values(array_intersect($methods, ['PUT', 'PATCH', 'DELETE'])));
    }
}
