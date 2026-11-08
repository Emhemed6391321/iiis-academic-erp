<?php

namespace App\Providers;

use App\Events\BranchResultsFinalized;
use App\Events\CentralResultsApproved;
use App\Events\HistoricalImportExecuted;
use App\Events\ResultsChanged;
use App\Listeners\RefreshAggregatesOnApproval;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Feature 008 wiring, kept apart from AppServiceProvider. The listener methods are NOT named handle*, so Laravel's event
 * auto-discovery never double-registers them. HistoricalImportExecuted is feature 007's real event class.
 */
class ReportsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(BranchResultsFinalized::class, [RefreshAggregatesOnApproval::class, 'onBranchFinalized']);
        Event::listen(CentralResultsApproved::class, [RefreshAggregatesOnApproval::class, 'onCentralApproved']);
        Event::listen(ResultsChanged::class, [RefreshAggregatesOnApproval::class, 'onResultsChanged']);
        Event::listen(HistoricalImportExecuted::class, [RefreshAggregatesOnApproval::class, 'onHistoricalImport']);
    }
}
