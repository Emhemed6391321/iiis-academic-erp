<?php

namespace App\Services\AdminRequests\Handlers;

use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use App\Models\User;

/**
 * EXCEPTIONAL_YEAR (US4.4): the decision is the deliverable of this feature. The effect (the exceptional year itself)
 * is applied and consumed later by feature 005 through administrative_requests.consumed_at, so nothing is changed here.
 */
class ExceptionalYearHandler implements RequestHandler
{
    public function handle(AdministrativeRequest $request, AdministrativeDecision $decision, User $actor, array $input = []): void
    {
        // intentionally empty: decision only
    }
}
