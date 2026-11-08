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

    /** Rows that came from an import batch (optionally one batch). */
    public function scopeImported(Builder $query, ?int $batchId = null): Builder
    {
        $query->whereNotNull($this->qualifyColumn('import_batch_id'));

        return $batchId === null ? $query : $query->where($this->qualifyColumn('import_batch_id'), $batchId);
    }
}
