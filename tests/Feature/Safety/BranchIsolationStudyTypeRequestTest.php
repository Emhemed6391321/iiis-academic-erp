<?php

namespace Tests\Feature\Safety;

use App\Models\StudyTypeChangeRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Safety\Concerns\BuildsBranchIsolationFixtures;
use Tests\TestCase;

class BranchIsolationStudyTypeRequestTest extends TestCase
{
    use RefreshDatabase, BuildsBranchIsolationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBranchFixtures();
    }

    public function test_scope_filters_through_the_student_branch(): void
    {
        $own = $this->makeSystemRequest($this->studentA);
        $foreign = $this->makeSystemRequest($this->studentB);

        $this->assertSame([$own->id], $this->asUser($this->managerA, fn () => StudyTypeChangeRequest::pluck('id')->all()));
        $this->assertNull($this->asUser($this->managerA, fn () => StudyTypeChangeRequest::find($foreign->id)));
        $this->assertSame(2, $this->asUser($this->central, fn () => StudyTypeChangeRequest::count()));
        $this->assertSame(2, StudyTypeChangeRequest::count());
    }

    public function test_action_endpoint_404_for_foreign_row(): void
    {
        $foreign = $this->makeSystemRequest($this->studentB);
        $this->grant($this->managerA, 'students.approve_hq');
        $this->actingAs($this->managerA)->postJson("/api/v1/student-workflow/system-request/{$foreign->id}/action", ['action' => 'APPROVE'])->assertStatus(404);
        $this->assertSame('PENDING', StudyTypeChangeRequest::withoutGlobalScopes()->find($foreign->id)->final_status);
    }

    public function test_workflow_list_filtered_and_central_sees_all(): void
    {
        $own = $this->makeSystemRequest($this->studentA);
        $foreign = $this->makeSystemRequest($this->studentB);
        $ids = fn ($u) => collect($this->actingAs($u)->getJson('/api/v1/student-workflow/requests?track=system&scope=pending')->assertOk()->json('data.items') ?? [])->pluck('id')->all();
        $this->assertSame([$own->id], $ids($this->managerA));
        $this->assertEqualsCanonicalizing([$own->id, $foreign->id], $ids($this->central));
    }
}
