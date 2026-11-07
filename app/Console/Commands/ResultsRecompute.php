<?php

namespace App\Console\Commands;

use App\Exceptions\Results\ResultsException;
use App\Models\Results\ResultRecomputeRun;
use App\Services\Results\RecomputePreviewService;
use Illuminate\Console\Command;

/**
 * results:recompute {run}: applies an APPROVED recompute run (Q-003b) from the command line, for runs too large for one HTTP
 * request. It never creates or approves a run and is not scheduled: a person previews, a second permission approves, then
 * this (or the apply endpoint) executes. A run in any other state is refused.
 */
class ResultsRecompute extends Command
{
    protected $signature = 'results:recompute {run : id of an APPROVED recompute run}';

    protected $description = 'Apply an approved results recompute run (never starts or approves one)';

    public function handle(RecomputePreviewService $runs): int
    {
        $run = ResultRecomputeRun::query()->find((int) $this->argument('run'));
        if ($run === null) {
            $this->error('عملية إعادة الاحتساب غير موجودة.');

            return self::FAILURE;
        }

        try {
            $applied = $runs->apply($run);
        } catch (ResultsException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("طُبّقت عملية إعادة الاحتساب رقم {$applied->id} على {$applied->affected_count} قيداً متأثراً.");

        return self::SUCCESS;
    }
}
