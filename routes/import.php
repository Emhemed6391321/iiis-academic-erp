<?php

use App\Http\Controllers\Api\Import\BatchController;
use App\Http\Controllers\Api\Import\CodeMapController;
use App\Http\Controllers\Api\Import\LegacyNumberController;
use App\Http\Controllers\Api\Import\ReviewController;
use App\Http\Controllers\Api\Import\TemplateController;
use Illuminate\Support\Facades\Route;

/*
 | Historical import (feature 007), included from routes/api.php INSIDE the authenticated /api/v1 group.
 | Every route: auth (outer group) -> module `historical_import` (423 MODULE_CLOSED while closed) -> central-role
 | policy (a branch user gets 403 even holding a permission) -> the one permission it names (contracts/routes.md).
 | The story phases add their routes here; tests/Feature/Import/ImportAccessTest walks every route of the group.
 */
// US8: the legacy study number search is for everyone who may view students (branch users included, through BranchScope);
// it is NOT behind the import module switch or the central-role policy. It is read-only: no route edits or deletes a number.
Route::get('/import/students/search', [LegacyNumberController::class, 'search'])->middleware('permission:students.view');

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

        Route::get('/inbox', [LegacyNumberController::class, 'inbox'])->middleware('permission:import.upload');

        Route::post('/batches', [BatchController::class, 'store'])->middleware('permission:import.upload');
        Route::get('/batches', [BatchController::class, 'index'])->middleware('permission:import.view');
        Route::get('/batches/{id}', [BatchController::class, 'show'])->whereNumber('id')->middleware('permission:import.view');
        Route::get('/batches/{id}/rows', [BatchController::class, 'rows'])->whereNumber('id')->middleware('permission:import.view');
        Route::post('/batches/{id}/run-slice', [BatchController::class, 'runSlice'])->whereNumber('id')->middleware('permission:import.execute');
        Route::get('/batches/{id}/issues/report', [BatchController::class, 'issuesReport'])->whereNumber('id')->middleware('permission:import.view');
        Route::get('/batches/{id}/original', [BatchController::class, 'original'])->whereNumber('id')->middleware('permission:import.view');
        Route::post('/batches/{id}/resubmit', [BatchController::class, 'resubmit'])->whereNumber('id')->middleware('permission:import.upload');
        Route::get('/batches/{id}/matches', [ReviewController::class, 'matchesList'])->whereNumber('id')->middleware('permission:import.matches.resolve');
        Route::post('/batches/{id}/matches/{row}/resolve', [ReviewController::class, 'resolve'])->whereNumber('id')->whereNumber('row')->middleware('permission:import.matches.resolve');
        Route::get('/batches/{id}/summary', [ReviewController::class, 'summary'])->whereNumber('id')->middleware('permission:import.view');
        Route::post('/batches/{id}/approve', [ReviewController::class, 'approve'])->whereNumber('id')->middleware('permission:import.approve');
        Route::post('/batches/{id}/reject', [ReviewController::class, 'reject'])->whereNumber('id')->middleware('permission:import.approve');
        Route::post('/batches/{id}/execute', [BatchController::class, 'execute'])->whereNumber('id')->middleware('permission:import.execute');
        Route::post('/batches/{id}/rollback', [BatchController::class, 'rollback'])->whereNumber('id')->middleware('permission:import.rollback');
        Route::get('/batches/{id}/discrepancies', [ReviewController::class, 'discrepancies'])->whereNumber('id')->middleware('permission:import.discrepancies.review');
        Route::get('/batches/{id}/discrepancies/report', [ReviewController::class, 'discrepancyReport'])->whereNumber('id')->middleware('permission:import.discrepancies.review');
        Route::post('/discrepancies/{id}/review', [ReviewController::class, 'reviewDiscrepancy'])->whereNumber('id')->middleware('permission:import.discrepancies.review');
    });
