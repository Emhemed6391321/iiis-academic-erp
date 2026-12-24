<?php

namespace Tests\Feature\Safety;

use App\Models\Role;
use App\Models\User;
use App\Services\Backup\FullBackupArchive;
use App\Services\EnterpriseBackupService;
use App\Support\SecureVaultPaths;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PharData;
use Tests\TestCase;

/** 2.31.0: the general manager downloads the database and every student document as one file that can resume. */
class FullBackupDownloadTest extends TestCase
{
    use RefreshDatabase;

    private string $storage;

    private string $extracted;

    protected function setUp(): void
    {
        parent::setUp();
        // a storage folder of its own: a backup hashes and copies everything in the real one
        $this->storage = sys_get_temp_dir() . '/iiis_full_backup_' . uniqid();
        $this->app->useStoragePath($this->storage);
        config(['filesystems.disks.local.root' => "{$this->storage}/app/private", 'vault.mirror_path' => null]);
        Storage::forgetDisk('local');
        $this->extracted = "{$this->storage}/extracted";
        File::makeDirectory($this->extracted, 0750, true);
        $this->seed(\Database\Seeders\AcademicSystemSeeder::class);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    private function user(string $role, bool $global = true): User
    {
        $role = Role::firstOrCreate(['name' => $role], ['display_name' => $role, 'is_global' => $global]);

        return User::factory()->create(['role_id' => $role->id]);
    }

    private function putVaultFile(string $path, string $content): string
    {
        Storage::disk('local')->put("secure_vault/students/{$path}", $content);

        return "students/{$path}";
    }

    public function test_the_archive_opens_and_holds_the_backup_and_every_document(): void
    {
        $documents = [
            $this->putVaultFile('a.enc', 'short') => 'short',
            $this->putVaultFile('block.enc', str_repeat('b', 512)) => str_repeat('b', 512),
            $this->putVaultFile('empty.enc', '') => '',
            $this->putVaultFile(str_repeat('folder/', 10) . Str::uuid() . '.pdf.enc', $big = random_bytes(1500000)) => $big,
        ];
        $admin = $this->user('super_admin');
        $id = $this->actingAs($admin)->postJson('/api/v1/backups/manual?sync=1')->assertStatus(201)->json('data.id');
        $this->assertTrue($this->getJson('/api/v1/backups')->json('data.0.has_full'));

        $response = $this->get("/api/v1/backups/{$id}/full")->assertStatus(200);
        $tar = $response->streamedContent();
        $this->assertSame((string) strlen($tar), $response->headers->get('Content-Length'));
        File::put("{$this->extracted}/full.tar", $tar);
        (new PharData("{$this->extracted}/full.tar"))->extractTo($this->extracted);

        foreach ($documents as $path => $content) {
            $this->assertSame($content, File::get("{$this->extracted}/vault_mirror/primary/{$path}"));
        }
        $ledger = \App\Models\BackupLedger::findOrFail($id);
        $this->assertTrue(EnterpriseBackupService::decryptFile("{$this->extracted}/encrypted/{$ledger->file_name}", "{$this->extracted}/payload.zip"));
        $this->assertDatabaseHas('system_audit_trails', ['event_type' => 'BACKUP_FULL_DOWNLOADED']);

        // a cut download resumes from any byte and ends up identical
        foreach ([1, 511, 512, 100000, strlen($tar) - 700, strlen($tar) - 1] as $from) {
            $part = $this->get("/api/v1/backups/{$id}/full", ['Range' => "bytes={$from}-", 'If-Range' => $response->headers->get('ETag')])->assertStatus(206);
            $this->assertTrue(substr($tar, $from) === $part->streamedContent(), "resume from {$from}");
        }
        $part = $this->get("/api/v1/backups/{$id}/full", ['Range' => 'bytes=300-900'])->assertStatus(206);
        $this->assertTrue(substr($tar, 300, 601) === $part->streamedContent());
        $this->assertSame('bytes 300-900/' . strlen($tar), $part->headers->get('Content-Range'));
        $this->get("/api/v1/backups/{$id}/full", ['Range' => 'bytes=0-', 'If-Range' => '"another"'])->assertStatus(200);
        $this->get("/api/v1/backups/{$id}/full", ['Range' => 'bytes=' . strlen($tar) . '-'])->assertStatus(416);

        $this->deleteJson("/api/v1/backups/{$id}")->assertOk();
        $this->assertFileDoesNotExist(FullBackupArchive::listPath(storage_path('app/' . $ledger->file_path)));
    }

    public function test_a_copy_with_a_missing_document_is_refused_not_handed_out_incomplete(): void
    {
        $path = $this->putVaultFile('gone.enc', 'content');
        $ledger = EnterpriseBackupService::createBackup('manual', null);
        File::delete(SecureVaultPaths::mirror() . "/primary/{$path}");

        $this->actingAs($this->user('super_admin'))->getJson("/api/v1/backups/{$ledger->id}/full")->assertStatus(422);
    }

    public function test_only_the_general_manager_downloads_it(): void
    {
        $ledger = EnterpriseBackupService::createBackup('manual', null);
        $this->getJson("/api/v1/backups/{$ledger->id}/full")->assertStatus(401);
        foreach (['hq_full_backup_test' => true, 'branch_user' => false] as $role => $global) {
            $user = $this->user($role, $global);
            $user->role->permissions()->syncWithoutDetaching(\App\Models\Permission::firstOrCreate(['code' => 'backups.manage'], ['display_name' => 'backups', 'module' => 'system'])->id);
            $this->actingAs($user)->getJson("/api/v1/backups/{$ledger->id}/full")->assertStatus(403);
        }
    }
}
