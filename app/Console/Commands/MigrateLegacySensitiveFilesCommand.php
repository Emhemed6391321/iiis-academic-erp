<?php

namespace App\Console\Commands;

use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\SecureFileVaultService;
use App\Support\SecureVaultPaths;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Copies legacy student photo / signature / medical files from the public disk into the encrypted vault (FR-029).
 *
 * Safety contract (production holds ~2,300 real student files):
 *  - dry-run is the DEFAULT; nothing is written unless --apply is given (an explicit --dry-run always wins);
 *  - each file is COPIED, the vault copy is decrypted and its sha256 compared with the original BEFORE the DB column changes;
 *  - the original public file is never moved or deleted by this command (--finalize is refused in this release);
 *  - idempotent / resumable: students whose columns already start with secure_vault/ are skipped; --limit chunks the work;
 *  - the column update only happens if the column still holds the old path (no clobbering of a concurrent re-upload);
 *  - one AuditLedger row per applied batch.
 */
class MigrateLegacySensitiveFilesCommand extends Command
{
    protected $signature = 'iiis:vault-migrate-legacy
        {--dry-run : Report only (this is already the default)}
        {--apply : Actually copy files and update the database}
        {--limit=200 : Maximum number of students handled per run}
        {--from-id=0 : Only students with id greater than this (cursor printed at the end of each run, to step past failures)}
        {--finalize= : DEFERRED - deleting originals is not available in this release}
        {--rollback= : Path of a migration CSV whose column changes should be reverted}';

    protected $description = 'ترحيل ملفات الطلاب القديمة (صورة/توقيع/تقرير طبي) من القرص العام إلى الخزنة المشفرة بنسخها والتحقق منها دون حذف الأصل';

    /** column => [vault category, label] */
    private const COLUMNS = [
        'profile_photo_path' => ['students/photos', 'photo'],
        'digital_signature_path' => ['students/signatures', 'signature'],
        'medical_report_path' => ['students/medical', 'medical'],
    ];

