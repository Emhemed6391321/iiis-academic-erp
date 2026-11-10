<?php

namespace App\Console\Commands;

use App\Services\SecureFileVaultService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * workflow:secure-attachments [--dry-run]
 * Attachments of student requests filed before 2026-11-10 were written to the PUBLIC disk. This moves each one into the
 * encrypted vault and points its request at the vault copy. Nothing is deleted: the original leaves the public disk for a
 * private folder (storage/app/legacy_public_attachments), and a file the vault refuses is moved there too and reported.
 * Safe to repeat: a request already pointing at the vault is skipped.
 */
class WorkflowSecureAttachments extends Command
{
    protected $signature = 'workflow:secure-attachments {--dry-run : عدّ فقط دون أي تغيير}';

    protected $description = 'ينقل مرفقات طلبات الطلاب القديمة من المجلد العام إلى الخزنة المشفرة دون حذف أي ملف';

    private const TABLES = ['enrollment_status_requests' => 'status', 'study_type_change_requests' => 'system'];

    private const KEEP_DIR = 'legacy_public_attachments';

    public function handle(SecureFileVaultService $vault): int
    {
        $dry = (bool) $this->option('dry-run');
        $public = Storage::disk('public');
        $private = Storage::disk('local');
        $count = ['moved' => 0, 'missing' => 0, 'refused' => 0, 'failed' => 0];

        foreach (self::TABLES as $table => $track) {
            $rows = DB::table($table)->whereNotNull('document_path')->where('document_path', '!=', '')
                ->where('document_path', 'not like', 'secure_vault/%')->orderBy('id')->get(['id', 'student_id', 'document_path']);

            foreach ($rows as $row) {
                $path = ltrim(str_replace('\\', '/', (string) $row->document_path), '/');
                if (! $public->exists($path)) {
                    $count['missing']++;
                    $this->warn("{$table} #{$row->id}: الملف غير موجود في المجلد العام ({$path}).");
                    continue;
                }
                if ($dry) {
                    $count['moved']++;
                    continue;
                }

                $binary = (string) $public->get($path);
                $keep = self::KEEP_DIR . '/' . $path;
                if (! $private->put($keep, $binary) || $private->size($keep) !== strlen($binary)) {
                    $count['failed']++;
                    $this->error("{$table} #{$row->id}: تعذر حفظ النسخة الخاصة؛ لم يتغير شيء.");
                    continue;
                }

                $branchId = DB::table('students')->where('id', $row->student_id)->value('branch_id');
                $stored = $vault->storeSecure(base64_encode($binary), 'requests/' . $track, $branchId ? (int) $branchId : null, false);
                if ($stored['success']) {
                    DB::table($table)->where('id', $row->id)->update(['document_path' => $stored['path']]);
                    $count['moved']++;
                } else {
                    $count['refused']++;
                    $this->warn("{$table} #{$row->id}: رفضته الخزنة ({$stored['error']})؛ نُقل إلى المجلد الخاص {$keep} للمراجعة.");
                }
                // the private copy is verified above, so the public one can go
                $public->delete($path);
            }
        }

        $this->info(($dry ? '[معاينة] ' : '') . "نُقل إلى الخزنة: {$count['moved']} — مرفوض ومحفوظ للمراجعة: {$count['refused']} — غير موجود: {$count['missing']} — تعذر: {$count['failed']}");
        if (! $dry) {
            $this->line('النسخ الأصلية محفوظة في: storage/app/' . self::KEEP_DIR);
        }

        return $count['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
