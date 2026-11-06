<?php

namespace App\Console\Commands;

use App\Services\Backup\PredeployBackupService;
use Illuminate\Console\Command;
use Throwable;

class PredeployBackupCommand extends Command
{
    protected $signature = 'iiis:predeploy-backup {--release= : Release label stored in the manifest} {--db-only : Skip the vault mirror (explicit override)} {--no-prune : Do not prune old snapshots} {--json : Machine readable output}';

    protected $description = 'Verified database snapshot (+ incremental vault mirror) taken right before a deploy';

    public function handle(PredeployBackupService $service): int
    {
        if ($this->option('db-only') && !$this->option('json')) {
            $this->warn('تنبيه: تم تجاوز نسخ ملفات الخزنة (--db-only) بقرار صريح.');
        }

        try {
            $result = $service->run(
                $this->option('release') ?: null,
                (bool) $this->option('db-only'),
                !$this->option('no-prune')
            );
        } catch (Throwable $e) {
            if ($this->option('json')) {
                $this->line(json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE));
            } else {
                $this->error('فشلت النسخة الاحتياطية قبل النشر: ' . $e->getMessage());
            }

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info('تمت النسخة قبل النشر وتم التحقق منها.');
            $this->line('SNAPSHOT=' . $result['db_file']);
            $this->line('SHA256=' . $result['db_sha256']);
        }

        return self::SUCCESS;
    }
}
