<?php

namespace App\Console\Commands;

use App\Services\Alerts\DeadlineAlertService;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * windows:send-deadline-alerts (US5 / FR-029..033). Idempotent: running it again at any time sends nothing twice.
 * Runs by hand or from the scheduler (routes/console.php, hourly). It needs no queue worker and no scheduler to be correct.
 */
class SendDeadlineAlerts extends Command
{
    protected $signature = 'windows:send-deadline-alerts {--dry-run : List the alerts that would be sent, and write nothing}';

    protected $description = 'Send the registration/grading deadline notices (7, 3, 1 days and the closing notice) to each branch once.';

    public function handle(DeadlineAlertService $alerts): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $rows = $alerts->run(\App\Support\InstituteClock::now(), $dryRun);

        if ($dryRun) {
            $this->line('DRY RUN: ' . count($rows) . ' alert(s) would be sent. Nothing was written.');
        } else {
            $this->info(count($rows) . ' alert(s) sent.');
        }

        foreach ($rows as $row) {
            $this->line(sprintf('  branch %d | window %d | threshold %d | ends %s | %s',
                $row['branch_id'], $row['window_id'], $row['threshold_days'], $row['end'], $row['title']));
        }

        return self::SUCCESS;
    }
}
