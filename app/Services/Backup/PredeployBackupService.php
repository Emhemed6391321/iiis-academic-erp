<?php

namespace App\Services\Backup;

use App\Models\BackupLedger;
use App\Models\SystemAuditTrail;
use App\Services\EnterpriseBackupService;
use App\Support\SecureVaultPaths;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Verified snapshot taken right before a deploy (feature 001 US1).
 *
 * - Database: consistent copy through SQLite `VACUUM INTO` + integrity_check + sha256 + sidecar manifest.
 * - Files: the immutable vault is mirrored incrementally (never re-archived), reusing EnterpriseBackupService.
 * - Nothing is ever written to or deleted from the live database or the vault.
 * - Retention only touches `predeploy_*.sqlite` (+ sidecar) inside the snapshot directory.
 */
class PredeployBackupService
{
    public const MIN_KEEP = 5;

    /** @return array<string,mixed> */
    public function run(?string $release = null, bool $dbOnly = false, bool $prune = true): array
    {
        $dir = (string) config('backup.predeploy.dir');
        $tmp = null;
        $final = null;
        $ledger = null;

        try {
            if (DB::connection()->getDriverName() !== 'sqlite') {
                throw new RuntimeException('النسخ قبل النشر يدعم قاعدة بيانات SQLite فقط.');
            }
            $this->ensureDirectory($dir);

            $dbPath = $this->livePath();
            $dbSize = (int) @filesize($dbPath);
            $filesNeed = $dbOnly ? 0 : $this->unmirroredBytes();
            $free = (float) @disk_free_space($dir);
            $need = ($dbSize + $filesNeed) * (float) config('backup.predeploy.min_free_ratio', 2.0);
            if ($free < $need) {
                throw new RuntimeException(sprintf(
                    'مساحة القرص غير كافية للنسخة قبل النشر: المتاح %s بايت والمطلوب %s بايت.',
                    number_format($free, 0, '.', ''),
                    number_format($need, 0, '.', '')
                ));
            }

            $stamp = date('Ymd_His');
            $final = "{$dir}/predeploy_{$stamp}.sqlite";
            $tmp = $final . '.part';
            if (file_exists($final)) {
                throw new RuntimeException("يوجد نسخة بنفس الطابع الزمني ({$stamp}) - أعد المحاولة بعد ثانية.");
            }
            $pdo = DB::connection()->getPdo();
            $pdo->exec("VACUUM INTO '" . str_replace("'", "''", $tmp) . "'");

            [$integrity, $fkViolations, $rows] = $this->verifySnapshot($tmp);
            if ($integrity !== 'ok') {
                throw new RuntimeException("فشل فحص سلامة النسخة (integrity_check): {$integrity}");
            }
            if (!rename($tmp, $final)) {
                throw new RuntimeException('تعذر تثبيت ملف النسخة.');
            }
            $tmp = null;
            $sha = hash_file('sha256', $final);

            $vaultFiles = 0;
            $copied = 0;
            if (!$dbOnly) {
                $mirror = EnterpriseBackupService::syncVaultMirror();
                $vaultFiles = count($mirror['files']);
                $copied = $mirror['copied'];
            }

            $manifest = [
                'release' => $release,
                'created_at' => date('c'),
                'git_sha' => $this->gitSha(),
                'db_file' => $final,
                'db_sha256' => $sha,
                'db_size_bytes' => filesize($final),
                'files_dir' => $dbOnly ? null : SecureVaultPaths::mirror(),
                'vault_files' => $vaultFiles,
                'vault_newly_mirrored' => $copied,
                'db_only' => $dbOnly,
                'rows' => $rows,
                'integrity' => $integrity,
                'foreign_key_violations' => $fkViolations,
                'free_space_bytes' => (int) $free,
            ];
            if (file_put_contents($final . '.manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) === false) {
                throw new RuntimeException('تعذر كتابة ملف البيان (manifest).');
            }

            $ledger = $this->recordLedger($final, $sha, $manifest);
            $pruned = $prune ? $this->prune($dir, $final) : [];

            $this->audit('PREDEPLOY_BACKUP_CREATED', 'تم إنشاء نسخة قبل النشر: ' . basename($final), ['file' => $final, 'sha256' => $sha], 'INFO');

            return [
                'ok' => true,
                'ledger_id' => $ledger?->id,
                'db_file' => $final,
                'db_sha256' => $sha,
                'db_size_bytes' => $manifest['db_size_bytes'],
                'files_dir' => $manifest['files_dir'],
                'vault_files' => $vaultFiles,
                'db_only' => $dbOnly,
                'rows' => $rows,
                'integrity' => $integrity,
                'free_space_bytes' => (int) $free,
                'pruned' => $pruned,
            ];
        } catch (Throwable $e) {
            if ($tmp && file_exists($tmp)) {
                @unlink($tmp);
            }
            // A failure leaves no partial snapshot behind (a complete one without ledger row is removed too).
            if ($final && file_exists($final) && !$ledger) {
                @unlink($final);
                @unlink($final . '.manifest.json');
            }
            $this->audit('PREDEPLOY_BACKUP_FAILED', 'فشلت النسخة قبل النشر: ' . $e->getMessage(), ['error' => $e->getMessage()], 'CRITICAL');
            throw $e;
        }
    }

    private function ensureDirectory(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException("تعذر إنشاء مجلد النسخ قبل النشر: {$dir}");
        }
        if (!is_writable($dir)) {
            throw new RuntimeException("مجلد النسخ قبل النشر غير قابل للكتابة: {$dir}");
        }
    }

