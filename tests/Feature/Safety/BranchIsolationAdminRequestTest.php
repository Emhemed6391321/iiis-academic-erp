<?php

namespace Tests\Feature\Safety;

use App\Models\AdministrativeRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Safety\Concerns\BuildsBranchIsolationFixtures;
use Tests\TestCase;

class BranchIsolationAdminRequestTest extends TestCase
{
    use RefreshDatabase, BuildsBranchIsolationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBranchFixtures();
    }

    public function test_branch_user_cannot_read_foreign_branch_rows_through_the_model(): void
    {
        $own = $this->makeAdminRequest($this->branchA, '9990000001');
        $foreign = $this->makeAdminRequest($this->branchB, '9990000002');

        $ids = $this->asUser($this->managerA, fn () => AdministrativeRequest::pluck('id')->all());
        $this->assertSame([$own->id], $ids);
        $this->assertNull($this->asUser($this->managerA, fn () => AdministrativeRequest::find($foreign->id)));
    }

    public function test_list_endpoint_omits_foreign_rows_and_central_sees_all(): void
    {
        $own = $this->makeAdminRequest($this->branchA, '9990000001');
        $foreign = $this->makeAdminRequest($this->branchB, '9990000002');

        $ids = collect($this->actingAs($this->managerA)->getJson('/api/v1/admin-requests')->assertOk()->json('requests'))->pluck('id')->all();
        $this->assertSame([$own->id], $ids);

        $all = collect($this->actingAs($this->central)->getJson('/api/v1/admin-requests')->assertOk()->json('requests'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$own->id, $foreign->id], $all);

        $hq = collect($this->actingAs($this->hqUser)->getJson('/api/v1/admin-requests')->assertOk()->json('requests'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$own->id, $foreign->id], $hq);
    }

    public function test_decide_on_foreign_branch_row_is_404_for_a_branch_user_with_permission(): void
    {
        $foreign = $this->makeAdminRequest($this->branchB, '9990000002');
        $this->grant($this->managerA, 'students.approve_hq');

        $this->actingAs($this->managerA)->postJson("/api/v1/admin-requests/{$foreign->id}/decide", ['outcome' => 'APPROVED'])->assertStatus(404);
        $this->assertSame('PENDING_HQ', AdministrativeRequest::withoutGlobalScopes()->findOrFail($foreign->id)->status);
    }

    public function test_central_can_still_decide_any_branch_row(): void
    {
        $foreign = $this->makeAdminRequest($this->branchB, '9990000002');
        $this->actingAs($this->central)->postJson("/api/v1/admin-requests/{$foreign->id}/decide", ['outcome' => 'REJECTED', 'notes' => 'لا'])->assertOk();
        $this->assertSame('REJECTED', AdministrativeRequest::withoutGlobalScopes()->findOrFail($foreign->id)->status);
    }

    public function test_branch_user_creates_request_stamped_with_own_branch(): void
    {
        $this->actingAs($this->managerA)->postJson('/api/v1/admin-requests', [
            'request_type' => AdministrativeRequest::TYPE_AGE_EXCEPTION, 'subject_name' => 'س', 'national_id' => '119000000001',
            'justification' => 'سبب كاف جداً لهذا الطلب',
        ])->assertStatus(201);
        $row = AdministrativeRequest::withoutGlobalScopes()->where('national_id', '119000000001')->firstOrFail();
        $this->assertSame($this->branchA->id, (int) $row->branch_id);
    }

    public function test_duplicate_pending_guard_stays_institute_wide(): void
    {
        $this->makeAdminRequest($this->branchA, '119000000007')->update(['request_type' => AdministrativeRequest::TYPE_AGE_EXCEPTION, 'study_year_id' => null]);
        $this->actingAs($this->managerB)->postJson('/api/v1/admin-requests', [
            'request_type' => AdministrativeRequest::TYPE_AGE_EXCEPTION, 'subject_name' => 'س', 'national_id' => '119000000007',
            'justification' => 'سبب كاف جداً لهذا الطلب',
        ])->assertStatus(422);
    }

    public function test_background_context_without_user_reads_everything(): void
    {
        $this->makeAdminRequest($this->branchA, '9990000001');
        $this->makeAdminRequest($this->branchB, '9990000002');
        $this->assertSame(2, AdministrativeRequest::count());
    }
}
