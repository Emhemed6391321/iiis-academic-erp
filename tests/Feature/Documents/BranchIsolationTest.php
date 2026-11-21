<?php

namespace Tests\Feature\Documents;

use App\Models\IssuedDocument;

/** T033: own branch passes, another branch is refused, a missing permission is 403, a closed module is 423. Later stories append show/file. */
class BranchIsolationTest extends PassFormTestCase
{
    public function test_types_lists_only_what_the_users_scope_allows(): void
    {
        $this->openModule();
        $branch = $this->actingAs($this->issuer())->getJson('/api/v1/documents/types')->assertOk()->json('data');
        $codes = array_column($branch, 'code');
        $this->assertContains('TRANSFER_PASS_FORM', $codes);
        $this->assertNotContains('DIPLOMA_PASS_FORM', $codes);
        $central = array_column($this->actingAs($this->userWithRole('hq_documents_unit_head'))->getJson('/api/v1/documents/types')->json('data'), 'code');
        $this->assertContains('DIPLOMA_PASS_FORM', $central);
    }

    public function test_issue_own_branch_other_branch_no_permission_and_closed(): void
    {
        $e = $this->approvedEnrollment();
        $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(423);

        $this->openModule();
        $this->actingAs($this->issuer($this->branchB))->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(422)->assertJsonValidationErrors('student_id');
        $this->actingAs($this->userWithRole('hq_it_office'))->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(403);
        $this->actingAs($this->userWithRole('hq_it_office'))->getJson('/api/v1/documents/types')->assertStatus(403);
        $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(201);
        $this->assertSame(1, IssuedDocument::withoutGlobalScopes()->count());
    }

    public function test_preflight_of_another_branch_student_is_refused(): void
    {
        $this->openModule();
        $e = $this->approvedEnrollment();
        $this->actingAs($this->issuer($this->branchB))->postJson('/api/v1/documents/preflight', $this->body($e))
            ->assertStatus(422)->assertJsonValidationErrors('student_id');
    }

    public function test_foreign_branch_student_looks_like_a_missing_student(): void
    {
        $this->openModule();
        $e = $this->approvedEnrollment();
        $user = $this->issuer($this->branchB);
        foreach (['issue', 'preflight'] as $action) {
            $foreign = $this->actingAs($user)->postJson("/api/v1/documents/{$action}", $this->body($e));
            $missing = $this->actingAs($user)->postJson("/api/v1/documents/{$action}", array_replace($this->body($e), ['student_id' => 999999]));
            $this->assertSame($missing->getStatusCode(), $foreign->getStatusCode());
            $this->assertSame($missing->json(), $foreign->json());
        }
    }

    public function test_central_types_own_scope_branch_user_refused_no_permission_403_closed_423(): void
    {
        $e = $this->approvedEnrollment();
        $this->fillSignatories(['grade3_pass_statement']);
        $body = $this->body($e, 'GRADE3_PASS_STATEMENT');
        $head = $this->userWithRole('hq_documents_unit_head');

        $this->actingAs($head)->postJson('/api/v1/documents/issue', $body)->assertStatus(423);
        $this->openModule();
        $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $body)->assertStatus(422)->assertJson(['gate' => 'SCOPE_FORBIDDEN']);
        $this->actingAs($this->userWithRole('hq_it_office'))->postJson('/api/v1/documents/issue', $body)->assertStatus(403);
        $id = $this->actingAs($head)->postJson('/api/v1/documents/issue', $body)->assertStatus(201)->json('data.id');

        // N-3: the head reprints the central document; a branch officer neither sees it as a branch document nor may reprint it
        $this->actingAs($head)->get("/api/v1/documents/{$id}/file")->assertOk();
        $this->actingAs($this->issuer())->get("/api/v1/documents/{$id}/file")->assertStatus(403);
        $this->actingAs($this->issuer($this->branchB))->get("/api/v1/documents/{$id}/file")->assertStatus(404);
    }

    public function test_file_download_own_branch_other_branch_no_permission_and_closed(): void
    {
        $this->openModule();
        $e = $this->approvedEnrollment();
        $id = $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(201)->json('data.id');

        $this->actingAs($this->issuer())->get("/api/v1/documents/{$id}/file")->assertOk();
        $this->actingAs($this->issuer($this->branchB))->get("/api/v1/documents/{$id}/file")->assertStatus(404);
        $this->actingAs($this->userWithRole('hq_it_office'))->get("/api/v1/documents/{$id}/file")->assertStatus(403);
        \App\Support\Modules\FeatureSwitch::set('official_documents', false);
        $this->actingAs($this->issuer())->get("/api/v1/documents/{$id}/file")->assertStatus(423);
    }
}
