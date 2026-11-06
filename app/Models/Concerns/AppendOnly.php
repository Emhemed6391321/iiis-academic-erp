<?php

namespace App\Models\Concerns;

use App\Models\Builders\AppendOnlyBuilder;

/**
 * Marks a model as append-only at the Eloquent query-builder layer.
 */
trait AppendOnly
{
    public function newEloquentBuilder($query)
    {
        return new AppendOnlyBuilder($query);
    }
}
