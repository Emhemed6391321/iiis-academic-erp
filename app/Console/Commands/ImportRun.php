<?php

namespace App\Console\Commands;

use App\Models\Import\ImportBatch;
use App\Services\Import\ImportException;
use App\Services\Import\ImportExecutor;
use App\Services\Import\ImportHours;
use App\Services\Import\ImportLockTakenException;
use App\Services\Import\StagingPipeline;
use Illuminate\Console\Command;
use Throwable;

/**
 * Runs (or resumes) the staging of a big batch from the server: convert -> parse -> validate. It keeps its place in the
 * database, so it can be stopped and started again at any moment. Exit codes: 0 finished or stopped cleanly, 1 batch not
 * found, 2 a slice failed (the error is stored on the batch), 3 the import lock is held by another run, 4 outside the
 * allowed hours (use --force-hours).
 */
class ImportRun extends Command
{
    protected $signature = 'import:run {batch : رقم الدفعة (المعرّف)} {--until-done : تابع حتى تنتهي المرحلة} {--max-minutes=240 : أقصى مدة تشغيل بالدقائق}
        {--sleep-ms=50 : راحة بين الأجزاء بالملّي ثانية} {--chunk=500 : حجم الجزء الابتدائي} {--force-hours : تجاوز نافذة ساعات التشغيل}
        {--execute : نفّذ الكتابة الحية لدفعة معتمدة (إجراء صريح؛ يلزم اعتماد ونسخة احتياطية حديثة)}';

    protected $description = 'تشغيل أو استئناف تحويل الدفعة والتحقق منها (يعمل على الخادم ويستأنف من آخر مؤشر)';

    public function handle(StagingPipeline $pipeline, ImportExecutor $executor): int
    {
        $batch = ImportBatch::query()->find((int) $this->argument('batch'));
        if ($batch === null) {
            $this->error('دفعة الاستيراد غير موجودة.');

            return 1;
        }
        if (! $this->option('force-hours') && ! ImportHours::allows()) {
            $this->error('خارج ساعات التشغيل المسموحة (' . ImportHours::describe() . '). استعمل --force-hours إن كان ذلك مقصوداً.');

            return 4;
        }
        config([
            'import.sleep_ms_between_chunks' => max(0, (int) $this->option('sleep-ms')),
            'import.chunk_default' => max((int) config('import.chunk_min', 100), min((int) config('import.chunk_max', 2000), (int) $this->option('chunk'))),
        ]);

        $deadline = microtime(true) + max(1, (int) $this->option('max-minutes')) * 60;
        $this->info("الدفعة {$batch->public_no}: {$batch->status}");
        if ($batch->status === 'executed') {
            $this->info('نُفّذت هذه الدفعة سابقاً؛ لا شيء يُعاد.');

            return 0;
        }
        if ($this->option('execute') || in_array($batch->status, ['approved', 'executing', 'failed'], true)) {
            return $this->runExecution($executor, $batch, $deadline);
        }
        try {
            do {
                $batch = $pipeline->advance($batch, 30);
                $this->line(sprintf('  %s | المرحلة: %s | المؤشر: %d | الأخطاء: %d | التحذيرات: %d', $batch->status, $batch->phase ?? '-', $batch->cursor_row_id, $batch->error_count, $batch->warning_count));
            } while ($this->option('until-done') && in_array($batch->status, StagingPipeline::ACTIVE, true) && microtime(true) < $deadline);
        } catch (ImportLockTakenException $e) {
            $this->error('تشغيل آخر يمسك قفل الاستيراد الآن (' . ($e->holder ?? 'غير معروف') . ').');

            return 3;
        } catch (Throwable $e) {
            $this->error('فشل الجزء: ' . $e->getMessage() . ' — يمكن إعادة تشغيل الأمر للاستئناف.');

            return 2;
        }

        $this->info(in_array($batch->status, StagingPipeline::ACTIVE, true) ? 'توقف التشغيل قبل اكتمال الدفعة؛ أعد الأمر للاستئناف.' : "انتهت مرحلة التحقق: {$batch->status}.");

        return 0;
    }

    /** Execution of an approved batch: explicit (--execute), resumable, one run at a time. */
    private function runExecution(ImportExecutor $executor, ImportBatch $batch, float $deadline): int
    {
        if (! $this->option('execute')) {
            $this->warn('هذه الدفعة معتمدة للتنفيذ (أو نصف منفّذة). لا تُكتب بيانات حية إلا بإجراء صريح: أعد الأمر مع الخيار --execute.');

            return 5;
        }
        try {
            $mode = $executor->start($batch);
            $this->info($mode === 'started' ? 'بدأ التنفيذ.' : 'استئناف التنفيذ من آخر مؤشر.');
            do {
                $batch = $executor->advance($batch, 30);
                $this->line(sprintf('  %s | المرحلة: %s | المؤشر: %d | المنفّذ: %d', $batch->status, $batch->phase ?? '-', $batch->cursor_row_id, $batch->committed_count));
            } while ($batch->status === 'executing' && ($this->option('until-done') || false) && microtime(true) < $deadline);
        } catch (ImportException $e) {
            $this->error($e->getMessage());

            return $batch->refresh()->status === 'failed' ? 2 : 5; // a refusal at the start is 5; a chunk that failed while running is 2 (resumable)
        } catch (ImportLockTakenException $e) {
            $this->error('تشغيل آخر يمسك قفل الاستيراد الآن (' . ($e->holder ?? 'غير معروف') . ').');

            return 3;
        } catch (Throwable $e) {
            $this->error('فشل الجزء: ' . $e->getMessage() . ' — ما سبقه سليم؛ أعد الأمر مع --execute للاستئناف.');

            return 2;
        }
        if ($batch->status === 'failed') {
            $this->error((string) $batch->last_error);

            return 2;
        }
        $this->info($batch->status === 'executed' ? 'اكتمل التنفيذ.' : 'توقف التشغيل قبل اكتمال الدفعة؛ أعد الأمر للاستئناف.');

        return 0;
    }
}
