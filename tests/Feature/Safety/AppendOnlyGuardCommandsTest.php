<?php

namespace Tests\Feature\Safety;

use App\Models\Branch;
use App\Models\SystemAuditTrail;
use App\Services\Safety\AppendOnlyGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AppendOnlyGuardCommandsTest extends TestCase
{
    use RefreshDatabase;

    private function auditCount(): int
    {
        return DB::table('system_audit_trails')->count();
    }

    public function test_prepare_launch_runs_suspended_with_critical_row_and_reinstalls_triggers(): void
    {
        SystemAuditTrail::log('PRE_EXISTING', 'سجل سابق');
        $before = $this->auditCount();
        $this->assertSame(1, $before);

        $this->artisan('app:prepare-production-launch', ['--force' => true])->assertExitCode(0);

        // CRITICAL ledger row written first; the pre-existing audit row survives the wipe
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'APPEND_ONLY_SUSPENDED')->count());
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'PRE_EXISTING')->count());
        $this->assertTrue(app(AppendOnlyGuard::class)->isInstalled('system_audit_trails'));
        $this->assertTrue(app(AppendOnlyGuard::class)->isInstalled('grade_logs'));
    }

    public function test_reset_branches_runs_suspended_and_reinstalls_triggers(): void
    {
        Branch::create(['code' => 'X1', 'name' => 'فرع', 'city' => 'طرابلس', 'address' => 'x']);

        $this->artisan('app:reset-branches', ['--force' => true])->assertExitCode(0);

        $this->assertSame(0, Branch::count());
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'APPEND_ONLY_SUSPENDED')->count());
        $this->assertTrue(app(AppendOnlyGuard::class)->isInstalled('system_audit_trails'));
        $this->assertTrue(app(AppendOnlyGuard::class)->isInstalled('grade_logs'));
    }

    public function test_commands_never_run_without_their_production_guards(): void
    {
        Branch::create(['code' => 'X1', 'name' => 'فرع', 'city' => 'طرابلس', 'address' => 'x']);
        $this->app['env'] = 'production';

        $this->artisan('app:reset-branches', ['--force' => true])->assertExitCode(1);
        $this->artisan('app:prepare-production-launch', ['--force' => true])->assertExitCode(1);

        $this->assertSame(1, Branch::count());
        $this->assertSame(0, $this->auditCount(), 'no ledger row and no suspension when the guard refuses');
        $this->assertTrue(app(AppendOnlyGuard::class)->isInstalled('system_audit_trails'));
    }

    public function test_triggers_are_reinstalled_even_when_the_work_throws(): void
    {
        try {
            app(AppendOnlyGuard::class)->suspended(function () {
                throw new \RuntimeException('boom');
            }, 'test');
            $this->fail('expected exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertTrue(app(AppendOnlyGuard::class)->isInstalled('system_audit_trails'));
        $this->assertTrue(app(AppendOnlyGuard::class)->isInstalled('grade_logs'));
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'APPEND_ONLY_SUSPENDED')->count());
    }
}
