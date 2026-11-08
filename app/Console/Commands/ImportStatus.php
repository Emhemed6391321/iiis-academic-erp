<?php

namespace App\Console\Commands;

use App\Models\Import\ImportBatch;
use App\Services\Import\BatchPresenter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Read-only progress of a batch: phase, cursor, rows per second, ETA and the size of the SQLite WAL file. */
class ImportStatus extends Command
{
    protected $signature = 'import:status {batch : رقم الدفعة (المعرّف)}';

    protected $description = 'عرض حالة دفعة الاستيراد: المرحلة والمؤشر ومعدل الصفوف والوقت المتبقي وحجم ملف WAL';

    public function handle(): int
    {
        $batch = ImportBatch::query()->find((int) $this->argument('batch'));
        if ($batch === null) {
            $this->error('دفعة الاستيراد غير موجودة.');

            return 1;
        }
        [$percent, $eta] = BatchPresenter::progress($batch);
        $processed = in_array($batch->phase, ['validate', 'completeness'], true)
            ? (int) DB::table('import_rows')->where('import_batch_id', $batch->id)->where('status', '!=', 'pending')->count()
            : (int) DB::table('import_rows')->where('import_batch_id', $batch->id)->count();
        $elapsed = $batch->started_at ? max(1, now()->diffInSeconds($batch->started_at, true)) : null;
        $rate = $elapsed ? round($processed / $elapsed, 1) : null;

        $this->line("الدفعة: {$batch->public_no} ({$batch->template_type})");
        $this->line('الحالة: ' . (BatchPresenter::STATUS_LABELS[$batch->status] ?? $batch->status) . " ({$batch->status})");
        $this->line('المرحلة: ' . ($batch->phase ? (BatchPresenter::PHASE_LABELS[$batch->phase] ?? $batch->phase) : '-') . " | المؤشر: {$batch->cursor_row_id}");
        $this->line("الصفوف: {$processed} من {$batch->rows_total} | التقدم: {$percent}%");
        $this->line('المعدل: ' . ($rate === null ? '-' : "{$rate} صف/ث") . ' | الوقت المتبقي: ' . ($eta === null ? '-' : $eta . ' ث'));
        $this->line("الأخطاء: {$batch->error_count} | التحذيرات: {$batch->warning_count}");
        $this->line('حجم WAL: ' . $this->walSize());
        $this->line('القفل: ' . (DB::table('import_runtime_locks')->where('key', 'import')->value('holder') ?? 'غير مأخوذ'));

        return 0;
    }

    private function walSize(): string
    {
        if (DB::getDriverName() !== 'sqlite') {
            return 'غير منطبق';
        }
        $path = (string) config('database.connections.' . DB::getDefaultConnection() . '.database');
        $wal = $path . '-wal';

        return is_file($wal) ? number_format(filesize($wal) / 1048576, 2) . ' ميغابايت' : '0';
    }
}
