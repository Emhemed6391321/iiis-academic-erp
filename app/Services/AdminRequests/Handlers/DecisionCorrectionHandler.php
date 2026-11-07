<?php

namespace App\Services\AdminRequests\Handlers;

use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * DECISION_CORRECTION (FR-026): a correction is a LATER numbered decision that points at the one it corrects.
 * DecisionIssuer::createDecision stores payload.supersedes_decision_id on the new decision; this handler refuses a
 * correction whose target does not exist. The throw rolls back the decision, its number and the status change.
 */
class DecisionCorrectionHandler implements RequestHandler
{
    public function handle(AdministrativeRequest $request, AdministrativeDecision $decision, User $actor, array $input = []): void
    {
        $targetId = (int) ($request->payload['supersedes_decision_id'] ?? 0);

        if ($targetId < 1 || ! AdministrativeDecision::withoutGlobalScopes()->whereKey($targetId)->exists()) {
            throw ValidationException::withMessages([
                'supersedes_decision_id' => 'القرار المراد تصحيحه غير موجود.',
            ]);
        }
    }
}
