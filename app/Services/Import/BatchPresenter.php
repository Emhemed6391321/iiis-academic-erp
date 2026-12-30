<?php

namespace App\Services\Import;

use App\Models\Import\ImportBatch;
use Illuminate\Support\Facades\DB;

/** What a screen or `import:status` shows about a batch: Arabic labels, progress, ETA and the ready-to-copy command. Read only. */
class BatchPresenter
{
    public const STATUS_LABELS = [
        'uploaded' => 'تم الرفع', 'parsing' => 'قيد التحويل', 'parsed' => 'تم التحويل', 'validating' => 'قيد التحقق', 'validated' => 'تم التحقق',
        'needs_review' => 'بانتظار مراجعة المطابقات', 'approved' => 'معتمدة', 'executing' => 'قيد التنفيذ', 'executed' => 'منفّذة', 'failed' => 'متوقفة بخطأ',
        'rejected' => 'مرفوضة', 'rolling_back' => 'قيد التراجع', 'rolled_back' => 'تم التراجع',
    ];

    public const PHASE_LABELS = [
        'convert' => 'تحويل الملف', 'parse' => 'تجهيز الصفوف', 'validate' => 'التحقق من الصفوف', 'completeness' => 'فحص الاكتمال والتسلسل',
        'students' => 'الطلبة', 'legacy' => 'الأرقام القديمة', 'enrollments' => 'القيود', 'marks' => 'الدرجات', 'results' => 'النتائج',
        'numbering' => 'الأرقام الأكاديمية', 'discrepancy' => 'الفروق', 'done' => 'اكتمل',
    ];

    public const ROW_STATUS_LABELS = ['pending' => 'بانتظار التحقق', 'valid' => 'سليم', 'invalid' => 'به أخطاء', 'held' => 'معلّق', 'skipped' => 'متجاوَز', 'committed' => 'منفّذ', 'voided' => 'ملغى'];

    public const MATCH_LABELS = ['none' => 'بلا مطابقة', 'exact' => 'مطابق لطالب موجود', 'needs_review' => 'تطابق مقارب يحتاج مراجعة', 'conflict' => 'تعارض في الهوية', 'resolved' => 'تم حسمه'];

    /** @return array<string, mixed> */
    public static function describe(ImportBatch $batch): array
    {
        $data = $batch->toArray();
        $data['status_label'] = self::STATUS_LABELS[$batch->status] ?? $batch->status;
        // FR-006: «تحتوي أخطاء» is a label only; needs_review keeps its own label, which tells the user to review matches.
        if ($batch->status === 'validated' && (int) $batch->error_count > 0) {
            $data['status_label'] = 'تحتوي أخطاء';
        }
        $data['phase_label'] = $batch->phase ? (self::PHASE_LABELS[$batch->phase] ?? $batch->phase) : null;
        $data['template_label'] = TemplateSpec::LABELS[$batch->template_type] ?? $batch->template_type;
        $data['awaiting_run'] = in_array($batch->status, StagingPipeline::ACTIVE, true);
        $data['too_large_for_http'] = (int) $batch->rows_total > (int) config('import.http_max_rows', 5000);
        $data['artisan_command'] = self::command($batch);
        [$progress, $eta] = self::progress($batch);
        $data['progress_percent'] = $progress;
        $data['eta_seconds'] = $eta;
        $end = $batch->finished_at ?? now();
        $data['rows_per_second'] = ($batch->started_at && (int) $batch->committed_count > 0 && in_array($batch->status, ['executing', 'executed', 'failed'], true))
            ? round((int) $batch->committed_count / max(1, $batch->started_at->diffInSeconds($end, true)), 1) : null;

        return $data;
    }

    public static function command(ImportBatch $batch): string
    {
        return self::onServer($batch, "import:run {$batch->id} --until-done");
    }

    /** Runs as the site's own account, from the site folder; --collect frees the unit name after a failure so the same command resumes. */
    public static function onServer(ImportBatch $batch, string $artisan): string
    {
        return "systemd-run --unit=import-{$batch->id} --collect --uid=iiis --working-directory=" . base_path() . " --property=Nice=10 --property=IOSchedulingClass=idle /usr/local/bin/frankenphp php-cli artisan {$artisan}";
    }

    /** @return array{0: int, 1: ?int} percent 0-100 and estimated seconds left */
    public static function progress(ImportBatch $batch): array
    {
        if (in_array($batch->status, ['validated', 'needs_review', 'approved', 'executed', 'rejected', 'rolled_back'], true)) {
            return [100, 0];
        }
        if (in_array($batch->status, ['approved', 'executing', 'failed'], true) && $batch->approved_by !== null) {
            $main = DB::table('import_rows')->where('import_batch_id', $batch->id)->whereIn('status', ['valid', 'failed', 'committed']);
            $total = (clone $main)->count();
            $done = (clone $main)->where('status', 'committed')->count();
            $fraction = $total > 0 ? $done / $total : 0.0;
            $eta = null;
            if ($batch->started_at && $fraction > 0.02) {
                $eta = (int) round(max(1, now()->diffInSeconds($batch->started_at, true)) * (1 - $fraction) / $fraction);
            }

            return [(int) floor($fraction * 100), $eta];
        }
        $fraction = match ($batch->phase) {
            'convert' => 0.0,
            'parse' => ($batch->spool_path && is_file($batch->spool_path) && filesize($batch->spool_path) > 0) ? min(1.0, (int) $batch->cursor_row_id / filesize($batch->spool_path)) * 0.2 : 0.0,
            'validate' => 0.2 + 0.7 * self::idFraction($batch),
            'completeness' => 0.9 + 0.1 * self::idFraction($batch),
            default => 0.0,
        };
        $percent = (int) floor($fraction * 100);
        $eta = null;
        if ($batch->started_at && $fraction > 0.02) {
            $elapsed = max(1, now()->diffInSeconds($batch->started_at, true));
            $eta = (int) round($elapsed * (1 - $fraction) / $fraction);
        }

        return [$percent, $eta];
    }

    private static function idFraction(ImportBatch $batch): float
    {
        $max = (int) DB::table('import_rows')->where('import_batch_id', $batch->id)->max('id');

        return $max > 0 ? min(1.0, (int) $batch->cursor_row_id / $max) : 0.0;
    }
}
