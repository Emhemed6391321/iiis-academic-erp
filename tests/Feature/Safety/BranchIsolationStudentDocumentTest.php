<?php

namespace Tests\Feature\Safety;

use App\Models\StudentDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Safety\Concerns\BuildsBranchIsolationFixtures;
use Tests\TestCase;

class BranchIsolationStudentDocumentTest extends TestCase
{
    use RefreshDatabase, BuildsBranchIsolationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBranchFixtures();
    }

    public function test_scope_filters_documents_by_student_branch(): void
    {
        $own = $this->makeDocument($this->studentA);
        $foreign = $this->makeDocument($this->studentB);

        $this->assertSame([$own->id], $this->asUser($this->managerA, fn () => StudentDocument::pluck('id')->all()));
        $this->assertNull($this->asUser($this->managerA, fn () => StudentDocument::find($foreign->id)));
        $this->assertSame(2, $this->asUser($this->central, fn () => StudentDocument::count()));
        $this->assertSame(2, StudentDocument::count());
    }

    public function test_delete_foreign_document_is_404_and_row_survives(): void
    {
        $foreign = $this->makeDocument($this->studentB);
        $this->actingAs($this->managerA)->deleteJson("/api/v1/students/{$this->studentA->id}/file/documents/{$foreign->id}")->assertStatus(404);
        $this->actingAs($this->managerA)->deleteJson("/api/v1/students/{$this->studentB->id}/file/documents/{$foreign->id}")->assertStatus(404);
        $this->assertNotNull(StudentDocument::withoutGlobalScopes()->find($foreign->id));
    }

    public function test_own_document_delete_still_works_and_central_can_delete_any(): void
    {
        $own = $this->makeDocument($this->studentA);
        $this->actingAs($this->managerA)->deleteJson("/api/v1/students/{$this->studentA->id}/file/documents/{$own->id}")->assertOk();
        $foreign = $this->makeDocument($this->studentB);
        $this->actingAs($this->central)->deleteJson("/api/v1/students/{$this->studentB->id}/file/documents/{$foreign->id}")->assertOk();
    }

    public function test_student_show_embeds_own_documents_only(): void
    {
        $this->makeDocument($this->studentA);
        $res = $this->actingAs($this->managerA)->getJson("/api/v1/students/{$this->studentA->id}");
        $res->assertOk();
        $this->assertStringContainsString('x' . $this->studentA->id, json_encode($res->json()));
        $this->actingAs($this->managerA)->getJson("/api/v1/students/{$this->studentB->id}")->assertStatus(404);
    }
}
