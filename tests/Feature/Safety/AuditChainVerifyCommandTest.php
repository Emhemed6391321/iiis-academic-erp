<?php

namespace Tests\Feature\Safety;

use App\Models\Role;
use App\Models\SystemErrorLog;
use App\Models\User;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\Safety\AppendOnlyGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuditChainVerifyCommandTest extends TestCase
{
    use RefreshDatabase;

    private function actor(): User
    {
        $role = Role::firstOrCreate(['name' => 'super_admin'], ['display_name' => 'مدير عام', 'scope_type' => 'GLOBAL_SCOPE']);
        $user = User::factory()->create(['role_id' => $role->id]);
        $this->actingAs($user);

        return $user;
    }

    /** Insert a legacy (v1) row with the unchanged v1 formula; $prev lets a test fake a restart at zero. */
    private function legacyRow(string $prev, string $event = 'OLD'): string
    {
        $created = '2026-09-01 10:00:00';
        $hash = hash('sha256', implode('|', [$prev, $event, '0', '0', 'legacy', '127.0.0.1', '[]', $created]));
        DB::table('system_audit_trails')->insert([
            'event_type' => $event, 'description' => 'legacy', 'ip_address' => '127.0.0.1', 'payload' => '[]',
            'previous_hash' => $prev, 'record_hash' => $hash, 'canonical_ledger_hash' => $hash,
            'is_offline_staged' => false, 'chain_version' => 1, 'created_at' => $created,
        ]);

        return $hash;
    }

    private function v2(int $n): array
    {
        $this->actor();
        $ids = [];
        for ($i = 1; $i <= $n; $i++) {
            $ids[] = app(AuditLedger::class)->record(new AuditRecord('DELETION_BLOCKED', description: "حدث {$i}"));
        }

        return $ids;
    }

    private function raw(callable $fn): void
    {
        app(AppendOnlyGuard::class)->suspended($fn, 'test tamper');
    }

    public function test_intact_chain_exits_zero_with_counts(): void
    {
        $h = $this->legacyRow(AuditLedger::ZERO_HASH);
        $this->legacyRow($h);
        $this->v2(3);

        $code = Artisan::call('audit:verify-chain');
        $out = Artisan::output();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('السلسلة سليمة', $out);
        $this->assertStringContainsString('legacy=2', $out);
        $this->assertStringContainsString('v2=3', $out);
    }

    public function test_legacy_restart_at_zero_is_informational_legacy_break(): void
    {
        $h = $this->legacyRow(AuditLedger::ZERO_HASH);
        $h = $this->legacyRow($h);
        $restartId = (int) DB::table('system_audit_trails')->max('id') + 1;
        $h = $this->legacyRow(AuditLedger::ZERO_HASH);   // restore restarted the chain with a zero previous_hash
        $this->legacyRow($h);
        $this->v2(2);

        $code = Artisan::call('audit:verify-chain');
        $out = Artisan::output();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("LEGACY_BREAK id={$restartId}", $out);
        $this->assertStringNotContainsString('V2_BREAK', $out);
        $this->assertTrue(app(AuditLedger::class)->verify()->intact);
        $this->assertSame([$restartId], app(AuditLedger::class)->verify()->legacyBreakIds());

        $this->assertSame(1, Artisan::call('audit:verify-chain', ['--strict' => true]));
    }

    public function test_edited_v2_field_is_a_v2_break(): void
    {
        $ids = $this->v2(4);
        $this->raw(fn () => DB::table('system_audit_trails')->where('id', $ids[1])->update(['description' => 'مُعدَّل']));

        $code = Artisan::call('audit:verify-chain');
        $out = Artisan::output();

        $this->assertSame(1, $code);
        $this->assertStringContainsString("V2_BREAK id={$ids[1]}", $out);
        $this->assertStringContainsString('HASH_MISMATCH', $out);
        $this->assertStringContainsString('created_at=', $out);
    }

    public function test_deleted_v2_row_is_a_seq_gap(): void
    {
        $ids = $this->v2(4);
        $this->raw(fn () => DB::table('system_audit_trails')->where('id', $ids[1])->delete());

        $this->assertSame(1, Artisan::call('audit:verify-chain'));
        $this->assertStringContainsString('SEQ_GAP', Artisan::output());
    }

    public function test_reordered_chain_seq_is_detected(): void
    {
        $ids = $this->v2(3);
        $this->raw(function () use ($ids) {
            DB::table('system_audit_trails')->where('id', $ids[1])->update(['chain_seq' => 99]);
            DB::table('system_audit_trails')->where('id', $ids[2])->update(['chain_seq' => 2]);
            DB::table('system_audit_trails')->where('id', $ids[1])->update(['chain_seq' => 3]);
        });

        $this->assertSame(1, Artisan::call('audit:verify-chain'));
        $this->assertStringContainsString('V2_BREAK', Artisan::output());
    }

    public function test_missing_field_is_reported(): void
    {
        $ids = $this->v2(2);
        $this->raw(fn () => DB::table('system_audit_trails')->where('id', $ids[1])->update(['previous_hash' => '']));

        $this->assertSame(1, Artisan::call('audit:verify-chain'));
        $this->assertStringContainsString('MISSING_FIELD', Artisan::output());
    }

    public function test_offline_staged_rows_are_skipped(): void
    {
        $this->v2(2);
        \App\Models\SystemAuditTrail::stageOffline('OFFLINE', 'staged', [], 'uuid-1');

        $this->assertSame(0, Artisan::call('audit:verify-chain'));
        $this->assertStringContainsString('v2=2', Artisan::output());
    }

    public function test_json_output_and_chunk_option(): void
    {
        $this->v2(5);

        $this->assertSame(0, Artisan::call('audit:verify-chain', ['--json' => true, '--chunk' => 2]));
        $data = json_decode(Artisan::output(), true);
        $this->assertTrue($data['intact']);
        $this->assertSame(5, $data['v2_count']);
        $this->assertSame([], $data['legacy_breaks']);
    }

    public function test_failure_leaves_critical_log_error_row_and_ledger_event(): void
    {
        $ids = $this->v2(3);
        $this->raw(fn () => DB::table('system_audit_trails')->where('id', $ids[0])->update(['description' => 'x']));

        $this->assertSame(1, Artisan::call('audit:verify-chain'));

        $this->assertSame(1, SystemErrorLog::where('error_type', 'AUDIT_CHAIN_BROKEN')->count());
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'AUDIT_CHAIN_BROKEN')->count());
    }

    public function test_command_is_scheduled_daily_0330(): void
    {
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command, 'audit:verify-chain'));
        $this->assertNotNull($event);
        $this->assertSame('30 3 * * *', $event->expression);
    }
}
