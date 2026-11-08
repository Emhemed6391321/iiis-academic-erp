<?php

namespace App\Console\Commands;

use App\Services\Reports\AggregateRebuilder;
use Illuminate\Console\Command;

/**
 * Rebuilds the derived report aggregates WITHOUT a queue worker (decision O-1): `--stale` (scheduled every five minutes) repairs
 * slices that events marked STALE or that failed; `--all` (manual only) rebuilds every slice, optionally limited by
 * `--years=1,2` / `--branches=3,4`. Idempotent; the exit code is non-zero when any slice failed.
 */
class ReportsRebuildAggregates extends Command
{
    protected $signature = 'reports:rebuild-aggregates {--all : rebuild every slice} {--stale : rebuild STALE and FAILED slices} {--years= : comma separated academic year ids} {--branches= : comma separated branch ids}';

    protected $description = 'إعادة بناء مجاميع التقارير المشتقة (لا تعتمد على عامل طوابير)';

    public function handle(AggregateRebuilder $rebuilder): int
    {
        if (! $this->option('all') && ! $this->option('stale')) {
            $this->error('حدّد --stale أو --all.');

            return self::INVALID;
        }
        $years = $this->ids('years');
        $branches = $this->ids('branches');

        $result = $this->option('all') ? $rebuilder->rebuildAll($years, $branches) : $rebuilder->rebuildStale($years, $branches);
        $this->info("اكتمل: {$result['ok']} شريحة، فشل: {$result['failed']}.");

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return ?int[] */
    private function ids(string $option): ?array
    {
        $raw = trim((string) $this->option($option));

        return $raw === '' ? null : array_values(array_filter(array_map('intval', explode(',', $raw))));
    }
}
