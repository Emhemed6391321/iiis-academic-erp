<?php

namespace App\Services\AdminRequests\Handlers;

use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use App\Models\User;
use App\Services\Marks\UnlockService;

/**
 * GRADE_UNLOCK (feature 004): the decision of a single-cell unlock request. Runs inside AdministrativeRequestService::decide()'s
 * transaction, so the request, its AD- decision, the unlock row, the opened cell and the audit entry commit or fail together.
 */
class GradeUnlockHandler implements RequestHandler
{
    public function __construct(private readonly UnlockService $unlocks) {}

    public function handle(AdministrativeRequest $request, AdministrativeDecision $decision, User $actor, array $input = []): void
    {
        $this->unlocks->applyDecision($request, $decision, $actor);
    }
}