    public function handle(SecureFileVaultService $vault, AuditLedger $ledger): int
    {
        if ($this->option('finalize') !== null && $this->option('finalize') !== '') {
            $this->error('--finalize: deferred, requires explicit approval. This release never deletes original public files; nothing was changed.');

            return self::FAILURE;
        }

        if ($csv = $this->option('rollback')) {
            return $this->rollback((string) $csv, (bool) $this->option('dry-run'), $ledger);
        }

        $apply = (bool) $this->option('apply') && ! $this->option('dry-run');
        $limit = max(1, (int) $this->option('limit'));

        $students = DB::table('students')
            ->where('id', '>', (int) $this->option('from-id'))
            ->where(function ($q) {
                foreach (array_keys(self::COLUMNS) as $col) {
                    $q->orWhere(fn ($w) => $w->whereNotNull($col)->where($col, '!=', '')->where($col, 'not like', 'secure_vault/%'));
                }
            })
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'branch_id', ...array_keys(self::COLUMNS)]);

        if ($students->isEmpty()) {
            $this->info('لا توجد ملفات قديمة بحاجة إلى ترحيل.');

            return self::SUCCESS;
        }

        $public = Storage::disk('public');
        $rows = [];
        $migrated = $failed = 0;
        $totalFiles = 0;

        foreach ($students as $student) {
            foreach (self::COLUMNS as $column => [$category, $label]) {
                $old = $student->{$column};
                if ($old === null || $old === '' || str_starts_with($old, 'secure_vault/')) {
                    continue;
                }
                $totalFiles++;
                $relative = $this->publicRelative($old);

                if (! $apply) {
                    $exists = $relative !== null && $public->exists($relative);
                    $rows[] = [$student->id, $column, $old, '', '', $exists ? 'DRY_RUN' : 'DRY_RUN_MISSING'];
                    continue;
                }

                $result = $this->migrateOne($vault, $public, $student, $column, $category, $old, $relative);
                $rows[] = [$student->id, $column, $old, $result['new'], $result['sha'], $result['status']];
                $result['status'] === 'MIGRATED' ? $migrated++ : $failed++;
                if ($result['status'] !== 'MIGRATED') {
                    $this->warn("طالب {$student->id} ({$label}): {$result['status']}");
                }
            }
        }

        if (! $apply) {
            $missing = count(array_filter($rows, fn ($r) => $r[5] === 'DRY_RUN_MISSING'));
            $this->info("وضع المعاينة (لم يتغير شيء): {$students->count()} طالب، {$totalFiles} ملف قابل للترحيل، منها {$missing} أصل مفقود. للتنفيذ أضف --apply (المؤشر: --from-id={$students->last()->id}).");

            return self::SUCCESS;
        }

        $csvPath = $this->writeCsv($rows);
        $this->line('المؤشر التالي: --from-id=' . $students->last()->id);
        $this->recordBatch($ledger, $migrated, $failed, $students->count(), $csvPath);
        $this->info("اكتمل: {$migrated} ملف رُحّل، {$failed} فشل. التقرير: {$csvPath}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return array{new: string, sha: string, status: string} */
    private function migrateOne(SecureFileVaultService $vault, $public, object $student, string $column, string $category, string $old, ?string $relative): array
    {
        $fail = fn (string $why) => ['new' => '', 'sha' => '', 'status' => 'FAILED:' . $why];

        if ($relative === null || ! $public->exists($relative)) {
            return $fail('ORIGINAL_MISSING');
        }
        $original = $public->get($relative);
        if ($original === '' || $original === null) {
            return $fail('ORIGINAL_EMPTY');
        }
        $sha = hash('sha256', $original);

        // 1. copy (byte-identical: no re-encoding)
        $stored = $vault->storeSecure(base64_encode($original), $category, $student->branch_id ? (int) $student->branch_id : null, false);
        if (! $stored['success']) {
            return $fail('REJECTED');
        }
        $newPath = $stored['path'];

        // 2. verify the vault copy decrypts to the exact original bytes
        $copy = $vault->retrieveDecrypted($newPath);
        if ($copy === null || hash('sha256', $copy) !== $sha) {
            Storage::disk('local')->delete($newPath); // only our own new copy
            return $fail('HASH_MISMATCH');
        }

        // 3. switch the column in a short transaction, only if it still holds the old path
        $updated = DB::transaction(fn () => DB::table('students')->where('id', $student->id)->where($column, $old)->update([$column => $newPath]));
        if ($updated !== 1) {
            Storage::disk('local')->delete($newPath);
            return $fail('CHANGED_CONCURRENTLY');
        }

        return ['new' => $newPath, 'sha' => $sha, 'status' => 'MIGRATED'];
    }

    /** Path relative to the public disk root, or null when it cannot be mapped safely. */
    private function publicRelative(string $path): ?string
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');
        if (str_starts_with($path, 'storage/')) {
            $path = substr($path, strlen('storage/'));
        }
        if ($path === '' || str_contains($path, '..')) {
            return null;
        }

        return $path;
    }

    private function writeCsv(array $rows): string
    {
        $dir = SecureVaultPaths::migrationDir();
        File::ensureDirectoryExists($dir, 0750);
        $path = $dir . DIRECTORY_SEPARATOR . date('Ymd_His') . '_' . substr(uniqid(), -5) . '.csv';
        $h = fopen($path, 'w');
        fputcsv($h, ['student_id', 'column', 'old_path', 'new_path', 'sha256', 'status']);
        foreach ($rows as $r) {
            fputcsv($h, $r);
        }
        fclose($h);

        return $path;
    }

    private function recordBatch(AuditLedger $ledger, int $migrated, int $failed, int $students, string $csv): void
    {
        $ledger->record(new AuditRecord(
            eventType: 'LEGACY_FILES_MIGRATED',
            entityType: 'vault_migration',
            entityId: basename($csv),
            description: "ترحيل دفعة ملفات قديمة إلى الخزنة: {$migrated} نجح، {$failed} فشل ({$students} طالب). الأصول لم تُحذف.",
            payload: ['migrated' => $migrated, 'failed' => $failed, 'students' => $students, 'csv' => $csv, 'originals_deleted' => 0],
        ), allowSystemActor: true);
    }

    private function rollback(string $csv, bool $dryRun, AuditLedger $ledger): int
    {
        if (! is_file($csv)) {
            $this->error("ملف التقرير غير موجود: {$csv}");

            return self::FAILURE;
        }

        $h = fopen($csv, 'r');
        fgetcsv($h); // header
        $restored = $skipped = 0;
        while (($r = fgetcsv($h)) !== false) {
            [$studentId, $column, $old, $new, , $status] = array_pad($r, 6, '');
            if ($status !== 'MIGRATED' || ! array_key_exists($column, self::COLUMNS)) {
                continue;
            }
            if ($dryRun) {
                $restored++;
                continue;
            }
            // only if the column still points to the migrated copy; the vault copy and the original are left untouched
            $n = DB::table('students')->where('id', $studentId)->where($column, $new)->update([$column => $old]);
            $n === 1 ? $restored++ : $skipped++;
        }
        fclose($h);

        if (! $dryRun && $restored + $skipped > 0) {
            $ledger->record(new AuditRecord(
                eventType: 'LEGACY_FILES_MIGRATION_ROLLED_BACK',
                entityType: 'vault_migration',
                entityId: basename($csv),
                description: "تراجع عن ترحيل ملفات قديمة: أُعيد {$restored} مسار، وتُجوهل {$skipped}. ملفات الخزنة والأصول لم تُحذف.",
                payload: ['restored' => $restored, 'skipped' => $skipped, 'csv' => $csv],
            ), allowSystemActor: true);
        }

        $this->info(($dryRun ? 'معاينة التراجع: ' : 'تم التراجع: ') . "{$restored} مسار" . ($skipped ? "، {$skipped} متجاهَل (تغيّر منذ الترحيل)" : '') . '.');

        return self::SUCCESS;
    }
}
