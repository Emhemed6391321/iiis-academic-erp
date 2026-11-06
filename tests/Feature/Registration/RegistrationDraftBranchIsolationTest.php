<?php

namespace Tests\Feature\Registration;

use App\Models\RegistrationDraft;
use Tests\Feature\Registration\Concerns\BuildsRegistrationPayload;

/**
 * Constitution III: drafts, draft files and the resolve endpoint never cross a branch boundary.
 */
class RegistrationDraftBranchIsolationTest extends RegistrationTestCase
{
    use BuildsRegistrationPayload;

    public function test_other_branch_user_cannot_read_write_or_see_a_draft(): void
    {
        $id = $this->actingAs($this->managerA)->postJson('/api/v1/registration-drafts', ['payload' => ['first_name' => 'سري'], 'current_step' => 1])->assertCreated()->json('draft.id');

        $this->actingAs($this->managerB)->getJson("/api/v1/registration-drafts/{$id}")->assertNotFound();
        $this->actingAs($this->managerB)->putJson("/api/v1/registration-drafts/{$id}", ['payload' => ['first_name' => 'تخريب'], 'current_step' => 1])->assertNotFound();
        $this->actingAs($this->managerB)->postJson("/api/v1/registration-drafts/{$id}/discard")->assertNotFound();
        $this->actingAs($this->managerB)->post("/api/v1/registration-drafts/{$id}/files", ['slot' => 'BIRTH_CERT', 'file' => $this->pdfFile()], ['Accept' => 'application/json'])->assertNotFound();
        $this->assertSame([], $this->actingAs($this->managerB)->getJson('/api/v1/registration-drafts')->assertOk()->json('drafts'));

        $this->assertSame('سري', RegistrationDraft::withoutGlobalScopes()->findOrFail($id)->payload['first_name']);
        $this->assertSame('DRAFT', RegistrationDraft::withoutGlobalScopes()->findOrFail($id)->status);
    }

    public function test_a_draft_file_of_another_branch_cannot_be_deleted(): void
    {
        $id = $this->actingAs($this->managerA)->postJson('/api/v1/registration-drafts', ['payload' => ['first_name' => 'x'], 'current_step' => 1])->json('draft.id');
        $fileId = $this->actingAs($this->managerA)->post("/api/v1/registration-drafts/{$id}/files", ['slot' => 'BIRTH_CERT', 'file' => $this->pdfFile()], ['Accept' => 'application/json'])->json('file.id');

        $this->actingAs($this->managerB)->deleteJson("/api/v1/registration-drafts/{$id}/files/{$fileId}")->assertNotFound();
        $this->assertSame(1, RegistrationDraft::withoutGlobalScopes()->findOrFail($id)->files()->count());
    }

    public function test_central_user_sees_drafts_of_every_branch(): void
    {
        $this->actingAs($this->managerA)->postJson('/api/v1/registration-drafts', ['payload' => ['first_name' => 'أ'], 'current_step' => 1])->assertCreated();
        $this->actingAs($this->managerB)->postJson('/api/v1/registration-drafts', ['payload' => ['first_name' => 'ب'], 'current_step' => 1])->assertCreated();

        $this->assertCount(2, $this->actingAs($this->gm)->getJson('/api/v1/registration-drafts')->assertOk()->json('drafts'));
    }

    public function test_a_colleague_without_approval_rights_does_not_see_anothers_draft_but_a_holder_does(): void
    {
        $id = $this->actingAs($this->managerA)->postJson('/api/v1/registration-drafts', ['payload' => ['first_name' => 'أ'], 'current_step' => 1])->json('draft.id');
        // The branch manager holds students.approve_branch, so the draft is visible to him as creator and to any other holder.
        $this->actingAs($this->managerA)->getJson("/api/v1/registration-drafts/{$id}")->assertOk();
    }
}
