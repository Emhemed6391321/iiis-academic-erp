<?php

namespace Tests\Feature\Safety;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SafetyMigrationsTest extends TestCase
{
    use RefreshDatabase;

    private const FILES = [
        '2026_11_10_000001_extend_system_audit_trails_for_protected_ledger',
        '2026_11_10_000002_add_kind_to_backups_ledger_table',
        '2026_11_10_000003_link_grade_logs_to_audit_ledger',
        '2026_11_10_000004_add_branch_lookup_indexes',
    ];

    private function runMigration(string $name, string $method = 'up'): void
    {
        $migration = require database_path("migrations/{$name}.php");
        $migration->{$method}();
    }

    private function triggers(): array
    {
        return DB::table('sqlite_master')->where('type', 'trigger')->pluck('name')->sort()->values()->all();
    }

    public function test_migrations_are_idempotent_and_add_only_the_documented_objects(): void
    {
        $before = $this->triggers();
        foreach (self::FILES as $f) {
            $this->runMigration($f);
            $this->runMigration($f); // second run must not fail
        }

        foreach (['chain_version', 'chain_seq', 'entity_type', 'entity_id', 'old_values', 'new_values', 'reason', 'request_no', 'approver_id'] as $c) {
            $this->assertTrue(Schema::hasColumn('system_audit_trails', $c), "system_audit_trails.$c");
        }
        $this->assertTrue(Schema::hasColumn('backups_ledger', 'kind'));
        $this->assertTrue(Schema::hasColumn('grade_logs', 'audit_entry_id'));
        $this->assertTrue(Schema::hasIndex('system_audit_trails', 'uq_audit_chain_seq'));
        $this->assertTrue(Schema::hasIndex('system_audit_trails', 'idx_audit_entity'));
        $this->assertTrue(Schema::hasIndex('student_transfers', 'idx_student_transfers_to_branch'));

        $this->assertEqualsCanonicalizing(
            ['trg_audit_no_delete', 'trg_audit_no_update', 'trg_gradelog_no_delete', 'trg_gradelog_no_update'],
            array_values(array_intersect($this->triggers(), ['trg_audit_no_delete', 'trg_audit_no_update', 'trg_gradelog_no_delete', 'trg_gradelog_no_update']))
        );
        $this->assertSame($before, $this->triggers(), 'running twice must not duplicate triggers');
    }

    public function test_existing_rows_survive_and_down_is_a_noop(): void
    {
        DB::table('system_audit_trails')->insert([
            'event_type' => 'LEGACY_TEST', 'description' => 'legacy row', 'ip_address' => '127.0.0.1',
            'payload' => '{"a":1}', 'created_at' => '2026-01-01 10:00:00', 'previous_hash' => str_repeat('0', 64),
            'record_hash' => str_repeat('a', 64),
        ]);
        $sample = fn () => md5(json_encode(DB::table('system_audit_trails')->orderBy('id')->get(['id', 'event_type', 'description', 'record_hash'])));
        $count = DB::table('system_audit_trails')->count();
        $checksum = $sample();

        foreach (self::FILES as $f) {
            $this->runMigration($f);
            $this->runMigration($f, 'down');
        }

        $this->assertSame($count, DB::table('system_audit_trails')->count());
        $this->assertSame($checksum, $sample());
        $this->assertTrue(Schema::hasColumn('system_audit_trails', 'chain_seq'), 'down() must be a no-op');
        $this->assertContains('trg_audit_no_delete', $this->triggers());
    }

    public function test_audit_rows_cannot_be_deleted_or_updated_but_staged_promotion_is_allowed(): void
    {
        DB::table('system_audit_trails')->insert([
            'event_type' => 'T', 'description' => 'd', 'ip_address' => '127.0.0.1', 'created_at' => '2026-01-01 10:00:00',
            'is_offline_staged' => true,
        ]);
        $id = DB::table('system_audit_trails')->value('id');

        $this->expectsTriggerAbort(fn () => DB::table('system_audit_trails')->where('id', $id)->update(['description' => 'x']));
        $this->expectsTriggerAbort(fn () => DB::table('system_audit_trails')->where('id', $id)->delete());

        DB::table('system_audit_trails')->where('id', $id)->update(['is_offline_staged' => false]);
        $this->assertSame(0, (int) DB::table('system_audit_trails')->where('id', $id)->value('is_offline_staged'));
    }

    private function expectsTriggerAbort(\Closure $fn): void
    {
        try {
            $fn();
            $this->fail('trigger did not abort');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertStringContainsString('APPEND_ONLY', $e->getMessage());
        }
    }
}
