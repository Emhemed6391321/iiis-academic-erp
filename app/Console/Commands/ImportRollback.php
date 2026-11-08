<?php

namespace App\Console\Commands;

use App\Models\Import\ImportBatch;
use App\Services\Import\BatchRollbackService;
use App\Services\Import\ImportException;
use App\Services\Import\ImportLockTakenException;
use Illuminate\Console\Command;
use Throwable;

/**
 * Logical rollback of a whole batch: voids what it created (never deletes), restores overwritten fields, in resumable chunks.
 * Exit codes: 0 done (or already rolled back), 1 batch not found, 2 a chunk failed (the batch stays `rolling_back`, run again),
 * 3 the import lock is held, 6 refused (no reason, wrong state, or the records were used since; the usages are listed).
 */
class ImportRollback extends Command
{
    protected $signature = 'import:rollback {batch : رقم الدفعة (المعرّف)} {--reason= : سبب التراجع (إلزامي)} {--chunk=500 : حجم الجزء} {--max-minutes=240 : أقصى مدة تشغيل بالدقائق}';

    protected $description = 'التراجع المنطقي عن دفعة استيراد كاملة دون حذف أي سجل (إبطال السجلات المستوردة واستعادة الحقول المستبدلة)';

    public function handle(BatchRollbackService $service): int
    {
        $batch = ImportBatch::query()->find((int) $this->argument('batch'));
        if ($batch === null) {
            $this->error('دفعة الاستيراد غير موجودة.');

            return 1;
        }
        try {
            $mode = $service->begin($batch, null, (string) $this->option('reason'));
            if ($mode === 'already') {
                $this->info('تم التراجع عنها سابقاً؛ لا شيء يتغير.');

                return 0;
            }
            $this->info($mode === 'started' ? 'بدأ التراجع.' : 'استئناف التراجع من حيث توقف.');
            $deadline = microtime(true) + max(1, (int) $this->option('max-minutes')) * 60;
            do {
                $batch = $service->advance($batch, 30, max(1, (int) $this->option('chunk')));
                $this->line(sprintf('  %s | المرحلة: %s', $batch->status, $batch->phase ?? '-'));
            } while ($batch->status === 'rolling_back' && microtime(true) < $deadline);
        } catch (ImportException $e) {
            $this->error($e->getMessage());
            foreach ((array) ($e->data['usages'] ?? []) as $usage) {
                $this->line("  - {$usage['label']} ({$usage['count']})");
            }

            return 6;
        } catch (ImportLockTakenException $e) {
            $this->error('تشغيل آخر يمسك قفل الاستيراد الآن (' . ($e->holder ?? 'غير معروف') . ').');

            return 3;
        } catch (Throwable $e) {
            $this->error('فشل جزء من التراجع: ' . $e->getMessage() . ' — لم يُحذف شيء؛ أعد الأمر للاستئناف.');

            return 2;
        }
        $this->info($batch->status === 'rolled_back' ? 'اكتمل التراجع: أُبطلت السجلات المستوردة دون حذف.' : 'توقف قبل الاكتمال؛ أعد الأمر للاستئناف.');

        return 0;
    }
}
