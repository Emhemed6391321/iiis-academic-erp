<?php

namespace Tests\Feature\Registration;

use App\Models\AdministrativeRequest;
use App\Models\Student;
use Tests\Feature\Registration\Concerns\SubmitsExceptionalRegistrations;

/**
 * Constitution III / US3.9: an exceptional registration and everything attached to it belongs to its branch.
 */
class ExceptionalRegistrationBranchIsolationTest extends RegistrationTestCase
{
    use SubmitsExceptionalRegistrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setRegistrationWindow('open');
    }

    private function submitted(): array
    {
        $res = $this->postExceptional($this->exceptionalPayload())->assertCreated();

        return [(int) $res->json('student.id'), (int) $res->json('request.id')];
    }

    public function test_the_request_detail_is_visible_to_its_branch_and_central_only(): void
    {
        [, $requestId] = $this->submitted();

        $this->actingAs($this->managerB)->getJson("/api/v1/admin-requests/{$requestId}")->assertNotFound();
        $this->actingAs($this->managerA)->getJson("/api/v1/admin-requests/{$requestId}")->assertOk()->assertJsonPath('request.id', $requestId);
        $this->actingAs($this->gm)->getJson("/api/v1/admin-requests/{$requestId}")->assertOk()
            ->assertJsonPath('files.0.slot', 'GUARDIAN_REQUEST');
    }

    public function test_the_guardian_request_file_of_another_branch_cannot_be_downloaded(): void
    {
        [, $requestId] = $this->submitted();
        $url = $this->actingAs($this->managerA)->getJson("/api/v1/admin-requests/{$requestId}")->assertOk()->json('files.0.url');
        $this->assertNotEmpty($url);

        $this->actingAs($this->managerA)->get($url)->assertOk();
        $this->actingAs($this->managerB)->get($url)->assertStatus(403);
    }

    public function test_resubmit_exceptional_is_not_available_across_branches(): void
    {
        [$studentId, $requestId] = $this->submitted();
        $this->decideRequest($requestId, 'REJECTED', 'الشهادة غير مصدقة')->assertOk();

        $this->actingAs($this->managerB)->postJson("/api/v1/students/{$studentId}/resubmit-exceptional", ['justification' => 'محاولة من فرع آخر'])->assertNotFound();

        $this->assertSame('REJECTED_REVISION', Student::withoutGlobalScopes()->find($studentId)->academic_status);
        $this->assertSame(1, AdministrativeRequest::withoutGlobalScopes()->where('student_id', $studentId)->count());
    }

    public function test_the_exceptional_submit_saves_under_the_callers_branch_whatever_the_payload_says(): void
    {
        $payload = $this->exceptionalPayload(['branch_id' => $this->branchB->id]);

        $res = $this->postExceptional($payload, $this->managerA)->assertCreated();

        $this->assertSame($this->branchA->id, (int) Student::withoutGlobalScopes()->find($res->json('student.id'))->branch_id);
        $this->assertSame($this->branchA->id, (int) AdministrativeRequest::withoutGlobalScopes()->find($res->json('request.id'))->branch_id);
    }

    public function test_a_branch_cannot_see_the_other_branchs_pending_request_in_its_list(): void
    {
        [, $requestId] = $this->submitted();

        $this->assertNotContains($requestId, collect($this->actingAs($this->managerB)->getJson('/api/v1/admin-requests')->assertOk()->json('requests'))->pluck('id')->all());
        $this->assertContains($requestId, collect($this->actingAs($this->gm)->getJson('/api/v1/admin-requests')->assertOk()->json('requests'))->pluck('id')->all());
    }

    public function test_a_branch_user_cannot_decide_a_foreign_request(): void
    {
        [, $requestId] = $this->submitted();

        $this->assertContains($this->decideRequest($requestId, 'APPROVED', null, $this->managerB)->status(), [403, 404]);
        $this->assertSame('PENDING_HQ', AdministrativeRequest::withoutGlobalScopes()->find($requestId)->status);
    }
}
