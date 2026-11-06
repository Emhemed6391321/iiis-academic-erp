<?php

namespace Tests\Feature\Safety;

use App\Models\BackupLedger;
use App\Support\SecureVaultPaths;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Safety\Concerns\UsesFileSqlite;
use Tests\TestCase;

/** Feature 001 US1: verified snapshot before every deploy (FR-001..004). */
class PredeployBackupCommandTest extends TestCase
{
    use UsesFileSqlite;

    private string $dir;
    private string $marker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFileSqlite();
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'predeploy_' . Str::random(8);
        $this->marker = '__predeploy_test_' . Str::random(6);
        config(['backup.predeploy.dir' => $this->dir, 'backup.predeploy.keep' => 5, 'backup.predeploy.min_free_ratio' => 2.0]);
        DB::table('roles')->insert(['name' => 'r_' . Str::random(4), 'display_name' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        foreach ([SecureVaultPaths::primary(), SecureVaultPaths::legacy()] as $root) {
            File::deleteDirectory("{$root}/{$this->marker}");
        }
        foreach (['primary', 'legacy'] as $r) {
            File::deleteDirectory(SecureVaultPaths::mirror() . "/{$r}/{$this->marker}");
        }
        $this->tearDownFileSqlite();
        parent::tearDown();
    }

    private function run_(array $opts = []): int
    {
        return Artisan::call('iiis:predeploy-backup', $opts);
    }

    private function snapshots(): array
    {
        $found = glob($this->dir . DIRECTORY_SEPARATOR . 'predeploy_*.sqlite') ?: [];
        sort($found);

        return $found;
    }

    public function test_snapshot_is_consistent_checksummed_and_recorded_in_ledger(): void
    {
        $this->assertSame(0, $this->run_(['--release' => 'v-test']), Artisan::output());
        $snaps = $this->snapshots();
        $this->assertCount(1, $snaps);
        $snap = $snaps[0];

        $pdo = new \PDO('sqlite:' . $snap);
        $this->assertSame('ok', $pdo->query('PRAGMA integrity_check')->fetchColumn());
        // the snapshot holds exactly the live roles (the test's own role + the one migration 2026_11_12_000003 creates)
        $this->assertSame(\Illuminate\Support\Facades\DB::table('roles')->count(), (int) $pdo->query('select count(*) from roles')->fetchColumn());

        $manifest = json_decode(file_get_contents($snap . '.manifest.json'), true);
        $this->assertSame(hash_file('sha256', $snap), $manifest['db_sha256']);
        $this->assertSame('v-test', $manifest['release']);
        $this->assertSame('ok', $manifest['integrity']);

        $row = BackupLedger::where('kind', 'PREDEPLOY')->first();
        $this->assertNotNull($row);
        $this->assertSame('manual', $row->type);
        $this->assertSame('completed', $row->status);
        $this->assertSame(str_replace(chr(92), '/', $snap), str_replace(chr(92), '/', $row->file_path));
        $this->assertTrue($row->verifyIntegrity()['valid']);
    }

    public function test_vault_files_are_mirrored_not_rearchived_and_rerun_is_idempotent(): void
    {
        $relative = "secure_vault/{$this->marker}/branch_1/" . Str::uuid() . '.pdf.enc';
        Storage::disk('local')->put($relative, 'vault-bytes');

        $this->assertSame(0, $this->run_(), Artisan::output());
        $mirrored = SecureVaultPaths::mirror() . '/primary/' . substr($relative, strlen('secure_vault/'));
        $this->assertFileExists($mirrored);
        $this->assertSame('vault-bytes', file_get_contents($mirrored));
        $m1 = json_decode(file_get_contents($this->snapshots()[0] . '.manifest.json'), true);
        $this->assertGreaterThanOrEqual(1, $m1['vault_files']);
        $this->assertSame([], glob($this->dir . '/*.zip*'), 'files must not be re-archived');

        sleep(1); // distinct timestamp
        $this->assertSame(0, $this->run_(), Artisan::output());
        $this->assertCount(2, $this->snapshots());
        $this->assertSame('vault-bytes', file_get_contents($mirrored));
        $this->assertCount(2, BackupLedger::where('kind', 'PREDEPLOY')->get());
        $this->assertSame([], glob(dirname($mirrored) . '/*.prev_*'), 'unchanged files must not be re-copied');
    }

    public function test_db_only_skips_files_and_is_flagged_in_manifest(): void
    {
        $this->assertSame(0, $this->run_(['--db-only' => true]), Artisan::output());
        $m = json_decode(file_get_contents($this->snapshots()[0] . '.manifest.json'), true);
        $this->assertTrue($m['db_only']);
    }

    public function test_low_free_space_aborts_with_arabic_message_and_leaves_nothing(): void
    {
        config(['backup.predeploy.min_free_ratio' => 1.0e15]);
        $this->assertSame(1, $this->run_());
        $this->assertStringContainsString('مساحة', Artisan::output());
        $this->assertSame([], $this->snapshots());
        $this->assertSame([], glob($this->dir . '/*.part*') ?: []);
    }

    public function test_unwritable_target_dir_fails(): void
    {
        $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'notadir_' . Str::random(6);
        file_put_contents($file, 'x');
        config(['backup.predeploy.dir' => $file . '/sub']);
        $this->assertSame(1, $this->run_());
        @unlink($file);
    }

    public function test_retention_prunes_only_old_predeploy_snapshots_and_never_nightly_or_mirror(): void
    {
        File::ensureDirectoryExists($this->dir);
        for ($i = 1; $i <= 9; $i++) {
            $f = $this->dir . "/predeploy_2026010{$i}_000000.sqlite";
            file_put_contents($f, "old{$i}");
            file_put_contents($f . '.manifest.json', '{}');
        }
        $other = $this->dir . '/unrelated.txt';
        file_put_contents($other, 'keep me');

        $nightlyRel = 'backups/encrypted/nightly_test_' . Str::random(5) . '.enc';
        $nightlyAbs = storage_path('app/' . $nightlyRel);
        File::ensureDirectoryExists(dirname($nightlyAbs));
        file_put_contents($nightlyAbs, 'nightly');
        $mirrorFile = SecureVaultPaths::mirror() . "/primary/{$this->marker}/keep.enc";
        File::ensureDirectoryExists(dirname($mirrorFile));
        file_put_contents($mirrorFile, 'mirror');
        BackupLedger::create(['file_name' => 'n.enc', 'file_path' => $nightlyRel, 'sha256_checksum' => 'x', 'type' => 'scheduled', 'status' => 'completed']);

        $this->assertSame(0, $this->run_(['--db-only' => true]), Artisan::output());

        $left = $this->snapshots();
        $this->assertCount(5, $left);
        $this->assertFileDoesNotExist($this->dir . '/predeploy_20260101_000000.sqlite.manifest.json');
        $this->assertFileExists($other);
        $this->assertFileExists($nightlyAbs);
        $this->assertFileExists($mirrorFile);
        $this->assertSame(1, BackupLedger::whereNull('kind')->count());
        // the newest (just created) snapshot survives
        $this->assertSame(1, BackupLedger::where('kind', 'PREDEPLOY')->count());
        $this->assertTrue(BackupLedger::where('kind', 'PREDEPLOY')->first()->verifyIntegrity()['valid']);
        @unlink($nightlyAbs);
    }

    public function test_no_prune_keeps_everything_and_keep_floor_is_five(): void
    {
        File::ensureDirectoryExists($this->dir);
        for ($i = 1; $i <= 8; $i++) {
            file_put_contents($this->dir . "/predeploy_2026010{$i}_000000.sqlite", 'o');
        }
        $this->assertSame(0, $this->run_(['--db-only' => true, '--no-prune' => true]));
        $this->assertCount(9, $this->snapshots());

        config(['backup.predeploy.keep' => 1]); // below floor
        sleep(1);
        $this->assertSame(0, $this->run_(['--db-only' => true]));
        $this->assertGreaterThanOrEqual(5, count($this->snapshots()));
    }

    public function test_scheduled_retention_ignores_predeploy_rows(): void
    {
        $this->run_(['--db-only' => true]);
        BackupLedger::where('kind', 'PREDEPLOY')->update(['created_at' => now()->subDays(60)]);
        \App\Services\EnterpriseBackupService::applyRetentionPolicy();
        $this->assertSame(1, BackupLedger::where('kind', 'PREDEPLOY')->count());
        $this->assertCount(1, $this->snapshots());
    }

    public function test_first_deploy_before_kind_column_exists_still_snapshots_without_ledger_row(): void
    {
        Schema::table('backups_ledger', fn ($t) => $t->dropIndex('idx_backups_ledger_kind'));
        Schema::table('backups_ledger', fn ($t) => $t->dropColumn('kind'));
        $this->assertSame(0, $this->run_(['--db-only' => true]), Artisan::output());
        $this->assertCount(1, $this->snapshots());
        $this->assertSame(0, DB::table('backups_ledger')->count());
    }

    public function test_json_output(): void
    {
        $this->assertSame(0, $this->run_(['--db-only' => true, '--json' => true]));
        $j = json_decode(trim(Artisan::output()), true);
        $this->assertTrue($j['ok']);
        $this->assertSame('ok', $j['integrity']);
        $this->assertArrayHasKey('db_file', $j);
        $this->assertArrayHasKey('pruned', $j);
    }
}
