<?php

namespace App\Services\AdminRequests\Handlers;

use App\Models\AdministrativeDecision;
use App\Models\AdministrativeRequest;
use App\Models\User;
use App\Services\Enrollment\EnrollmentChangeService;

/**
 * EXCEPTIONAL_YEAR, ENROLLMENT_SUSPENSION, ENROLLMENT_RESUME, FILE_WITHDRAWAL, NEXT_YEAR_TYPE_CHANGE (feature 005 US5/US6).
 * Deciding has NO effect on any enrollment (FR-025): the handler only mirrors the decision onto the domain row of
 * enrollment_change_requests, whichever screen the decision came from. The effect happens later, once, in EnrollmentChangeService::apply().
 * A request with no domain row (an EXCEPTIONAL_YEAR filed from the generic requests screen) stays decision-only.
 */
class EnrollmentChangeHandler implements RequestHandler
{
    public function handle(AdministrativeRequest $request, AdministrativeDecision $decision, User $actor, array $input = []): void
    {
        app(EnrollmentChangeService::class)->recordDecision($request, $decision, $actor);
    }
}
