<?php

namespace App\Http\Controllers\Api\Marks\Concerns;

use App\Models\Branch;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

trait ResolvesBranch
{
    /** A branch user always works in their own branch (naming another one is a 404); HQ must name the branch. */
    private function resolveBranch(Request $request, mixed $requested): int
    {
        $user = $request->user();
        if (! $user->hasGlobalAccessScope()) {
            if ($requested !== null && (int) $requested !== (int) $user->branch_id) {
                abort(404);
            }

            return (int) $user->branch_id;
        }
        if ($requested === null || ! Branch::withoutGlobalScopes()->whereKey((int) $requested)->exists()) {
            throw ValidationException::withMessages(['branch_id' => 'حدّد الفرع.']);
        }

        return (int) $requested;
    }
}
