<?php

namespace App\Console\Commands;

use App\Services\Rollover\RolloverRunService;
use Illuminate\Console\Command;

/**
 * rollover:warn-overdue (scheduled daily, no queue worker needed): one BranchNotice per overdue branch per day, none for a
 * completed rollover. The HQ board (GET /rollover/overdue) lists the same runs. Idempotent within a day.
 */
class RolloverWarnOverdue extends Command
{
    protected $signature = 'rollover:warn-overdue';

    protected $description = 'Warn branches whose yearly rollover is past its deadline (one notice per branch per day)';

    public function handle(RolloverRunService $runs): int
    {
        $count = $runs->warnOverdue();
        $this->info("أُرسل {$count} إنذار تأخر ترحيل.");

        return self::SUCCESS;
    }
}
