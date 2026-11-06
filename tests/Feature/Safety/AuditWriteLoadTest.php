<?php

namespace Tests\Feature\Safety;

use App\Models\Role;
use App\Models\User;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Documented load test (Constitution VII / INTEGRATION K-11). Opt in: RUN_LOAD_TESTS=1 php artisan test --group=load
 *
 * @group load
 */
class AuditWriteLoadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (! env('RUN_LOAD_TESTS')) {
            $this->markTestSkipped('Load test: set RUN_LOAD_TESTS=1 to run.');
        }
        $role = Role::firstOrCreate(['name' => 'super_admin'], ['display_name' => 'مدير عام', 'scope_type' => 'GLOBAL_SCOPE']);
        $this->actingAs(User::factory()->create(['role_id' => $role->id]));
    }

    public function test_five_thousand_writes_p95_under_10ms_and_chain_intact(): void
    {
        $ledger = app(AuditLedger::class);
        $times = [];
        $start = microtime(true);
        for ($i = 0; $i < 5000; $i++) {
            $t = microtime(true);
            DB::transaction(fn () => $ledger->record(new AuditRecord('DELETION_BLOCKED', description: "load {$i}")));
            $times[] = (microtime(true) - $t) * 1000;
        }
        $elapsed = microtime(true) - $start;
        sort($times);
        $p95 = $times[(int) floor(count($times) * 0.95) - 1];
        fwrite(STDERR, sprintf("\n[load] 5000 writes: %.1f writes/s, p95=%.2f ms\n", 5000 / $elapsed, $p95));

        $this->assertLessThan(10.0, $p95);
        $this->assertGreaterThanOrEqual(200, 5000 / $elapsed);
        $this->assertSame(5000, DB::table('system_audit_trails')->count());
        $this->assertTrue($ledger->verify()->intact);
    }

    public function test_record_many_batches_of_500_keep_the_chain_intact(): void
    {
        $ledger = app(AuditLedger::class);
        for ($b = 0; $b < 4; $b++) {
            $records = [];
            for ($i = 0; $i < 500; $i++) {
                $records[] = new AuditRecord('DELETION_BLOCKED', description: "batch {$b}-{$i}");
            }
            $this->assertCount(500, $ledger->recordMany($records));
        }

        $report = $ledger->verify();
        $this->assertTrue($report->intact);
        $this->assertSame(2000, $report->v2Count);
    }
}
