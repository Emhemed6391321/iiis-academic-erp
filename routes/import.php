<?php

use App\Http\Controllers\Api\Import\BatchController;
use App\Http\Controllers\Api\Import\CodeMapController;
use App\Http\Controllers\Api\Import\ReviewController;
use App\Http\Controllers\Api\Import\TemplateController;
use Illuminate\Support\Facades\Route;

/*
 | Historical import (feature 007), included from routes/api.php INSIDE the authenticated /api/v1 group.
 | Every route: auth (outer group) -> module `historical_import` (423 MODULE_CLOSED while closed) -> central-role
 | policy (a branch user gets 403 even holding a permission) -> the one permission it names (contracts/routes.md).
 | The story phases add their routes here; tests/Feature/Import/ImportAccessTest walks every route of the group.
 */
Route::prefix('import')
    ->middleware(['module.closed:historical_import', 'can:import-central,App\Models\Import\ImportBatch'])
    ->group(function () {
        Route::get('/templates', [TemplateController::class, 'index'])->middleware('permission:import.view');
        Route::get('/templates/{type}/download', [TemplateController::class, 'download'])->middleware('permission:import.view');

        // Code tables: there is deliberately NO delete route; a line is deactivated with a written reason.
        Route::get('/code-maps', [CodeMapController::class, 'index'])->middleware('permission:import.codes.manage');
        Route::post('/code-maps', [CodeMapController::class, 'store'])->middleware('permission:import.codes.manage');
        Route::get('/code-maps/options', [CodeMapController::class, 'options'])->middleware('permission:import.codes.manage');
        Route::get('/code-maps/unmapped-subjects', [CodeMapController::class, 'unmappedSubjects'])->middleware('permission:import.codes.manage');
        Route::post('/code-maps/bulk-link-subjects', [CodeMapController::class, 'bulkLinkSubjects'])->middleware('permission:import.codes.manage');
        Route::get('/code-maps/{id}', [CodeMapController::class, 'show'])->whereNumber('id')->middleware('permission:import.codes.manage');
        Route::put('/code-maps/{id}', [CodeMapController::class, 'update'])->whereNumber('id')->middleware('permission:import.codes.manage');
        Route::post('/code-maps/{id}/deactivate', [CodeMapController::class, 'deactivate'])->whereNumber('id')->middleware('permission:import.codes.manage');

        Route::post('/batches', [BatchController::class, 'store'])->middleware('permission:import.upload');
        Route::get('/batches', [BatchController::class, 'index'])->middleware('permission:import.view');
        Route::get('/batches/{id}', [BatchController::class, 'show'])->whereNumber('id')->middleware('permission:import.view');
        Route::get('/batches/{id}/rows', [BatchController::class, 'rows'])->whereNumber('id')->middleware('permission:import.view');
        Route::post('/batches/{id}/run-slice', [BatchController::class, 'runSlice'])->whereNumber('id')->middleware('permission:import.execute');
        Route::get('/batches/{id}/issues/report', [BatchController::class, 'issuesReport'])->whereNumber('id')->middleware('permission:import.view');
        Route::post('/batches/{id}/resubmit', [BatchController::class, 'resubmit'])->whereNumber('id')->middleware('permission:import.upload');
        Route::get('/batches/{id}/discrepancies', [ReviewController::class, 'discrepancies'])->whereNumber('id')->middleware('permission:import.discrepancies.review');
    });
