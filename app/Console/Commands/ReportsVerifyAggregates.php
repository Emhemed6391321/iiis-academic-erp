<?php

namespace App\Console\Commands;

use App\Services\Reports\AggregateVerifier;
use Illuminate\Console\Command;

/**
 * Compares stored aggregates with a live recount (SC-002). A difference marks the slice STALE and exits 1; the next scheduled
 * `reports:rebuild-aggregates --stale` repairs it. Read-only on results.
 */
class ReportsVerifyAggregates extends Command
{
    protected $signature = 'reports:verify-aggregates {--sample= : verify only N random slices} {--all : verify every slice (default when no sample is given)}';

    protected $description = 'التحقق من مطابقة مجاميع التقارير المخزنة للعدّ الحي';

    public function handle(AggregateVerifier $verifier): int
    {
        $sample = $this->option('all') || $this->option('sample') === null ? null : max(1, (int) $this->option('sample'));
        $r = $verifier->verify($sample);
        $this->info("فُحصت {$r['checked']} شريحة؛ مختلفة: {$r['different']}؛ تعذّر فحصها: {$r['failed']}.");

        return ($r['different'] > 0 || $r['failed'] > 0) ? self::FAILURE : self::SUCCESS;
    }
}
