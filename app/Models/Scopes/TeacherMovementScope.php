<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/** A movement belongs to the sending and the receiving branch; a third branch never sees it (same rule as TransferBranchScope). */
class TeacherMovementScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (! Auth::check() || Auth::user()->hasGlobalAccessScope()) {
            return;
        }

        $branchId = Auth::user()->branch_id ?? -1;
        $table = $model->getTable();
        $builder->where(fn (Builder $q) => $q->where($table . '.from_branch_id', $branchId)->orWhere($table . '.to_branch_id', $branchId));
    }
}
