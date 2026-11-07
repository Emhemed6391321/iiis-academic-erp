<?php

namespace App\Services\AdminRequests\Handlers;

use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use App\Models\User;

/** Placeholder for types owned by later features (GRADE_UNLOCK, RESULTS_APPROVAL): deciding has no side effect yet. */
class NullHandler implements RequestHandler
{
    public function handle(AdministrativeRequest $request, AdministrativeDecision $decision, User $actor, array $input = []): void
    {
        // intentionally empty
    }
}
