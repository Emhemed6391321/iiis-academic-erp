<?php

namespace Tests\Feature\Safety;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Safety\Concerns\BuildsBranchIsolationFixtures;
use Tests\TestCase;

/** US6: the live-notifications bell must not show another branch's pending requests. */
class BranchIsolationLiveAlertsTest extends TestCase
{
    use RefreshDatabase, BuildsBranchIsolationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBranchFixtures();
    }

    private function alertIds($user): array
    {
        $json = $this->actingAs($user)->getJson('/api/v1/audit/live-notifications')->assertOk()->json();
        $alerts = $json['alerts'] ?? ($json['data']['alerts'] ?? []);
        return collect($alerts)->pluck('id')->filter(fn ($id) => str_starts_with((string) $id, 'wf_'))->values()->all();
    }

    public function test_branch_user_sees_only_own_branch_workflow_alerts_and_central_sees_all(): void
    {
        $ownStatus = $this->makeStatusRequest($this->studentA);
        $foreignStatus = $this->makeStatusRequest($this->studentB);
        $ownSystem = $this->makeSystemRequest($this->studentA);
        $foreignSystem = $this->makeSystemRequest($this->studentB);
        $this->grant($this->managerA, 'audit.view');

        $branchIds = $this->alertIds($this->managerA);
        $this->assertContains('wf_status_' . $ownStatus->id, $branchIds);
        $this->assertContains('wf_system_' . $ownSystem->id, $branchIds);
        $this->assertNotContains('wf_status_' . $foreignStatus->id, $branchIds);
        $this->assertNotContains('wf_system_' . $foreignSystem->id, $branchIds);

        $centralIds = $this->alertIds($this->central);
        foreach ([$ownStatus, $foreignStatus] as $r) {
            $this->assertContains('wf_status_' . $r->id, $centralIds);
        }
        foreach ([$ownSystem, $foreignSystem] as $r) {
            $this->assertContains('wf_system_' . $r->id, $centralIds);
        }
    }
}
