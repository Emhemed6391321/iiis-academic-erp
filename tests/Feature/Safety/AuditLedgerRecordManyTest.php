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

class AuditLedgerRecordManyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::firstOrCreate(['name' => 'super_admin'], ['display_name' => 'مدير عام', 'scope_type' => 'GLOBAL_SCOPE']);
        $this->actingAs(User::factory()->create(['role_id' => $role->id]));
    }

    private function records(int $n): array
    {
        return array_map(fn ($i) => new AuditRecord('GRADE_UPDATED', 'mark', $i, ['v' => $i], ['v' => $i + 1]), range(1, $n));
    }

    public function test_writes_contiguous_block_with_single_head_read_and_shared_timestamp(): void
    {
        $queries = 0;
        DB::listen(function ($q) use (&$queries) {
            if (str_contains($q->sql, 'order by "chain_seq" desc')) {
                $queries++;
            }
        });

        $ids = app(AuditLedger::class)->recordMany($this->records(50));

        $this->assertCount(50, $ids);
        $this->assertSame(1, $queries, 'the chain head must be read exactly once');
        $rows = DB::table('system_audit_trails')->whereIn('id', $ids)->orderBy('chain_seq')->get();
        $this->assertSame(range(1, 50), $rows->pluck('chain_seq')->map(fn ($v) => (int) $v)->all());
        $this->assertCount(1, $rows->pluck('created_at')->unique());
        $this->assertTrue(app(AuditLedger::class)->verify()->intact);
    }

    public function test_all_or_nothing(): void
    {
        $records = $this->records(5);
        $records[2] = new AuditRecord('NO_SUCH_EVENT');

        try {
            app(AuditLedger::class)->recordMany($records);
            $this->fail('expected rejection');
        } catch (\InvalidArgumentException) {
        }
        $this->assertSame(0, DB::table('system_audit_trails')->count());

        // failure at insert time (after earlier rows were written) rolls everything back
        DB::statement("CREATE TRIGGER t_fail BEFORE INSERT ON system_audit_trails WHEN NEW.entity_id = '3' BEGIN SELECT RAISE(ABORT, 'boom'); END;");
        try {
            app(AuditLedger::class)->recordMany($this->records(5));
            $this->fail('expected failure');
        } catch (AuditWriteFailedException) {
        }
        DB::statement('DROP TRIGGER t_fail');
        $this->assertSame(0, DB::table('system_audit_trails')->count());
    }

    public function test_limits_and_caller_transaction(): void
    {
        $ledger = app(AuditLedger::class);
        $ids = $ledger->recordMany($this->records(500));
        $this->assertCount(500, $ids);

        try {
            $ledger->recordMany($this->records(501));
            $this->fail('over 500 must be rejected');
        } catch (\InvalidArgumentException) {
        }
        try {
            $ledger->recordMany([]);
            $this->fail('empty must be rejected');
        } catch (\InvalidArgumentException) {
        }

        // inside the caller's transaction: a rollback removes the entries
        $before = DB::table('system_audit_trails')->count();
        try {
            DB::transaction(function () use ($ledger) {
                $ledger->recordMany($this->records(3));
                throw new \RuntimeException('business failure');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame($before, DB::table('system_audit_trails')->count());
        $this->assertTrue($ledger->verify()->intact);
    }
}
