<?php

namespace App\Services\AdminRequests\Handlers;

use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use App\Models\User;

/**
 * Effect of a decided administrative request. Called by AdministrativeRequestService::decide() INSIDE the decision
 * transaction, after the decision row exists: throwing rolls back the decision, its number and the status change.
 * $decision->outcome tells APPROVED from REJECTED.
 */
interface RequestHandler
{
    public function handle(AdministrativeRequest $request, AdministrativeDecision $decision, User $actor, array $input = []): void;
}
