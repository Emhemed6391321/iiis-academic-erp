<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Hides rows that a historical-import rollback voided (import_voided_at is set). It only adds a condition, so it
 * stacks with BranchScope instead of replacing it. Rollback and report queries use withoutGlobalScope(NotVoided::class).
 */
class NotVoided implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $builder->whereNull($model->qualifyColumn('import_voided_at'));
    }
}
