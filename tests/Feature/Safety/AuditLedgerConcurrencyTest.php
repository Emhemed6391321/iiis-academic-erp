<?php

namespace Tests\Feature\Safety;

use App\Exceptions\AuditWriteFailedException;
use App\Models\Role;
use App\Models\User;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** US4 / FR-018: a lost race on chain_seq is retried against the fresh head; the chain never forks. */
class AuditLedgerConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private function actor(): void
    {
        $role = Role::firstOrCreate(['name' => 'super_admin'], ['display_name' => 'مدير عام', 'scope_type' => 'GLOBAL_SCOPE']);
        $this->actingAs(User::factory()->create(['role_id' => $role->id]));
    }

    /** A ledger whose first $stale head reads return an outdated head (simulates another writer winning the race). */
    private function racingLedger(int $stale): AuditLedger
    {
        return new class($stale) extends AuditLedger {
            public int $headReads = 0;

            public function __construct(private int $stale) {}

            protected function readHead(): array
            {
                $this->headReads++;
                if ($this->headReads <= $this->stale) {
                    return [0, self::ZERO_HASH]; // stale: chain_seq 1 is already taken
                }

                return parent::readHead();
            }
        };
    }

    public function test_collisions_are_retried_and_do_not_fork_the_chain(): void
    {
        $this->actor();
        app(AuditLedger::class)->record(new AuditRecord('DELETION_BLOCKED'));

        $ledger = $this->racingLedger(3);
        $id = $ledger->record(new AuditRecord('DELETION_BLOCKED'));

        $this->assertSame(4, $ledger->headReads, '3 collisions + 1 success');
        $this->assertSame(2, (int) DB::table('system_audit_trails')->find($id)->chain_seq);
        $this->assertSame(2, DB::table('system_audit_trails')->distinct()->count('chain_seq'));
        $this->assertTrue(app(AuditLedger::class)->verify()->intact);
    }

    public function test_gives_up_loudly_after_the_maximum_attempts(): void
    {
        $this->actor();
        app(AuditLedger::class)->record(new AuditRecord('DELETION_BLOCKED'));

        $this->expectException(AuditWriteFailedException::class);
        try {
            $this->racingLedger(AuditLedger::MAX_ATTEMPTS)->record(new AuditRecord('DELETION_BLOCKED'));
        } finally {
            $this->assertSame(1, DB::table('system_audit_trails')->count(), 'nothing half-written');
        }
    }

    public function test_twenty_sequential_retries_keep_the_chain_contiguous_and_verifiable(): void
    {
        $this->actor();
        app(AuditLedger::class)->record(new AuditRecord('DELETION_BLOCKED'));

        for ($i = 0; $i < 20; $i++) {
            $this->racingLedger(1)->record(new AuditRecord('DELETION_BLOCKED', description: "retry {$i}"));
        }

        $seqs = DB::table('system_audit_trails')->orderBy('chain_seq')->pluck('chain_seq')->map(fn ($v) => (int) $v)->all();
        $this->assertSame(range(1, 21), $seqs);
        $report = app(AuditLedger::class)->verify();
        $this->assertTrue($report->intact);
        $this->assertSame(21, $report->v2Count);
    }
}
