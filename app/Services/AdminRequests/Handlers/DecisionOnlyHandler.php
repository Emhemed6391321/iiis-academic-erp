<?php

namespace App\Services\AdminRequests\Handlers;

use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use App\Models\User;

/**
 * The effect (if any) was already applied by an existing workflow (transfer, status change, ...) or is consumed later
 * through consumed_at (legacy approved-request numbers). The decision itself IS the deliverable.
 */
class DecisionOnlyHandler implements RequestHandler
{
    public function handle(AdministrativeRequest $request, AdministrativeDecision $decision, User $actor, array $input = []): void
    {
        // intentionally empty
    }
}
