<?php

namespace App\Listeners;

use App\Events\CentralResultsApproved;
use App\Services\Academic\NoEffectiveRuleSet;
use App\Services\Academic\RuleSetResolver;
use App\Services\Academic\RuleSetVersionService;
use Illuminate\Support\Facades\Log;

/**
 * Freezes the effective PUBLISHED rule-set version of the year when its results are centrally approved
 * (contracts/audit-and-events.md 2). Idempotent; with no effective version it logs and throws, because results must
 * never be approved without rules.
 */
final class FreezeRuleSetOnCentralApproval
{
    public function __construct(
        private readonly RuleSetResolver $resolver,
        private readonly RuleSetVersionService $versions,
    ) {}

    public function handle(CentralResultsApproved $event): void
    {
        $version = $this->resolver->effectiveVersion($event->academicYearId);
        if ($version === null) {
            Log::error('Central approval without an effective rule set', [
                'academic_year_id' => $event->academicYearId, 'approval_ref' => $event->approvalRef, 'release_id' => $event->releaseId,
            ]);

            throw new NoEffectiveRuleSet($event->academicYearId);
        }

        $this->versions->freeze($version, $event->approvalRef, $event->approvedBy);
    }
}
