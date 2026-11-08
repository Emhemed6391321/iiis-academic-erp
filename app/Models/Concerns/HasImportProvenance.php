<?php

namespace App\Models\Concerns;

use App\Models\Scopes\NotVoided;
use Illuminate\Database\Eloquent\Builder;

/**
 * Feature 007: provenance of rows created by a historical import (import_batch_id, import_row_id, import_voided_at).
 * Adds the NotVoided global scope and the imported() scope. Applied to students, student_enrollments, mark_sheets,
 * marks, enrollment_results and subject_results.
 */
trait HasImportProvenance
{
    protected static function bootHasImportProvenance(): void
    {
        static::addGlobalScope(new NotVoided());
    }

    /**
     * Data-safety audit (007): rows a rollback voided. Queries that drop ALL global scopes (to bypass the branch scope on purpose)
     * must add this back wherever the rows feed a result, a document, a roster, a rollover or a list.
     */
    public function scopeImportVisible(Builder $query): Builder
    {
        return $query->whereNull($this->qualifyColumn('import_voided_at'));
    }

    /** Rows that came from an import batch (optionally one batch). */
    public function scopeImported(Builder $query, ?int $batchId = null): Builder
    {
        $query->whereNotNull($this->qualifyColumn('import_batch_id'));

        return $batchId === null ? $query : $query->where($this->qualifyColumn('import_batch_id'), $batchId);
    }
}
