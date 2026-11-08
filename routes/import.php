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

        Route::get('/code-maps', [CodeMapController::class, 'index'])->middleware('permission:import.codes.manage');

        Route::get('/batches', [BatchController::class, 'index'])->middleware('permission:import.view');
        Route::get('/batches/{id}', [BatchController::class, 'show'])->whereNumber('id')->middleware('permission:import.view');
        Route::get('/batches/{id}/discrepancies', [ReviewController::class, 'discrepancies'])->whereNumber('id')->middleware('permission:import.discrepancies.review');
    });
