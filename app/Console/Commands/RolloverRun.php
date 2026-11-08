<?php

namespace App\Console\Commands;

use App\Exceptions\Results\ResultsException;
use App\Models\Results\RolloverRun as Run;
use App\Services\Rollover\RolloverExecutor;
use Illuminate\Console\Command;

/**
 * rollover:run {run}: continues a STARTED rollover run from the command line until nothing is pending (large branches, or
 * resuming after an interruption). It never plans, starts or reverts a run - a person does that with a numbered decision - and it is
 * not scheduled. Safe to run twice or after a killed process: the executor only handles PENDING items.
 */
class RolloverRun extends Command
{
    protected $signature = 'rollover:run {run : id of a RUNNING rollover run} {--seconds=0 : stop after this many seconds (0 = until done)}';

    protected $description = 'Continue a started yearly rollover run until it is finished (never starts one)';

    public function handle(RolloverExecutor $executor): int
    {
        $run = Run::withoutGlobalScopes()->find((int) $this->argument('run'));
        if ($run === null) {
            $this->error('تشغيل الترحيل غير موجود.');

            return self::FAILURE;
        }

        $limit = (int) $this->option('seconds');
        $started = microtime(true);
        try {
            do {
                $progress = $executor->advance($run, 4000);
                $this->line(sprintf('%d%% - تم %d، أخطاء %d، متبقٍّ %d', $progress['percent'], $progress['done'], $progress['errors'], $progress['pending']));
            } while ($progress['pending'] > 0 && ($limit === 0 || microtime(true) - $started < $limit));
        } catch (ResultsException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('الحالة: ' . $progress['status_label']);

        return $progress['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