    private function livePath(): string
    {
        $path = (string) config('database.connections.' . config('database.default') . '.database');
        if ($path === '' || $path === ':memory:') {
            throw new RuntimeException('قاعدة البيانات الحالية في الذاكرة ولا يمكن أخذ نسخة منها.');
        }

        return $path;
    }

    /** Bytes of vault files not yet present in the mirror (estimate for the free-space preflight). */
    private function unmirroredBytes(): int
    {
        $bytes = 0;
        foreach (SecureVaultPaths::roots() as $key => $root) {
            if (!is_dir($root)) {
                continue;
            }
            foreach (File::allFiles($root) as $file) {
                $target = SecureVaultPaths::mirror() . "/{$key}/" . str_replace('\\', '/', $file->getRelativePathname());
                if (!file_exists($target)) {
                    $bytes += $file->getSize();
                }
            }
        }

        return $bytes;
    }

    /** @return array{0:string,1:int,2:array<string,int>} */
    private function verifySnapshot(string $file): array
    {
        $pdo = new \PDO('sqlite:' . $file);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $integrity = (string) $pdo->query('PRAGMA integrity_check')->fetchColumn();
        $fk = count($pdo->query('PRAGMA foreign_key_check')->fetchAll());
        $rows = [];
        foreach (['users', 'students', 'student_grades', 'system_audit_trails', 'backups_ledger'] as $table) {
            $exists = $pdo->query("select count(*) from sqlite_master where type='table' and name='{$table}'")->fetchColumn();
            if ($exists) {
                $rows[$table] = (int) $pdo->query("select count(*) from \"{$table}\"")->fetchColumn();
            }
        }
        $pdo = null;

        return [$integrity, $fk, $rows];
    }

    private function recordLedger(string $final, string $sha, array $manifest): ?BackupLedger
    {
        // First deploy of this feature: the `kind` column is created by the migration that runs AFTER this
        // snapshot. A kind-less row would look like a nightly backup to retention, so no row is written then;
        // the sidecar manifest is the record.
        if (!Schema::hasTable('backups_ledger') || !Schema::hasColumn('backups_ledger', 'kind')) {
            return null;
        }

        return BackupLedger::create([
            'disk' => 'local',
            'file_name' => basename($final),
            'file_path' => $final,
            'file_size_bytes' => filesize($final),
            'sha256_checksum' => $sha,
            'type' => 'manual',
            'status' => 'completed',
            'is_encrypted' => false,
            'encryption_algorithm' => 'none',
            'database_driver' => 'sqlite',
            'included_tables_count' => count($manifest['rows']),
            'included_files_count' => $manifest['vault_files'],
            'manifest_metadata' => $manifest,
            'completed_at' => now(),
            'kind' => 'PREDEPLOY',
        ]);
    }

    /**
     * Keep the newest N snapshots (N >= 5). Only `predeploy_<ts>.sqlite` files of the snapshot directory
     * and their PREDEPLOY ledger rows are candidates; the newest snapshot is never removed.
     *
     * @return string[] pruned file names
     */
    private function prune(string $dir, string $latest): array
    {
        $keep = max(self::MIN_KEEP, (int) config('backup.predeploy.keep', 10));
        $all = glob($dir . '/predeploy_*.sqlite') ?: [];
        $all = array_values(array_filter($all, fn ($f) => (bool) preg_match('/predeploy_\d{8}_\d{6}\.sqlite$/', $f)));
        rsort($all);
        $pruned = [];

        foreach (array_slice($all, $keep) as $file) {
            if (realpath($file) === realpath($latest)) {
                continue;
            }
            @unlink($file);
            @unlink($file . '.manifest.json');
            if (Schema::hasColumn('backups_ledger', 'kind')) {
                BackupLedger::where('kind', 'PREDEPLOY')->where('file_path', $file)->delete();
            }
            $pruned[] = basename($file);
        }

        return $pruned;
    }

    private function gitSha(): ?string
    {
        $head = base_path('.git/HEAD');
        if (!is_file($head)) {
            return null;
        }
        $ref = trim((string) file_get_contents($head));
        if (str_starts_with($ref, 'ref: ')) {
            $refFile = base_path('.git/' . substr($ref, 5));

            return is_file($refFile) ? trim((string) file_get_contents($refFile)) : null;
        }

        return $ref ?: null;
    }

    private function audit(string $event, string $description, array $payload, string $severity): void
    {
        try {
            SystemAuditTrail::log($event, $description, $payload, null, null, 'BackupLedger', null, [], [], $severity);
        } catch (Throwable) {
            // Auditing must never mask the backup result.
        }
    }
}
