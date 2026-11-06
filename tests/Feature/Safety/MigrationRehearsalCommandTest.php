<?php

namespace Tests\Feature\Safety;

use App\Models\Role;
use App\Models\User;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\EnterpriseBackupService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Feature\Safety\Concerns\UsesFileSqlite;
use Tests\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use ZipArchive;

/**
 * Feature 001 US8: iiis:rehearse-migration (FR-031/032, SC-009).
 * Every test runs on throw-away files in the system temp dir; the dev/live database file is never opened.
 */
class MigrationRehearsalCommandTest extends TestCase
{
    use UsesFileSqlite;

    private string $tmp;
    private string $migrationsDir;
    private string $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFileSqlite();
        $this->tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rehearsal_test_' . Str::random(8);
        $this->migrationsDir = $this->tmp . DIRECTORY_SEPARATOR . 'migrations';
        File::ensureDirectoryExists($this->migrationsDir);
        config(['backup.rehearsal.dir' => $this->tmp . DIRECTORY_SEPARATOR . 'work', 'backup.rehearsal.expected_data_migrations' => []]);
        app('migrator')->path($this->migrationsDir);

        DB::statement('create table rehearsal_fixture (id integer primary key autoincrement, label text)');
        DB::table('rehearsal_fixture')->insert([['label' => 'a'], ['label' => 'b'], ['label' => 'c']]);
        $this->source = $this->snapshot('source.sqlite');
    }

    protected function tearDown(): void
    {
        $this->tearDownFileSqlite();
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    /** Consistent snapshot of the test database (the "production copy" fixture). */
    private function snapshot(string $name): string
    {
        $path = $this->tmp . DIRECTORY_SEPARATOR . $name;
        DB::getPdo()->exec("VACUUM INTO '" . str_replace("'", "''", $path) . "'");

        return $path;
    }

    private function migration(string $name, string $up): string
    {
        $file = "{$this->migrationsDir}/{$name}.php";
        file_put_contents($file, "<?php\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Support\\Facades\\DB;\nuse Illuminate\\Support\\Facades\\Schema;\nreturn new class extends Migration {\n    public function up(): void {\n{$up}\n    }\n};\n");

        return $name;
    }

    /** @return array{0:int,1:array<string,mixed>,2:string} exit code, decoded --json report, raw output */
    private function rehearse(array $opts): array
    {
        // A dedicated buffer: the service runs nested Artisan calls (migrate, db:seed) that would replace Artisan::output().
        $buffer = new BufferedOutput();
        $code = Artisan::call('iiis:rehearse-migration', $opts + ['--json' => true], $buffer);
        $out = $buffer->fetch();
        $report = json_decode(trim($out), true) ?: [];

        return [$code, $report, $out];
    }

    private function sqliteHas(string $file, string $table): bool
    {
        $pdo = new \PDO('sqlite:' . $file);

        return (bool) $pdo->query("select count(*) from sqlite_master where type='table' and name='{$table}'")->fetchColumn();
    }

    public function test_pending_migration_runs_only_on_the_copy_and_source_stays_byte_identical(): void
    {
        $name = $this->migration('2099_01_01_000001_rehearsal_add_marker', <<<'PHP'
        Schema::create('rehearsal_marker', fn ($t) => $t->id());
        DB::table('rehearsal_fixture')->insert(['label' => 'grown']);
PHP);
        $hash = hash_file('sha256', $this->source);

        [$code, $r] = $this->rehearse(['--from-file' => $this->source, '--keep' => true]);

        $this->assertSame(0, $code, json_encode($r));
        $this->assertSame($hash, hash_file('sha256', $this->source), 'source must stay byte-identical');
        $this->assertFalse($this->sqliteHas($this->source, 'rehearsal_marker'));
        $this->assertSame([$name], $r['pending_migrations']);
        $this->assertTrue($r['ok']);
        $this->assertSame('ok', $r['integrity']);
        $this->assertSame($r['foreign_key_baseline'], $r['foreign_key_violations']);
        $this->assertTrue($r['audit_chain']['intact']);
        $this->assertSame(3, $r['tables']['rehearsal_fixture']['before']);
        $this->assertSame(4, $r['tables']['rehearsal_fixture']['after']);
        $this->assertSame(1, $r['tables']['rehearsal_fixture']['delta']);
        $this->assertArrayHasKey('started_at', $r);
        $this->assertArrayHasKey('finished_at', $r);
        $this->assertSame([], $r['seeders_run']);
        $this->assertNull($r['failed_migration']);

        $kept = $r['work_dir'] . DIRECTORY_SEPARATOR . 'rehearsal.sqlite';
        $this->assertFileExists($kept);
        $this->assertTrue($this->sqliteHas($kept, 'rehearsal_marker'), 'migration must have run on the copy');
        $this->assertFileExists($r['work_dir'] . DIRECTORY_SEPARATOR . 'report.json');

        // The application database (the "live" one in this test) never saw the migration either.
        $this->assertFalse(DB::table('migrations')->where('migration', $name)->exists());
    }

    public function test_without_keep_the_copy_is_removed_but_the_report_stays(): void
    {
        $this->migration('2099_01_01_000001_rehearsal_add_marker', "        Schema::create('rehearsal_marker', fn (\$t) => \$t->id());");
        [$code, $r] = $this->rehearse(['--from-file' => $this->source]);
        $this->assertSame(0, $code);
        $this->assertFileDoesNotExist($r['work_dir'] . DIRECTORY_SEPARATOR . 'rehearsal.sqlite');
        $this->assertFileExists($r['work_dir'] . DIRECTORY_SEPARATOR . 'report.json');
    }

    public function test_migration_that_deletes_rows_fails_and_names_the_migration(): void
    {
        $name = $this->migration('2099_01_01_000002_rehearsal_deletes_rows', "        DB::table('rehearsal_fixture')->delete();");
        $hash = hash_file('sha256', $this->source);

        [$code, $r, $out] = $this->rehearse(['--from-file' => $this->source]);

        $this->assertSame(1, $code);
        $this->assertFalse($r['ok']);
        $this->assertSame(-3, $r['tables']['rehearsal_fixture']['delta']);
        $this->assertStringContainsString('ROWS_LOST', $r['error']);
        $this->assertSame($name, $r['data_loss_migrations'][0]['migration']);
        $this->assertContains('rehearsal_fixture', $r['data_loss_migrations'][0]['tables']);
        $this->assertSame($hash, hash_file('sha256', $this->source));
    }

    public function test_reviewed_row_deletion_is_allowed_only_for_that_migration_and_table(): void
    {
        $reviewed = $this->migration('2099_01_01_000002_rehearsal_reviewed_delete', "        DB::table('rehearsal_fixture')->where('id', 1)->delete();");
        config(['backup.rehearsal.reviewed_row_deletions' => [$reviewed => ['tables' => ['rehearsal_fixture'], 'reason' => 'test']]]);

        [$code, $r] = $this->rehearse(['--from-file' => $this->source]);
        $this->assertSame(0, $code, 'a reviewed deletion must not fail the rehearsal');
        $this->assertTrue($r['ok']);
        $this->assertSame([$reviewed], array_column($r['reviewed_row_deletions'] ?? [], 'migration'));
    }

    public function test_unreviewed_deletion_still_fails_even_when_another_migration_is_reviewed(): void
    {
        $reviewed = $this->migration('2099_01_01_000002_rehearsal_reviewed_delete', "        DB::table('rehearsal_fixture')->where('id', 1)->delete();");
        $rogue = $this->migration('2099_01_01_000003_rehearsal_rogue_delete', "        DB::table('rehearsal_fixture')->where('id', 2)->delete();");
        config(['backup.rehearsal.reviewed_row_deletions' => [$reviewed => ['tables' => ['rehearsal_fixture'], 'reason' => 'test']]]);

        [$code, $r] = $this->rehearse(['--from-file' => $this->source]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString($rogue, $r['error']);
        $this->assertStringNotContainsString($reviewed, $r['error']);
    }

    public function test_migration_exception_names_the_failing_migration(): void
    {
        $this->migration('2099_01_01_000001_rehearsal_ok', "        Schema::create('rehearsal_marker', fn (\$t) => \$t->id());");
        $bad = $this->migration('2099_01_01_000002_rehearsal_boom', "        throw new \\RuntimeException('boom from test');");
        $hash = hash_file('sha256', $this->source);

        [$code, $r] = $this->rehearse(['--from-file' => $this->source]);

        $this->assertSame(1, $code);
        $this->assertFalse($r['ok']);
        $this->assertSame($bad, $r['failed_migration']);
        $this->assertStringContainsString('boom from test', $r['error']);
        $this->assertSame($hash, hash_file('sha256', $this->source));
    }

    public function test_expected_data_migrations_growth_is_flagged_and_allowed(): void
    {
        config(['backup.rehearsal.expected_data_migrations' => ['rehearsal_fixture']]);
        $this->migration('2099_01_01_000001_rehearsal_grow', "        DB::table('rehearsal_fixture')->insert(['label' => 'x']);");
        [$code, $r] = $this->rehearse(['--from-file' => $this->source]);
        $this->assertSame(0, $code);
        $this->assertTrue($r['tables']['rehearsal_fixture']['expected_growth']);
        $this->assertFalse($r['tables']['users']['expected_growth']);
    }

    public function test_nothing_to_rehearse_exits_zero(): void
    {
        [$code, $r] = $this->rehearse(['--from-file' => $this->source]);
        $this->assertSame(0, $code);
        $this->assertTrue($r['ok']);
        $this->assertSame([], $r['pending_migrations']);
        $this->assertSame('NOTHING_TO_REHEARSE', $r['message']);

        $buffer = new BufferedOutput();
        Artisan::call('iiis:rehearse-migration', ['--from-file' => $this->source], $buffer);
        $this->assertStringContainsString('لا توجد ترحيلات معلّقة', $buffer->fetch());
    }

    public function test_broken_audit_chain_in_the_copy_fails_the_rehearsal(): void
    {
        $role = Role::firstOrCreate(['name' => 'super_admin'], ['display_name' => 'مدير عام', 'scope_type' => 'GLOBAL_SCOPE']);
        $this->actingAs(User::factory()->create(['role_id' => $role->id]));
        app(AuditLedger::class)->record(new AuditRecord('DELETION_BLOCKED', description: 'one'));
        app(AuditLedger::class)->record(new AuditRecord('DELETION_BLOCKED', description: 'two'));
        $tampered = $this->snapshot('tampered.sqlite');

        $pdo = new \PDO('sqlite:' . $tampered);
        foreach ($pdo->query("select name from sqlite_master where type='trigger' and tbl_name='system_audit_trails'")->fetchAll(\PDO::FETCH_COLUMN) as $trigger) {
            $pdo->exec("drop trigger {$trigger}");
        }
        $pdo->exec("update system_audit_trails set description = 'edited' where chain_seq = 1");
        $pdo = null;

        $this->migration('2099_01_01_000001_rehearsal_add_marker', "        Schema::create('rehearsal_marker', fn (\$t) => \$t->id());");
        [$code, $r] = $this->rehearse(['--from-file' => $tampered]);

        $this->assertSame(1, $code);
        $this->assertFalse($r['audit_chain']['intact']);
        $this->assertGreaterThan(0, $r['audit_chain']['count']);
        $this->assertStringContainsString('AUDIT_CHAIN_BROKEN', $r['error']);
    }

    public function test_with_seeders_runs_the_deploy_seeders_on_the_copy_only(): void
    {
        $this->migration('2099_01_01_000001_rehearsal_add_marker', "        Schema::create('rehearsal_marker', fn (\$t) => \$t->id());");
        $hash = hash_file('sha256', $this->source);

        [$code, $r] = $this->rehearse(['--from-file' => $this->source, '--with-seeders' => true]);

        $this->assertSame(0, $code, json_encode($r));
        $this->assertSame(['SystemChangelogSeeder', 'OfficialSignatoriesSeeder'], $r['seeders_run']);
        $this->assertSame($hash, hash_file('sha256', $this->source));
        $this->assertSame(0, DB::table('system_changelogs')->count(), 'seeders must not touch the application database');
    }

    public function test_live_copy_never_changes_the_live_database_file(): void
    {
        $this->migration('2099_01_01_000001_rehearsal_add_marker', "        Schema::create('rehearsal_marker', fn (\$t) => \$t->id());");
        DB::select('PRAGMA wal_checkpoint(TRUNCATE)');
        $live = config('database.connections.sqlite.database');
        $hash = hash_file('sha256', $live);

        [$code, $r] = $this->rehearse(['--live-copy' => true, '--keep' => true]);

        $this->assertSame(0, $code, json_encode($r));
        $this->assertSame('live-copy', $r['source']);
        $this->assertNotSame(realpath($live), realpath($r['work_dir'] . DIRECTORY_SEPARATOR . 'rehearsal.sqlite'));
        $this->assertSame($hash, hash_file('sha256', $live), 'live database must stay byte-identical');
        $this->assertFalse($this->sqliteHas($live, 'rehearsal_marker'));
        $this->assertTrue($this->sqliteHas($r['work_dir'] . DIRECTORY_SEPARATOR . 'rehearsal.sqlite', 'rehearsal_marker'));
    }

    public function test_exactly_one_source_is_required(): void
    {
        [$none] = $this->rehearse([]);
        $this->assertSame(1, $none);
        [$two] = $this->rehearse(['--from-file' => $this->source, '--live-copy' => true]);
        $this->assertSame(1, $two);
    }

    public function test_missing_source_file_fails_cleanly(): void
    {
        [$code, $r] = $this->rehearse(['--from-file' => $this->tmp . '/nope.sqlite']);
        $this->assertSame(1, $code);
        $this->assertFalse($r['ok']);
    }

    public function test_latest_predeploy_picks_the_newest_snapshot(): void
    {
        $dir = $this->tmp . DIRECTORY_SEPARATOR . 'predeploy';
        File::ensureDirectoryExists($dir);
        config(['backup.predeploy.dir' => $dir]);
        copy($this->source, $dir . '/predeploy_20260101_000000.sqlite');
        copy($this->source, $dir . '/predeploy_20260202_000000.sqlite');
        $this->migration('2099_01_01_000001_rehearsal_add_marker', "        Schema::create('rehearsal_marker', fn (\$t) => \$t->id());");

        [$code, $r] = $this->rehearse(['--latest-predeploy' => true]);

        $this->assertSame(0, $code);
        $this->assertStringEndsWith('predeploy_20260202_000000.sqlite', $r['source']);
    }

    public function test_encrypted_backup_is_decrypted_to_a_copy(): void
    {
        $stage = $this->tmp . DIRECTORY_SEPARATOR . 'enc';
        File::ensureDirectoryExists($stage . '/database');
        copy($this->source, $stage . '/database/db.sqlite');
        file_put_contents($stage . '/manifest.json', json_encode(['database' => ['file_name' => 'db.sqlite']]));
        $zip = new ZipArchive();
        $zip->open($stage . '/payload.zip', ZipArchive::CREATE);
        $zip->addFile($stage . '/manifest.json', 'manifest.json');
        $zip->addFile($stage . '/database/db.sqlite', 'database/db.sqlite');
        $zip->close();
        $enc = $this->tmp . DIRECTORY_SEPARATOR . 'backup.enc';
        $m = new \ReflectionMethod(EnterpriseBackupService::class, 'encryptFile');
        $m->setAccessible(true);
        $m->invoke(null, $stage . '/payload.zip', $enc);

        $this->migration('2099_01_01_000001_rehearsal_add_marker', "        Schema::create('rehearsal_marker', fn (\$t) => \$t->id());");
        [$code, $r] = $this->rehearse(['--from-file' => $enc]);

        $this->assertSame(0, $code, json_encode($r));
        $this->assertSame(['2099_01_01_000001_rehearsal_add_marker'], $r['pending_migrations']);
    }

    public function test_command_source_never_opens_the_dev_database_file(): void
    {
        $src = file_get_contents(base_path('app/Services/Backup/MigrationRehearsalService.php'));
        $this->assertStringContainsString('assertNotLive', $src);
        $this->assertStringNotContainsString("database_path('database.sqlite'), 'w", $src);
    }
}
