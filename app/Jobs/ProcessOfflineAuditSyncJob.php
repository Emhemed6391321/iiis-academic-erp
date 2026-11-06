<?php

namespace App\Jobs;

use App\Models\SystemAuditTrail;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessOfflineAuditSyncJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * @var array<int> List of staged audit trail IDs or empty for all pending
     */
    public array $stagedIds;

    /**
     * Create a new job instance.
     */
    public function __construct(array $stagedIds = [])
    {
        $this->stagedIds = $stagedIds;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        DB::transaction(function () {
            // Retrieve staged records ordered by client timestamp (staged_at)
            $query = SystemAuditTrail::withoutGlobalScopes()
                ->where('is_offline_staged', true);

            if (!empty($this->stagedIds)) {
                $query->whereIn('id', $this->stagedIds);
            }

            $stagedRecords = $query->orderBy('staged_at', 'asc')
                ->orderBy('id', 'asc')
                ->get();

            if ($stagedRecords->isEmpty()) {
                return;
            }

            foreach ($stagedRecords as $record) {
                app(\App\Services\Audit\AuditLedger::class)->promoteStaged((int) $record->id);
            }

            Log::info("ProcessOfflineAuditSyncJob: successfully inserted {$stagedRecords->count()} offline audit records into canonical ledger.");
        });
    }
}
