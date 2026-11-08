<?php

namespace App\Console\Commands;

use App\Jobs\GenerateIssuedDocumentJob;
use App\Models\DocumentBatch;
use Illuminate\Console\Command;

/**
 * documents:process-batch (feature 006 T069, scheduled every minute; INTEGRATION O-3: no queue worker). Processes pending batches
 * synchronously, and resumes a batch left PROCESSING for more than 10 minutes by a process that died (already issued students are
 * skipped, never issued twice).
 */
class DocumentsProcessBatch extends Command
{
    protected $signature = 'documents:process-batch {--limit=5 : most batches handled in one run}';

    protected $description = 'Issue the official documents of pending batches (no queue worker needed)';

    public function handle(): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $handled = 0;

        $ids = DocumentBatch::query()
            ->where(fn ($q) => $q->where('status', DocumentBatch::STATUS_PENDING)
                ->orWhere(fn ($stuck) => $stuck->where('status', DocumentBatch::STATUS_PROCESSING)->where('updated_at', '<', now()->subMinutes(10))))
            ->orderBy('id')->limit($limit)->pluck('id');

        foreach ($ids as $id) {
            GenerateIssuedDocumentJob::dispatchSync((int) $id);
            $handled++;
        }

        $this->info("تمت معالجة {$handled} دفعة.");

        return self::SUCCESS;
    }
}
