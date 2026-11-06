<?php

namespace Tests\Feature\Safety;

use App\Models\Student;
use App\Services\SecureFileVaultService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Safety\Concerns\BuildsBranchIsolationFixtures;
use Tests\TestCase;

/** US7 / FR-029: legacy public files are copied (never moved or deleted) into the vault, resumably and verifiably. */
class LegacyVaultMigrationTest extends TestCase
{
    use RefreshDatabase, BuildsBranchIsolationFixtures;

    private const PNG = "\x89PNG\r\n\x1a\n" . 'legacy-photo-bytes';
    private const PDF = "%PDF-1.4\nlegacy medical\n%%EOF";

    private string $csvDir;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        $this->csvDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'iiis_vm_' . uniqid();
        config(['vault.migration_dir' => $this->csvDir]);
        $this->bootBranchFixtures();

        Storage::disk('public')->put('students/photos/a.png', self::PNG);
        Storage::disk('public')->put('students/signatures/a.png', self::PNG . 'sig');
        Storage::disk('public')->put('students/medical_reports/a.pdf', self::PDF);
        Storage::disk('public')->put('students/photos/b.png', self::PNG . 'b');
        $this->studentA->forceFill([
            'profile_photo_path' => 'students/photos/a.png',
            'digital_signature_path' => 'students/signatures/a.png',
            'medical_report_path' => 'students/medical_reports/a.pdf',
        ])->save();
        $this->studentB->forceFill(['profile_photo_path' => '/storage/students/photos/b.png'])->save();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->csvDir);
        parent::tearDown();
    }

    private function cols(Student $s): array
    {
        $r = DB::table('students')->where('id', $s->id)->first(['profile_photo_path', 'digital_signature_path', 'medical_report_path']);

        return (array) $r;
    }

    private function latestCsv(): ?string
    {
        $files = File::isDirectory($this->csvDir) ? File::files($this->csvDir) : [];

        return $files ? $files[array_key_last($files)]->getPathname() : null;
    }

    public function test_default_run_is_a_dry_run_and_changes_nothing(): void
    {
        $before = [$this->cols($this->studentA), $this->cols($this->studentB)];
        $this->assertSame(0, Artisan::call('iiis:vault-migrate-legacy'));
        $this->assertSame($before, [$this->cols($this->studentA), $this->cols($this->studentB)]);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertNull($this->latestCsv());
        $this->assertSame(0, DB::table('system_audit_trails')->where('event_type', 'LEGACY_FILES_MIGRATED')->count());
        $this->assertStringContainsString('4', Artisan::output());

        $this->assertSame(0, Artisan::call('iiis:vault-migrate-legacy', ['--dry-run' => true, '--apply' => true]));
        $this->assertSame([], Storage::disk('local')->allFiles(), 'an explicit --dry-run wins over --apply');
    }

    public function test_apply_copies_verifies_hash_writes_csv_and_keeps_originals(): void
    {
        $this->assertSame(0, Artisan::call('iiis:vault-migrate-legacy', ['--apply' => true]));

        $a = $this->cols($this->studentA);
        $this->assertStringStartsWith("secure_vault/students/photos/branch_{$this->branchA->id}/", $a['profile_photo_path']);
        $this->assertStringStartsWith('secure_vault/students/signatures/', $a['digital_signature_path']);
        $this->assertStringStartsWith('secure_vault/students/medical/', $a['medical_report_path']);
        $b = $this->cols($this->studentB);
        $this->assertStringStartsWith("secure_vault/students/photos/branch_{$this->branchB->id}/", $b['profile_photo_path']);

        $vault = app(SecureFileVaultService::class);
        $this->assertSame(self::PNG, $vault->retrieveDecrypted($a['profile_photo_path']));
        $this->assertSame(self::PDF, $vault->retrieveDecrypted($a['medical_report_path']));

        foreach (['students/photos/a.png', 'students/signatures/a.png', 'students/medical_reports/a.pdf', 'students/photos/b.png'] as $orig) {
            Storage::disk('public')->assertExists($orig);
        }

        $csv = $this->latestCsv();
        $this->assertNotNull($csv);
        $rows = array_map('str_getcsv', file($csv, FILE_IGNORE_NEW_LINES));
        $this->assertSame(['student_id', 'column', 'old_path', 'new_path', 'sha256', 'status'], $rows[0]);
        $this->assertCount(5, $rows);
        $this->assertSame(hash('sha256', self::PNG), collect($rows)->firstWhere(2, 'students/photos/a.png')[4]);

        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'LEGACY_FILES_MIGRATED')->count());
    }

    public function test_run_is_resumable_idempotent_and_chunked(): void
    {
        Artisan::call('iiis:vault-migrate-legacy', ['--apply' => true, '--limit' => 1]);
        $this->assertStringStartsWith('secure_vault/', $this->cols($this->studentA)['profile_photo_path']);
        $this->assertSame('students/photos/b.png', ltrim(str_replace('/storage/', '', $this->cols($this->studentB)['profile_photo_path']), '/'));

        Artisan::call('iiis:vault-migrate-legacy', ['--apply' => true, '--limit' => 1]);
        $this->assertStringStartsWith('secure_vault/', $this->cols($this->studentB)['profile_photo_path']);

        $files = count(Storage::disk('local')->allFiles());
        $this->assertSame(0, Artisan::call('iiis:vault-migrate-legacy', ['--apply' => true]));
        $this->assertCount($files, Storage::disk('local')->allFiles(), 'a third run must not copy anything again');
        $this->assertSame(2, DB::table('system_audit_trails')->where('event_type', 'LEGACY_FILES_MIGRATED')->count(), 'one ledger row per non-empty batch');
    }

    public function test_missing_original_fails_with_exit_1_and_rest_still_processed(): void
    {
        Storage::disk('public')->delete('students/signatures/a.png');
        $this->assertSame(1, Artisan::call('iiis:vault-migrate-legacy', ['--apply' => true]));

        $a = $this->cols($this->studentA);
        $this->assertSame('students/signatures/a.png', $a['digital_signature_path'], 'failed file keeps its old path');
        $this->assertStringStartsWith('secure_vault/', $a['profile_photo_path']);
        $this->assertStringStartsWith('secure_vault/', $this->cols($this->studentB)['profile_photo_path']);
        $this->assertStringContainsString('FAILED', file_get_contents($this->latestCsv()));
    }

    public function test_rollback_restores_column_values_and_keeps_files(): void
    {
        $orig = [$this->cols($this->studentA), $this->cols($this->studentB)];
        Artisan::call('iiis:vault-migrate-legacy', ['--apply' => true]);
        $csv = $this->latestCsv();
        $vaultFiles = Storage::disk('local')->allFiles();

        $this->assertSame(0, Artisan::call('iiis:vault-migrate-legacy', ['--rollback' => $csv]));
        $this->assertSame($orig, [$this->cols($this->studentA), $this->cols($this->studentB)]);
        $this->assertSame($vaultFiles, Storage::disk('local')->allFiles());
        Storage::disk('public')->assertExists('students/photos/a.png');
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'LEGACY_FILES_MIGRATION_ROLLED_BACK')->count());
    }

    public function test_finalize_is_deferred_and_never_deletes_anything(): void
    {
        Artisan::call('iiis:vault-migrate-legacy', ['--apply' => true]);
        $csv = $this->latestCsv();
        $publicBefore = Storage::disk('public')->allFiles();
        $vaultBefore = Storage::disk('local')->allFiles();

        $this->assertSame(1, Artisan::call('iiis:vault-migrate-legacy', ['--finalize' => $csv]));
        $this->assertStringContainsString('deferred, requires explicit approval', Artisan::output());
        $this->assertSame($publicBefore, Storage::disk('public')->allFiles());
        $this->assertSame($vaultBefore, Storage::disk('local')->allFiles());
    }

    public function test_migrated_files_are_still_viewable_through_the_vault_route(): void
    {
        Artisan::call('iiis:vault-migrate-legacy', ['--apply' => true]);
        $url = $this->studentA->fresh()->profile_photo_url;
        $this->assertStringContainsString('/secure-vault/download', $url);
        $this->actingAs($this->managerA)->get($url)->assertOk();
        $this->actingAs($this->managerB)->get($url)->assertStatus(403);
    }

    public function test_unmigrated_student_remains_viewable_at_old_public_path(): void
    {
        Artisan::call('iiis:vault-migrate-legacy', ['--apply' => true, '--limit' => 1]);
        $this->assertSame('/storage/students/photos/b.png', $this->studentB->fresh()->profile_photo_url);
    }

    public function test_from_id_cursor_steps_past_a_failing_student(): void
    {
        Storage::disk('public')->delete(['students/photos/a.png', 'students/signatures/a.png', 'students/medical_reports/a.pdf']);
        $this->assertSame(1, Artisan::call('iiis:vault-migrate-legacy', ['--apply' => true, '--limit' => 1]));
        $this->assertSame('students/photos/b.png', ltrim(str_replace('/storage/', '', $this->cols($this->studentB)['profile_photo_path']), '/'));
        $this->assertSame(0, Artisan::call('iiis:vault-migrate-legacy', ['--apply' => true, '--limit' => 1, '--from-id' => $this->studentA->id]));
        $this->assertStringStartsWith('secure_vault/', $this->cols($this->studentB)['profile_photo_path']);
    }

    public function test_new_vault_files_are_picked_up_by_the_nightly_mirror_manifest(): void
    {
        $mirror = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'iiis_mirror_' . uniqid();
        config(['vault.mirror_path' => $mirror]);
        try {
            Artisan::call('iiis:vault-migrate-legacy', ['--apply' => true]);
            $path = $this->cols($this->studentA)['profile_photo_path'];
            $manifest = \App\Services\EnterpriseBackupService::syncVaultMirror();
            $listed = array_column($manifest['files'], 'path');
            $this->assertContains(substr($path, strlen('secure_vault/')), $listed);
            $this->assertFileExists($mirror . '/primary/' . substr($path, strlen('secure_vault/')));
        } finally {
            File::deleteDirectory($mirror);
        }
    }
}
