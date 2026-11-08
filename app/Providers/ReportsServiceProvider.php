<?php

namespace App\Providers;

use App\Events\BranchResultsFinalized;
use App\Events\CentralResultsApproved;
use App\Events\ResultsChanged;
use App\Listeners\RefreshAggregatesOnApproval;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Feature 008 wiring, kept apart from AppServiceProvider. The listener methods are NOT named handle*, so Laravel's event
 * auto-discovery never double-registers them. HistoricalImportExecuted (feature 007) is registered by CLASS NAME: if 007 is
 * not merged yet the string simply never fires.
 */
class ReportsServiceProvider extends ServiceProvider
{
    public const HISTORICAL_IMPORT_EVENT = 'App\\Events\\HistoricalImportExecuted';

    public function boot(): void
    {
        Event::listen(BranchResultsFinalized::class, [RefreshAggregatesOnApproval::class, 'onBranchFinalized']);
        Event::listen(CentralResultsApproved::class, [RefreshAggregatesOnApproval::class, 'onCentralApproved']);
        Event::listen(ResultsChanged::class, [RefreshAggregatesOnApproval::class, 'onResultsChanged']);
        Event::listen(self::HISTORICAL_IMPORT_EVENT, [RefreshAggregatesOnApproval::class, 'onHistoricalImport']);
    }
}
