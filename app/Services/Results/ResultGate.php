<?php

namespace App\Services\Results;

use App\Exceptions\Results\GateDenied;
use App\Models\Results\ResultRelease;
use App\Models\StudentEnrollment;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * The single answer to "may this be shown / issued / done for this branch, year and round yet?" (SC-003). Documents (006),
 * reports (008), rollover and appeals ask here and never look at release rows themselves.
 *
 *   GENERAL_SHEET                                               >= BRANCH_READY
 *   PASS_FAIL_LISTS, SUCCESS_SHEETS, OFFICIAL_DOCUMENTS, ROLLOVER >= CENTRAL_APPROVED
 *   APPEAL_FILING                                               = ANNOUNCED and now <= appeal_deadline_at (the value stored at announcement)
 */
class ResultGate
{
    public const GENERAL_SHEET = 'GENERAL_SHEET';
    public const PASS_FAIL_LISTS = 'PASS_FAIL_LISTS';
    public const SUCCESS_SHEETS = 'SUCCESS_SHEETS';
    public const OFFICIAL_DOCUMENTS = 'OFFICIAL_DOCUMENTS';
    public const ROLLOVER = 'ROLLOVER';
    public const APPEAL_FILING = 'APPEAL_FILING';

    /** capability => the lowest release state that opens it */
    public const REQUIRED_STATE = [
        self::GENERAL_SHEET => ResultRelease::STATE_BRANCH_READY,
        self::PASS_FAIL_LISTS => ResultRelease::STATE_CENTRAL_APPROVED,
        self::SUCCESS_SHEETS => ResultRelease::STATE_CENTRAL_APPROVED,
        self::OFFICIAL_DOCUMENTS => ResultRelease::STATE_CENTRAL_APPROVED,
        self::ROLLOVER => ResultRelease::STATE_CENTRAL_APPROVED,
        self::APPEAL_FILING => ResultRelease::STATE_ANNOUNCED,
    ];

    public function release(int $branchId, int $yearId, string $round): ?ResultRelease
    {
        return ResultRelease::withoutGlobalScopes()->where('branch_id', $branchId)->where('academic_year_id', $yearId)->where('round', $round)->first();
    }

    public function stateOf(int $branchId, int $yearId, string $round): string
    {
        return $this->release($branchId, $yearId, $round)?->state ?? ResultRelease::STATE_NONE;
    }

    public function allows(int $branchId, int $yearId, string $round, string $capability, ?CarbonInterface $at = null): bool
    {
        try {
            $this->assert($branchId, $yearId, $round, $capability, $at);

            return true;
        } catch (GateDenied) {
            return false;
        }
    }

    /** @throws GateDenied */
    public function assert(int $branchId, int $yearId, string $round, string $capability, ?CarbonInterface $at = null): void
    {
        $required = self::REQUIRED_STATE[$capability] ?? throw new InvalidArgumentException("قدرة غير معروفة: {$capability}");
        $release = $this->release($branchId, $yearId, $round);
        $state = $release?->state ?? ResultRelease::STATE_NONE;

        if (array_search($state, ResultRelease::STATES, true) < array_search($required, ResultRelease::STATES, true)) {
            throw GateDenied::for($capability, $state, $required);
        }
        if ($capability === self::APPEAL_FILING && $release?->appeal_deadline_at !== null && ($at ?? now())->greaterThan($release->appeal_deadline_at)) {
            throw GateDenied::deadlinePassed($capability, $state, $required, $release->appeal_deadline_at->toIso8601String());
        }
    }

    /** The same question for one enrollment (the branch and year are the enrollment's own). */
    public function allowsEnrollment(int $enrollmentId, string $round, string $capability, ?CarbonInterface $at = null): bool
    {
        $enrollment = StudentEnrollment::withoutGlobalScopes()->find($enrollmentId);

        return $enrollment !== null && $this->allows((int) $enrollment->branch_id, (int) $enrollment->academic_year_id, $round, $capability, $at);
    }

    /** @throws GateDenied */
    public function assertEnrollment(int $enrollmentId, string $round, string $capability, ?CarbonInterface $at = null): void
    {
        $enrollment = StudentEnrollment::withoutGlobalScopes()->findOrFail($enrollmentId);
        $this->assert((int) $enrollment->branch_id, (int) $enrollment->academic_year_id, $round, $capability, $at);
    }
}
