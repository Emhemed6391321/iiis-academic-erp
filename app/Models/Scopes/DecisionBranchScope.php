<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * READ-only branch isolation for numbered decisions (R-5, client decision): a branch sees the decisions it OWNS
 * (branch_id) and the decisions in which it is the RECEIVING branch of a transfer (counterparty_branch_id).
 * Any other branch gets nothing. Global (HQ) users are not scoped.
 */
class DecisionBranchScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (! Auth::check()) {
            return;
        }

        $user = Auth::user();
        if ($user->hasGlobalAccessScope()) {
            return;
        }

        $branchId = $user->branch_id ?? -1;
        $table = $model->getTable();
        $builder->where(function (Builder $q) use ($table, $branchId) {
            $q->where("{$table}.branch_id", $branchId)
                ->orWhere("{$table}.counterparty_branch_id", $branchId);
        });
    }
}
