<?php

namespace App\Services\Import;

use App\Models\Import\ImportBatch;
use App\Models\User;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Registers an uploaded file (multipart upload, or a file dropped in the inbox folder for sizes the web limits refuse)
 * as a NEW staging batch. The original is kept untouched in PRIVATE storage (never public), its sha256 recorded, and
 * IMPORT_UPLOADED is written in the same transaction. Small files (<= import.direct_parse_rows) are converted and staged
 * at once; larger ones wait for `import:run`. Nothing here reaches a live table.
 */
class ImportUploadService
{
    public function __construct(
        private readonly ImportAuditor $auditor,
        private readonly XlsxStreamReader $reader,
        private readonly StagingPipeline $pipeline,
    ) {}

    public function store(User $user, string $type, ?UploadedFile $file, ?string $inboxName, ?ImportBatch $parent = null): ImportBatch
    {
        if (! in_array($type, (array) config('import.template_types'), true)) {
            throw new ImportException('VALIDATION_ERROR', 'نوع القالب غير معروف.', 422, ['template_type' => ['نوع القالب غير معروف.']]);
        }
        [$path, $name, $ext] = $this->source($file, $inboxName);

        $maxBytes = (int) config('import.max_file_mb', 50) * 1048576;
        if (filesize($path) > $maxBytes) {
            throw new ImportException('FILE_TOO_LARGE', 'حجم الملف يتجاوز الحد المسموح (' . config('import.max_file_mb') . ' ميغابايت)؛ قسّم الملف.', 413);
        }
        $estimate = $this->reader->estimateRows($path);
        if ($estimate !== null && $estimate > (int) config('import.max_file_rows', 100000) + 2) {
            throw new ImportException('TOO_MANY_ROWS', 'عدد صفوف الملف يتجاوز الحد المسموح (' . config('import.max_file_rows') . ' صف)؛ قسّم الملف.', 422);
        }

        $sha = hash_file('sha256', $path);
        $batch = DB::transaction(function () use ($user, $type, $path, $name, $ext, $sha, $estimate, $parent) {
            $batch = ImportBatch::createWithNumber([
                'status' => 'uploaded', 'phase' => 'convert', 'template_type' => $type, 'template_version' => (int) config('import.template_version', 1),
                'original_file_name' => mb_substr($name, 0, 250), 'file_sha256' => $sha, 'rows_total' => max(0, ($estimate ?? 0) - 1),
                'uploaded_by' => $user->id, 'parent_batch_id' => $parent?->id,
            ]);
            $stored = Storage::disk('local')->putFileAs("imports/{$batch->id}", new File($path), "original.{$ext}");
            if ($stored === false) {
                throw new ImportException('STORAGE_FAILED', 'تعذّر حفظ الملف الأصلي في التخزين الخاص.', 500);
            }
            $batch->original_file_path = $stored;

            $duplicate = ImportBatch::query()->where('file_sha256', $sha)->where('id', '!=', $batch->id)->whereNotIn('status', ['rejected', 'rolled_back'])->orderBy('id')->first();
            if ($duplicate !== null) {
                DB::table('import_issues')->insert([
                    'import_batch_id' => $batch->id, 'import_row_id' => null, 'column_name' => null, 'code' => 'W_DUP_FILE', 'severity' => 'warning',
                    'message_ar' => ValidationCatalog::message(0, null, null, "هذا الملف مطابق تماماً لملف سبق رفعه في الدفعة {$duplicate->public_no}؛ تأكد أنك لا تكرر الاستيراد."),
                    'value' => $duplicate->public_no, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $batch->warning_count = 1;
            }
            $batch->save();
            $this->auditor->batchEvent('IMPORT_UPLOADED', $batch, [
                'file_name' => $name, 'sha256' => $sha, 'size_bytes' => filesize($path), 'rows_estimate' => $estimate, 'parent_batch' => $parent?->public_no,
                'duplicate_of' => $duplicate?->public_no,
            ]);

            return $batch;
        });

        if ($estimate !== null && $estimate - 1 <= (int) config('import.direct_parse_rows', 20000)) {
            try {
                $batch = $this->pipeline->advance($batch, 15, ['parsed']);
            } catch (ImportLockTakenException) {
                // another run holds the lock: the batch simply waits for the next slice
            }
        }
        if ($batch->status === 'rejected') {
            $code = DB::table('import_issues')->where('import_batch_id', $batch->id)->whereNull('import_row_id')->whereIn('code', ['E_TEMPLATE_VERSION', 'E_MISSING_COLUMN'])->orderBy('id')->value('code') ?? 'FILE_REJECTED';
            throw new ImportException($code, (string) $batch->rejected_reason, 422, [], ['batch' => BatchPresenter::describe($batch)]);
        }

        return $batch;
    }

    /** @return array{0: string, 1: string, 2: string} real path, display name, extension */
    private function source(?UploadedFile $file, ?string $inboxName): array
    {
        if ($file !== null) {
            if (! $file->isValid()) {
                throw new ImportException('UPLOAD_FAILED', 'تعذّر استلام الملف: ' . $file->getErrorMessage(), 422);
            }
            $name = $file->getClientOriginalName();
            $path = (string) $file->getRealPath();
        } elseif ($inboxName !== null && $inboxName !== '') {
            $dir = realpath((string) config('import.inbox_path'));
            $path = $dir !== false ? realpath($dir . DIRECTORY_SEPARATOR . basename($inboxName)) : false;
            if ($inboxName !== basename($inboxName) || $path === false || ! str_starts_with($path, $dir . DIRECTORY_SEPARATOR) || ! is_file($path)) {
                throw new ImportException('INBOX_FILE_NOT_FOUND', 'الملف غير موجود في صندوق الملفات الكبيرة.', 422, ['inbox_file' => ['الملف غير موجود في الصندوق.']]);
            }
            $name = basename($inboxName);
        } else {
            throw new ImportException('VALIDATION_ERROR', 'أرفق ملفاً أو اختر ملفاً من الصندوق.', 422, ['file' => ['الملف مطلوب.']]);
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (! in_array($ext, (array) config('import.upload_extensions'), true)) {
            throw new ImportException('VALIDATION_ERROR', 'صيغة الملف غير مدعومة؛ المسموح: ' . implode('، ', (array) config('import.upload_extensions')) . '.', 422, ['file' => ['صيغة غير مدعومة.']]);
        }

        return [$path, $name, $ext];
    }
}
