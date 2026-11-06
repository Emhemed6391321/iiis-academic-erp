<?php

namespace Tests\Feature\Safety;

use App\Models\Branch;
use App\Models\Role;
use App\Models\SystemAuditTrail;
use App\Models\User;
use App\Services\Audit\AuditLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** US4 / FR-020: the audit table is append-only at the model, builder and database layers. */
class AuditAppendOnlyTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private SystemAuditTrail $row;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::firstOrCreate(['name' => 'super_admin'], ['display_name' => 'مدير عام', 'scope_type' => 'GLOBAL_SCOPE']);
        $this->user = User::factory()->create(['role_id' => $role->id]);
        $this->actingAs($this->user);
        $this->row = SystemAuditTrail::log('SOME_EVENT', 'وصف', [], $this->user->id);
        $this->assertNotNull($this->row);
    }

    public function test_every_mutation_path_is_rejected(): void
    {
        $id = $this->row->id;
        foreach ([
            'model update' => fn () => $this->row->update(['description' => 'x']),
            'model delete' => fn () => $this->row->delete(),
            'builder update' => fn () => SystemAuditTrail::withoutGlobalScopes()->where('id', $id)->update(['description' => 'x']),
            'builder delete' => fn () => SystemAuditTrail::withoutGlobalScopes()->where('id', $id)->delete(),
            'builder increment' => fn () => SystemAuditTrail::withoutGlobalScopes()->where('id', $id)->increment('user_id'),
            'builder decrement' => fn () => SystemAuditTrail::withoutGlobalScopes()->where('id', $id)->decrement('user_id'),
            'raw update' => fn () => DB::table('system_audit_trails')->where('id', $id)->update(['description' => 'x']),
            'raw delete' => fn () => DB::table('system_audit_trails')->where('id', $id)->delete(),
            'raw truncate' => fn () => DB::table('system_audit_trails')->truncate(),
        ] as $label => $attempt) {
            $threw = false;
            try {
                $attempt();
            } catch (\Throwable) {
                $threw = true;
            }
            $this->assertTrue($threw, "{$label} must be rejected");
        }

        $fresh = DB::table('system_audit_trails')->find($id);
        $this->assertSame('وصف', $fresh->description);
        $this->assertTrue(app(AuditLedger::class)->verify()->intact);
    }

    public function test_staged_row_can_still_be_promoted_to_the_canonical_chain(): void
    {
        $staged = SystemAuditTrail::stageOffline('OFFLINE', 'staged', [], 'uuid-9');
        $staged->promoteToCanonical();

        $this->assertFalse((bool) DB::table('system_audit_trails')->find($staged->id)->is_offline_staged);
        $this->assertTrue(app(AuditLedger::class)->verify()->intact);
    }

    public function test_deleting_a_user_or_branch_with_audit_rows_is_aborted_not_nulled(): void
    {
        $branch = Branch::create(['code' => 'AB1', 'name' => 'فرع', 'city' => 'طرابلس', 'address' => 'x']);
        $entry = SystemAuditTrail::log('BRANCH_EVENT', 'وصف', [], $this->user->id, $branch->id);

        foreach ([
            fn () => DB::table('users')->where('id', $this->user->id)->delete(),
            fn () => DB::table('branches')->where('id', $branch->id)->delete(),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('FK SET NULL must be aborted by the append-only trigger');
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertStringContainsString('AUDIT_APPEND_ONLY', $e->getMessage());
            }
        }

        $kept = DB::table('system_audit_trails')->find($entry->id);
        $this->assertSame($this->user->id, (int) $kept->user_id);
        $this->assertSame($branch->id, (int) $kept->branch_id);
    }
}
