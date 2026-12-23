<?php

namespace App\Models\Scopes;

use App\Models\Teachers\Teacher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * A teacher is seen by the primary branch and by every branch with an open additional posting. Used on `teachers` and on the tables of
 * the teacher's file (they carry teacher_id). No authenticated user and GLOBAL-scope roles are never restricted, like BranchScope.
 */
class TeacherVisibilityScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (! Auth::check() || Auth::user()->hasGlobalAccessScope()) {
            return;
        }

        $branchId = Auth::user()->branch_id ?? -1;
        $column = $model->getTable() . ($model instanceof Teacher ? '.id' : '.teacher_id');
        $builder->where(function (Builder $q) use ($column, $branchId) {
            $q->whereIn($column, DB::table('teachers')->where('branch_id', $branchId)->select('id'))
                ->orWhereIn($column, DB::table('teacher_postings')->where('branch_id', $branchId)->where('active_slot', 1)->select('teacher_id'));
        });
    }
}
