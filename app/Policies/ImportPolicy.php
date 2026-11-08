<?php

namespace App\Policies;

use App\Models\User;

/**
 * The historical import is a headquarters operation: a user with a branch scope is refused on every import route even
 * if a permission was granted to them by mistake (separation of duties; the permission check runs after this one).
 * Used as route middleware `can:import-central,App\Models\Import\ImportBatch`.
 */
class ImportPolicy
{
    public function importCentral(User $user): bool
    {
        return $user->hasGlobalAccessScope();
    }
}
