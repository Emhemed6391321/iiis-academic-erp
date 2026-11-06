<?php

namespace App\Console\Commands;

use App\Services\Backup\MigrationRehearsalService;
use Illuminate\Console\Command;

/**
 * iiis:rehearse-migration - run pending migrations on a COPY of a database (feature 001 US8).
 * Exit 0: nothing pending, or every check passed. Exit 1: any failed check or a bad invocation.
 * The source (live database or snapshot) is never written to.
 */
class MigrationRehearsalCommand extends Command
{
    protected $signature = 'iiis:rehearse-migration
        {--from-file= : ملف SQLite أو نسخة .enc مشفرة}
        {--from-ledger= : رقم أو اسم ملف نسخة في سجل النسخ}
        {--latest-predeploy : أحدث نسخة قبل النشر}
        {--live-copy : نسخة VACUUM INTO من قاعدة البيانات الحالية}
        {--with-seeders : تشغيل بذور النشر على النسخة}
        {--keep : الإبقاء على نسخة التمرين بعد الانتهاء}
        {--json : مخرجات JSON}';

    protected $description = 'تمرين الترحيل على نسخة من قاعدة البيانات (لا يكتب على المصدر أبداً)';

    public function handle(MigrationRehearsalService $service): int
    {
        $report = $service->run([
            'from_file' => $this->option('from-file'),
            'from_ledger' => $this->option('from-ledger'),
            'latest_predeploy' => (bool) $this->option('latest-predeploy'),
            'live_copy' => (bool) $this->option('live-copy'),
            'with_seeders' => (bool) $this->option('with-seeders'),
            'keep' => (bool) $this->option('keep'),
        ]);

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return $report['ok'] ? self::SUCCESS : self::FAILURE;
        }

        $this->line('المصدر: ' . ($report['source'] ?? '-'));
        if (($report['message'] ?? null) === 'NOTHING_TO_REHEARSE') {
            $this->info('لا توجد ترحيلات معلّقة: لا شيء لتمرينه.');
        } else {
            $this->line('الترحيلات المعلّقة (' . count($report['pending_migrations']) . '):');
            foreach ($report['pending_migrations'] as $m) {
                $this->line("  - {$m}");
            }
            foreach ($report['tables'] as $name => $t) {
                if ($t['delta'] !== 0) {
                    $this->line(sprintf('  %-40s %d -> %d (%+d)%s', $name, $t['before'], $t['after'], $t['delta'], $t['expected_growth'] ? ' [متوقع]' : ''));
                }
            }
            $this->line('integrity_check: ' . ($report['integrity'] ?? '-'));
            $this->line('foreign_key_violations: ' . ($report['foreign_key_violations'] ?? '-') . ' (baseline ' . ($report['foreign_key_baseline'] ?? '-') . ')');
            $this->line('audit_chain: ' . (($report['audit_chain']['intact'] ?? null) ? 'intact' : 'BROKEN') . ' (' . ($report['audit_chain']['count'] ?? 0) . ')');
            if ($report['seeders_run'] !== []) {
                $this->line('seeders: ' . implode(', ', $report['seeders_run']));
            }
        }

        if ($report['ok']) {
            $this->info('نجح التمرين.');
        } else {
            if (! empty($report['failed_migration'])) {
                $this->error('فشل الترحيل: ' . $report['failed_migration']);
            }
            foreach ($report['data_loss_migrations'] ?? [] as $loss) {
                $this->error("فقدان صفوف بسبب الترحيل {$loss['migration']}: " . implode(', ', $loss['tables']));
            }
            $this->error('فشل التمرين: ' . ($report['error'] ?? 'unknown'));
        }
        $this->line('التقرير: ' . $report['work_dir'] . DIRECTORY_SEPARATOR . 'report.json');

        return $report['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
