<?php

namespace App\Console\Commands;

use App\Services\Rollover\IntisabRenewalService;
use Illuminate\Console\Command;

/**
 * results:close-intisab-renewals (scheduled daily, no queue worker needed; M-20): every PROVISIONAL Intisab follow-up still unconfirmed
 * after its year's window becomes DISCONTINUED through the enrollment ledger (audited, never deleted). A year whose policy sets no
 * window is skipped. Idempotent; --dry-run lists what would be closed and writes nothing.
 */
class CloseIntisabRenewals extends Command
{
    protected $signature = 'results:close-intisab-renewals {--dry-run : list the enrollments that would be closed without changing anything}';

    protected $description = 'Treat unconfirmed Intisab renewals past the year-policy window as discontinued';

    public function handle(IntisabRenewalService $renewals): int
    {
        $dry = (bool) $this->option('dry-run');
        $r = $renewals->closeExpired($dry);
        $this->info(($dry ? 'تجربة بلا كتابة: ' : '') . 'قيود انتهت مهلتها: ' . count($r['candidates']) . ($dry ? '' : '، أُغلق: ' . $r['closed']) . '، متجاهَل لعدم ضبط المهلة: ' . $r['skipped_unconfigured']);
        if ($dry && $r['candidates'] !== []) {
            $this->line('أرقام القيود: ' . implode(', ', $r['candidates']));
        }

        return self::SUCCESS;
    }
}
