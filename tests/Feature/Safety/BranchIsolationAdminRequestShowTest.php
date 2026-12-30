<?php

namespace Tests\Feature\Safety;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Safety\Concerns\BuildsBranchIsolationFixtures;
use Tests\TestCase;

/** Spec 001 FR-026: one administrative request is readable only by its own branch and the centre. */
class BranchIsolationAdminRequestShowTest extends TestCase
{
    use RefreshDatabase, BuildsBranchIsolationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBranchFixtures();
    }

    public function test_foreign_branch_user_gets_404_and_central_reads_it(): void
    {
        $own = $this->makeAdminRequest($this->branchA, '9990000001');
        $foreign = $this->makeAdminRequest($this->branchB, '9990000002');

        $this->actingAs($this->managerA)->getJson("/api/v1/admin-requests/{$own->id}")->assertOk();
        $this->actingAs($this->managerA)->getJson("/api/v1/admin-requests/{$foreign->id}")->assertStatus(404);
        $this->actingAs($this->central)->getJson("/api/v1/admin-requests/{$foreign->id}")->assertOk()->assertJsonPath('request.id', $foreign->id);
    }
}
