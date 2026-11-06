<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * For tables with a student_id but no branch_id of their own: a row belongs to the branch of its student.
 * The student lookup uses the query builder (not the Student model), so Student's own BranchScope and
 * soft-delete state never recurse into or hide rows here. No authenticated user and GLOBAL-scope roles
 * are never restricted, exactly like BranchScope.
 */
class StudentBranchScope implements Scope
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

        $builder->whereIn(
            $model->getTable() . '.student_id',
            DB::table('students')->where('branch_id', $branchId)->select('id')
        );
    }
}
