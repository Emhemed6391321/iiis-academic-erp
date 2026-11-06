<?php

namespace Tests\Feature\Registration;

use App\Models\AdministrativeDecision;
use App\Services\AdministrativeRequestService;
use Illuminate\Support\Facades\DB;

/** T007 - FR-026 / US4.8: decisions are append-only; correction only by a later decision; branch isolation on read. */
class DecisionImmutabilityTest extends RegistrationTestCase
{
    private function decide(string $nid = '9990000011', ?int $branchId = null): AdministrativeDecision
    {
        $this->actingAs($this->gm);
        $req = $this->makePendingRequest($branchId === null ? $this->branchA : \App\Models\Branch::find($branchId), 'GRADE_LEVEL_ENROLLMENT', $nid);

        return app(AdministrativeRequestService::class)->decide($req, $this->gm, 'APPROVED', 'موافقة');
    }

    public function test_eloquent_update_and_delete_fail(): void
    {
        $d = $this->decide();
        try {
            $d->update(['notes' => 'تعديل']);
            $this->fail('update must be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }
        try {
            $d->delete();
            $this->fail('delete must be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }
        $this->assertSame('موافقة', AdministrativeDecision::withoutGlobalScopes()->find($d->id)->notes);
    }

    public function test_builder_update_and_delete_fail(): void
    {
        $d = $this->decide();
        $this->expectException(\RuntimeException::class);
        AdministrativeDecision::withoutGlobalScopes()->where('id', $d->id)->update(['notes' => 'x']);
    }

    public function test_builder_delete_fails(): void
    {
        $d = $this->decide();
        $this->expectException(\RuntimeException::class);
        AdministrativeDecision::withoutGlobalScopes()->where('id', $d->id)->delete();
    }

    public function test_raw_query_builder_update_is_stopped_by_the_database_trigger(): void
    {
        $d = $this->decide();
        try {
            DB::table('administrative_decisions')->where('id', $d->id)->update(['notes' => 'raw']);
            $this->fail('trigger must abort');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('DECISION_APPEND_ONLY', $e->getMessage());
        }
        try {
            DB::table('administrative_decisions')->where('id', $d->id)->delete();
            $this->fail('trigger must abort');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('DECISION_APPEND_ONLY', $e->getMessage());
        }
        $this->assertSame('موافقة', DB::table('administrative_decisions')->where('id', $d->id)->value('notes'));
    }

    public function test_correction_is_a_later_decision_referencing_the_original(): void
    {
        $original = $this->decide('9990000012');
        $req = $this->makePendingRequest($this->branchA, 'DECISION_CORRECTION', '9990000013');
        $req->forceFill(['payload' => ['supersedes_decision_id' => $original->id, 'correction' => 'تصحيح خطأ مادي']])->save();

        $correction = app(AdministrativeRequestService::class)->decide($req->fresh(), $this->gm, 'APPROVED', 'تم التصحيح');

        $this->assertSame($original->id, (int) $correction->supersedes_decision_id);
        $this->assertNotSame($original->decision_number, $correction->decision_number);
        $this->assertSame('موافقة', AdministrativeDecision::withoutGlobalScopes()->find($original->id)->notes, 'original untouched');
    }

    public function test_decision_stamps_type_and_branch_from_the_request(): void
    {
        $d = $this->decide('9990000014');
        $this->assertSame('GRADE_LEVEL_ENROLLMENT', $d->decision_type);
        $this->assertSame($this->branchA->id, (int) $d->branch_id);
    }

    public function test_foreign_branch_cannot_read_a_decision_but_own_and_central_can(): void
    {
        $d = $this->decide('9990000015');

        $this->actingAs($this->managerB);
        $this->assertNull(AdministrativeDecision::find($d->id), 'branch B must not see branch A decision');
        $this->assertSame(0, AdministrativeDecision::count());

        $this->actingAs($this->managerA);
        $this->assertNotNull(AdministrativeDecision::find($d->id));

        $this->actingAs($this->central);
        $this->assertNotNull(AdministrativeDecision::find($d->id));
    }

    public function test_legacy_decisions_without_branch_are_visible_to_central_only(): void
    {
        $d = $this->decide('9990000016');
        DB::unprepared('DROP TRIGGER trg_decision_no_update');
        DB::table('administrative_decisions')->where('id', $d->id)->update(['branch_id' => null]);
        app(\App\Services\Safety\AppendOnlyGuard::class)->install(['administrative_decisions']);

        $this->actingAs($this->managerA);
        $this->assertNull(AdministrativeDecision::find($d->id));
        $this->actingAs($this->central);
        $this->assertNotNull(AdministrativeDecision::find($d->id));
    }
}
