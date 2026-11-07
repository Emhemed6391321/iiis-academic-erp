<?php

namespace Tests\Feature\Registration;

use App\Models\AdministrativeRequest;
use PHPUnit\Framework\Attributes\Test;

/**
 * Constitution III / FR-035: the central queue is one list for the central office; every branch sees only its own
 * requests; a foreign id is 404 on every endpoint; the central list needs admin_requests.view_central.
 */
class CentralQueueBranchIsolationTest extends RegistrationTestCase
{
    private AdministrativeRequest $inA;
    private AdministrativeRequest $inB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->inA = $this->makePendingRequest($this->branchA, 'LATE_REGISTRATION', '9990100001');
        $this->inB = $this->makePendingRequest($this->branchB, 'GRADE_LEVEL_ENROLLMENT', '9990100002');
    }

    private function ids(string $url, $as): array
    {
        return collect($this->actingAs($as)->getJson($url)->assertOk()->json('requests'))->pluck('id')->all();
    }

    #[Test]
    public function a_branch_lists_only_its_own_requests_and_the_central_office_lists_all(): void
    {
        $this->assertSame([$this->inA->id], $this->ids('/api/v1/admin-requests', $this->managerA));
        $this->assertSame([$this->inB->id], $this->ids('/api/v1/admin-requests', $this->managerB));
        $this->assertEqualsCanonicalizing([$this->inA->id, $this->inB->id], $this->ids('/api/v1/admin-requests', $this->gm));
    }

    #[Test]
    public function the_central_queue_needs_the_view_central_permission(): void
    {
        $this->actingAs($this->managerA)->getJson('/api/v1/admin-requests/central')->assertForbidden();
        $this->actingAs($this->hqUserWithoutDecidePermission())->getJson('/api/v1/admin-requests/central')->assertForbidden();

        $this->assertEqualsCanonicalizing([$this->inA->id, $this->inB->id], $this->ids('/api/v1/admin-requests/central', $this->director));
        $this->assertEqualsCanonicalizing([$this->inA->id, $this->inB->id], $this->ids('/api/v1/admin-requests/central', $this->gm));
    }

    #[Test]
    public function the_central_queue_filters_by_type_branch_status_date_and_text(): void
    {
        $url = '/api/v1/admin-requests/central';

        $this->assertSame([$this->inA->id], $this->ids($url . '?type=LATE_REGISTRATION', $this->gm));
        $this->assertSame([$this->inB->id], $this->ids($url . '?branch_id=' . $this->branchB->id, $this->gm));
        $this->assertSame([$this->inB->id], $this->ids($url . '?q=9990100002', $this->gm), 'Search by national id.');
        $this->assertSame([], $this->ids($url . '?status=APPROVED', $this->gm));
        $this->assertCount(2, $this->ids($url . '?status=PENDING_HQ', $this->gm));
        $this->assertSame([], $this->ids($url . '?from=2999-01-01', $this->gm), 'FR-035: date from.');
        $this->assertSame([], $this->ids($url . '?to=2000-01-01', $this->gm), 'FR-035: date to.');
    }

    #[Test]
    public function a_branch_cannot_widen_its_list_with_a_branch_filter(): void
    {
        $this->assertSame([$this->inA->id], $this->ids('/api/v1/admin-requests?branch_id=' . $this->branchB->id, $this->managerA));
    }

    #[Test]
    public function a_foreign_request_is_404_on_detail_and_decision_for_a_branch(): void
    {
        // The decide route is permission-gated first (403 without it); the foreign-id check is what is under test here.
        $this->grant($this->managerA, "students.approve_hq");

        $this->actingAs($this->managerA)->getJson("/api/v1/admin-requests/{$this->inB->id}")->assertNotFound();
        $this->actingAs($this->managerA)->postJson("/api/v1/admin-requests/{$this->inB->id}/decide", [
            'outcome' => 'APPROVED',
        ])->assertNotFound();

        $this->assertSame(AdministrativeRequest::STATUS_PENDING, $this->inB->fresh()->status);
    }

    #[Test]
    public function a_branch_cannot_submit_a_request_for_a_student_of_another_branch(): void
    {
        $this->actingAs($this->managerA)->postJson('/api/v1/admin-requests', [
            'request_type' => 'LATE_REGISTRATION',
            'student_id' => $this->studentB->id,
            'subject_name' => $this->studentB->full_name,
            'justification' => 'محاولة تقديم طلب عن طالب فرع آخر',
        ])->assertNotFound();

        $this->assertSame(0, AdministrativeRequest::withoutGlobalScopes()->where('student_id', $this->studentB->id)->count());
    }
}
