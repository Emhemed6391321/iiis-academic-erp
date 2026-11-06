<?php

namespace Tests\Feature\Safety;

use App\Exceptions\AuditWriteFailedException;
use App\Models\Branch;
use App\Models\Role;
use App\Models\SystemAuditTrail;
use App\Models\User;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuditLedgerRecordTest extends TestCase
{
    use RefreshDatabase;

    private function actor(): User
    {
        $role = Role::firstOrCreate(['name' => 'super_admin'], ['display_name' => 'مدير عام', 'scope_type' => 'GLOBAL_SCOPE']);
        $user = User::factory()->create(['role_id' => $role->id]);
        $this->actingAs($user);

        return $user;
    }

    public function test_seven_fields_are_persisted_as_columns(): void
    {
        $actor = $this->actor();
        $approver = User::factory()->create(['role_id' => $actor->role_id]);

        $id = app(AuditLedger::class)->record(new AuditRecord(
            eventType: 'GRADE_UNLOCKED',
            entityType: 'student_grade',
            entityId: 42,
            old: ['score' => 50],
            new: ['score' => 60],
            reason: 'تصحيح خطأ في الرصد',
            requestNo: 'UR-2026-000001',
            approverId: $approver->id,
        ));

        $row = DB::table('system_audit_trails')->find($id);
        $this->assertSame($actor->id, (int) $row->user_id);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $row->created_at);
        $this->assertSame('{"score":50}', $row->old_values);
        $this->assertSame('{"score":60}', $row->new_values);
        $this->assertSame('تصحيح خطأ في الرصد', $row->reason);
        $this->assertSame('UR-2026-000001', $row->request_no);
        $this->assertSame($approver->id, (int) $row->approver_id);
        $this->assertSame('GRADE_UNLOCKED', $row->event_type);
        $this->assertSame('student_grade', $row->entity_type);
        $this->assertSame('42', $row->entity_id);
        $this->assertSame(2, (int) $row->chain_version);
        $this->assertSame(1, (int) $row->chain_seq);
        $this->assertTrue(app(AuditLedger::class)->verify()->intact);
    }

    public function test_validation_rules_from_config(): void
    {
        $this->actor();
        $ledger = app(AuditLedger::class);

        foreach ([
            fn () => new AuditRecord('NO_SUCH_EVENT'),
            fn () => new AuditRecord('GRADE_UNLOCKED', reason: 'abc', requestNo: 'UR-1', approverId: 1),   // reason too short
            fn () => new AuditRecord('GRADE_UNLOCKED', reason: 'سبب كافٍ', approverId: 1),                  // request no missing
            fn () => new AuditRecord('GRADE_UNLOCKED', reason: 'سبب كافٍ', requestNo: 'UR-1'),            // approver missing
        ] as $make) {
            try {
                $ledger->record($make());
                $this->fail('expected rejection');
            } catch (\InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
        $this->assertSame(0, DB::table('system_audit_trails')->count());
    }

    public function test_unauthenticated_actor_is_rejected(): void
    {
        Auth::logout();
        $this->expectException(AuditWriteFailedException::class);
        app(AuditLedger::class)->record(new AuditRecord('DELETION_BLOCKED'));
    }

    public function test_first_v2_row_continues_the_last_legacy_hash(): void
    {
        $this->actor();
        $legacy = SystemAuditTrail::create([
            'event_type' => 'OLD', 'description' => 'x', 'ip_address' => '127.0.0.1', 'payload' => [], 'created_at' => now(),
        ]);
        // simulate a pre-v2 legacy row (no chain_seq)
        DB::statement('DROP TRIGGER trg_audit_no_update');
        DB::table('system_audit_trails')->where('id', $legacy->id)->update(['chain_seq' => null, 'chain_version' => 1]);
        app(\App\Services\Safety\AppendOnlyGuard::class)->install(['system_audit_trails']);

        $id = app(AuditLedger::class)->record(new AuditRecord('DELETION_BLOCKED'));
        $row = DB::table('system_audit_trails')->find($id);
        $this->assertSame($legacy->record_hash, $row->previous_hash);
        $this->assertSame(1, (int) $row->chain_seq);
    }

    public function test_legacy_log_helper_still_works_and_joins_the_chain(): void
    {
        $this->actor();
        $a = SystemAuditTrail::log('ANY_OLD_EVENT', 'وصف', ['k' => 'v'], null, null, 'Student', 7, ['a' => 1], ['a' => 2]);
        $b = SystemAuditTrail::log('ANOTHER_EVENT', 'وصف آخر');

        $this->assertNotNull($a);
        $this->assertSame(1, (int) $a->fresh()->chain_seq);
        $this->assertSame(2, (int) $b->fresh()->chain_seq);
        $this->assertSame('Student', $a->fresh()->entity_type);
        $this->assertSame('{"a":2}', $a->fresh()->new_values);
        $this->assertSame(['intact' => true, 'broken_id' => null, 'count' => 2], SystemAuditTrail::verifyChainIntegrity());
    }
}
