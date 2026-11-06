<?php

namespace Tests\Feature\Safety;

use App\Models\EnrollmentStatusRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Safety\Concerns\BuildsBranchIsolationFixtures;
use Tests\TestCase;

class BranchIsolationStatusRequestTest extends TestCase
{
    use RefreshDatabase, BuildsBranchIsolationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBranchFixtures();
    }

    public function test_scope_filters_through_the_student_branch(): void
    {
        $own = $this->makeStatusRequest($this->studentA);
        $foreign = $this->makeStatusRequest($this->studentB);

        $this->assertSame([$own->id], $this->asUser($this->managerA, fn () => EnrollmentStatusRequest::pluck('id')->all()));
        $this->assertNull($this->asUser($this->managerA, fn () => EnrollmentStatusRequest::find($foreign->id)));
        $this->assertSame(2, $this->asUser($this->central, fn () => EnrollmentStatusRequest::count()));
        $this->assertSame(2, $this->asUser($this->hqUser, fn () => EnrollmentStatusRequest::count()));
        $this->assertSame(2, EnrollmentStatusRequest::count());
    }

    public function test_action_endpoint_404_for_foreign_row(): void
    {
        $foreign = $this->makeStatusRequest($this->studentB);
        $this->grant($this->managerA, 'students.approve_hq');
        $this->actingAs($this->managerA)->postJson("/api/v1/student-workflow/status-request/{$foreign->id}/action", ['action' => 'APPROVE'])->assertStatus(404);
        $this->assertSame('PENDING', EnrollmentStatusRequest::withoutGlobalScopes()->find($foreign->id)->final_status);
    }

    public function test_workflow_list_filtered_and_central_sees_all(): void
    {
        $own = $this->makeStatusRequest($this->studentA);
        $foreign = $this->makeStatusRequest($this->studentB);
        $ids = fn ($u) => collect($this->actingAs($u)->getJson('/api/v1/student-workflow/requests?track=status&scope=pending')->assertOk()->json('data.items') ?? [])->pluck('id')->all();

        $this->assertSame([$own->id], $ids($this->managerA));
        $this->assertEqualsCanonicalizing([$own->id, $foreign->id], $ids($this->central));
        $this->assertEqualsCanonicalizing([$own->id, $foreign->id], $ids($this->hqUser));
    }

    public function test_student_file_status_requests_endpoint(): void
    {
        $own = $this->makeStatusRequest($this->studentA);
        $this->makeStatusRequest($this->studentB);
        $this->actingAs($this->managerA)->getJson("/api/v1/students/{$this->studentB->id}/file/status-requests")->assertStatus(404);
        $rows = $this->actingAs($this->managerA)->getJson("/api/v1/students/{$this->studentA->id}/file/status-requests")->assertOk()->json('requests');
        $this->assertSame([$own->id], collect($rows)->pluck('id')->all());
    }
}
