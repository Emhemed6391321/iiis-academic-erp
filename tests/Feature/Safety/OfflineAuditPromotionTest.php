<?php

namespace Tests\Feature\Safety;

use App\Models\Role;
use App\Models\SystemAuditTrail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Offline attendance sync is live in production: staged audit rows must still be
 * promotable after the append-only triggers are installed, while any other
 * update or delete stays blocked.
 */
class OfflineAuditPromotionTest extends TestCase
{
    use RefreshDatabase;

    private function actor(): User
    {
        $role = Role::firstOrCreate(['name' => 'super_admin'], ['display_name' => 'مدير عام', 'scope_type' => 'GLOBAL_SCOPE']);
        $user = User::factory()->create(['role_id' => $role->id]);
        $this->actingAs($user);
        return $user;
    }

    public function test_staged_row_is_promoted_onto_the_chain_despite_triggers(): void
    {
        $this->actor();
        SystemAuditTrail::log('LOGIN', 'before');
        $staged = SystemAuditTrail::stageOffline('ATTENDANCE_SYNC', 'offline row', ['x' => 1], 'uuid-1');

        $staged->promoteToCanonical();

        $row = DB::table('system_audit_trails')->where('id', $staged->id)->first();
        $this->assertSame(0, (int) $row->is_offline_staged);
        $this->assertNotNull($row->chain_seq);
        $this->assertTrue(SystemAuditTrail::verifyChainIntegrity()['intact']);
    }

    public function test_promoted_row_can_not_be_modified_or_deleted_afterwards(): void
    {
        $this->actor();
        $staged = SystemAuditTrail::stageOffline('ATTENDANCE_SYNC', 'offline row', [], 'uuid-2');
        $staged->promoteToCanonical();

        $blocked = 0;
        try {
            DB::table('system_audit_trails')->where('id', $staged->id)->update(['description' => 'tampered']);
        } catch (\Throwable) {
            $blocked++;
        }
        try {
            DB::table('system_audit_trails')->where('id', $staged->id)->delete();
        } catch (\Throwable) {
            $blocked++;
        }

        $this->assertSame(2, $blocked);
        $this->assertSame('offline row', DB::table('system_audit_trails')->where('id', $staged->id)->value('description'));
    }
}
