<?php

namespace Tests\Feature\Safety;

use App\Models\BackupLedger;
use App\Models\Role;
use App\Models\User;
use App\Services\EnterpriseBackupService;
use App\Services\LoginSecurityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The four must-fix items of the December 2026 audit. */
class AuditMustFixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\AcademicSystemSeeder::class);
    }

    private function superAdmin(): User
    {
        $role = Role::firstOrCreate(['name' => 'super_admin'], ['display_name' => 'مدير النظام الرئيسي', 'is_global' => true]);

        return User::factory()->create(['role_id' => $role->id]);
    }

    public function test_failed_logins_from_one_address_do_not_lock_the_account_on_another(): void
    {
        $security = app(LoginSecurityService::class);
        for ($i = 0; $i < 12; $i++) {
            $security->recordFailedAttempt('gm@iiis.ly', '203.0.113.9');
        }

        $this->assertTrue($security->checkLockout('gm@iiis.ly', '203.0.113.9')['is_locked'], 'the attacking address is locked');
        $this->assertFalse($security->checkLockout('gm@iiis.ly', '198.51.100.20')['is_locked'], 'the real user on another address is not');
    }

    public function test_branch_photo_takes_its_extension_from_the_content_not_the_name(): void
    {
        Storage::fake('public');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg=='); // 1x1 PNG
        $file = UploadedFile::fake()->createWithContent('page.html', $png)->mimeType('image/png'); // what content detection reports for a real upload

        $this->actingAs($this->superAdmin())->postJson('/api/v1/branches/1/photos', ['photo' => $file])->assertSuccessful();

        $stored = Storage::disk('public')->allFiles('branches/1');
        $this->assertCount(1, $stored);
        $this->assertStringEndsWith('.png', $stored[0]);
    }

    public function test_restore_refuses_a_backup_without_the_database_file_and_leaves_the_database_alone(): void
    {
        $ledger = EnterpriseBackupService::createBackup('manual', $this->superAdmin()->id); // in-memory test DB: only a .sql placeholder, no .sqlite file
        $db = tempnam(sys_get_temp_dir(), 'livedb');
        file_put_contents($db, 'live');
        config(['database.connections.sqlite.database' => $db]);

        try {
            EnterpriseBackupService::restoreBackup($ledger->id);
            $this->fail('a restore without the database file must not succeed');
        } catch (\Exception $e) {
            $this->assertStringContainsString('ملف قاعدة البيانات غير موجود', $e->getMessage());
        } finally {
            config(['database.connections.sqlite.database' => ':memory:']);
        }
        $this->assertSame('live', file_get_contents($db));
        @unlink($db);
    }

    public function test_a_retention_failure_does_not_mark_the_new_backup_failed(): void
    {
        BackupLedger::create([
            'disk' => 'local', 'file_name' => 'OLD.enc', 'file_path' => 'backups/encrypted/OLD.enc', 'file_size_bytes' => 1,
            'sha256_checksum' => hash('sha256', 'x'), 'type' => 'manual', 'status' => 'failed', 'is_encrypted' => true,
            'encryption_algorithm' => 'AES-256-CBC', 'database_driver' => 'sqlite',
        ])->forceFill(['created_at' => now()->subDays(2)])->save();
        BackupLedger::deleting(fn () => throw new \RuntimeException('retention broke'));

        $ledger = EnterpriseBackupService::createBackup('manual', $this->superAdmin()->id);

        $this->assertSame('completed', $ledger->fresh()->status);
    }
}
