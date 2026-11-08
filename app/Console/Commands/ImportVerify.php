<?php

namespace App\Console\Commands;

use App\Models\Import\ImportBatch;
use App\Services\Import\ImportVerifier;
use App\Services\Import\LiveSnapshot;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Read-only proof that a batch matches its audit chain (see ImportVerifier), plus the rehearsal snapshot:
 *   import:verify 0 --snapshot                 stores counts + sha256 of the live tables before a rehearsal
 *   import:verify 0 --compare=<snapshot.json>  after a full rollback: must be identical (SC-009)
 * Exit codes: 0 consistent / identical, 1 batch not found, 7 differences found.
 */
class ImportVerify extends Command
{
    protected $signature = 'import:verify {batch=0 : رقم الدفعة (المعرّف)؛ 0 مع --snapshot أو --compare} {--snapshot : احفظ عدّادات وتجزئات الجداول الحية قبل بروفة الاستيراد} {--compare= : قارن الجداول الحية بلقطة محفوظة (مسار الملف)}';

    protected $description = 'التحقق من اتساق دفعة استيراد مع سلسلة التدقيق والجداول الحية، أو أخذ لقطة للبروفة ومقارنتها';

    public function handle(ImportVerifier $verifier, LiveSnapshot $snapshots): int
    {
        if ($this->option('snapshot')) {
            $data = ['taken_at' => now()->toIso8601String(), 'tables' => $snapshots->take()];
            $dir = storage_path('app/private/imports/snapshots');
            File::ensureDirectoryExists($dir);
            $path = $dir . DIRECTORY_SEPARATOR . 'snapshot-' . now()->format('Ymd-His') . '.json';
            file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            foreach ($data['tables'] as $table => $s) {
                $this->line(sprintf('  %-22s %8d  %s', $table, $s['count'] ?? 0, substr((string) ($s['sha256'] ?? '-'), 0, 16)));
            }
            $this->info("حُفظت اللقطة: {$path}");

            return 0;
        }
        if ($this->option('compare')) {
            $path = (string) $this->option('compare');
            if (! is_file($path)) {
                $this->error('ملف اللقطة غير موجود.');

                return 1;
            }
            $before = (array) (json_decode((string) file_get_contents($path), true)['tables'] ?? []);
            $changed = $snapshots->differences($before, $snapshots->take());
            if ($changed !== []) {
                $this->error('تختلف الجداول الحية عن اللقطة: ' . implode('، ', $changed));

                return 7;
            }
            $this->info('الجداول الحية مطابقة للقطة تماماً (عدداً وتجزئةً).');

            return 0;
        }

        $batch = ImportBatch::query()->find((int) $this->argument('batch'));
        if ($batch === null) {
            $this->error('دفعة الاستيراد غير موجودة.');

            return 1;
        }
        $result = $verifier->verify($batch);
        foreach ($result['checks'] as $c) {
            $this->line(($c['ok'] ? '  [سليم] ' : '  [خلل]  ') . $c['name'] . ' — ' . $c['detail']);
        }
        if (! $result['ok']) {
            $this->error('اكتُشفت فروق بين الدفعة وسلسلة التدقيق أو الجداول الحية.');

            return 7;
        }
        $this->info("الدفعة {$batch->public_no} متسقة مع سلسلة التدقيق والجداول الحية.");

        return 0;
    }
}
