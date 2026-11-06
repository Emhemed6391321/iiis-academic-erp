<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * A student transfer belongs to two branches: the sending one and the receiving one.
 * Both must see it; a third branch must not. No authenticated user (queue, scheduler, console)
 * and GLOBAL-scope roles are never restricted, exactly like BranchScope.
 */
class TransferBranchScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (!Auth::check()) {
            return;
        }

        $user = Auth::user();
        if ($user->hasGlobalAccessScope()) {
            return;
        }

        $branchId = $user->branch_id ?? -1;
        $table = $model->getTable();

        $builder->where(function (Builder $q) use ($table, $branchId) {
            $q->where($table . '.from_branch_id', $branchId)
              ->orWhere($table . '.to_branch_id', $branchId);
        });
    }
}
