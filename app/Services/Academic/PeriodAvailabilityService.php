<?php

namespace App\Services\Academic;

use App\Models\OperationalWindow;
use App\Support\InstituteClock;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * The single availability question every feature asks (INTEGRATION 2, FR-012): is this assessment period open for this
 * branch, year and level at this moment? No caching: a saved change is visible to the very next call (SC-009).
 * There is no AssessmentPeriod class; the period is the operational_windows row identified by (year, period_key).
 */
final class PeriodAvailabilityService
{
    public function isOpen(string $periodKey, int $branchId, int $academicYearId, ?int $levelOrder = null, ?CarbonInterface $at = null): bool
    {
        return $this->check($periodKey, $branchId, $academicYearId, $levelOrder, $at)['open'];
    }

    /**
     * @return array{open: bool, reason_code: string, until: ?string}
     *                                                               reason_code: OPEN, OPEN_BY_EXTENSION, NOT_CONFIGURED, DISABLED, LEVEL_NOT_IN_SCOPE, NOT_STARTED, CLOSED
     */
    public function check(string $periodKey, int $branchId, int $academicYearId, ?int $levelOrder = null, ?CarbonInterface $at = null): array
    {
        $at = $at !== null ? Carbon::instance($at) : InstituteClock::now();

        if (! in_array($periodKey, OperationalWindow::PERIOD_KEYS, true)) {
            return $this->result(false, 'NOT_CONFIGURED');
        }
        $window = OperationalWindow::forPeriod($academicYearId, $periodKey);
        if ($window === null) {
            return $this->result(false, 'NOT_CONFIGURED');
        }
        if (! $window->is_active) {
            return $this->result(false, 'DISABLED');
        }
        if (! $window->coversLevel($levelOrder)) {
            return $this->result(false, 'LEVEL_NOT_IN_SCOPE');
        }
        if ($at->lt($window->start_at)) {
            return $this->result(false, 'NOT_STARTED', $window->start_at);
        }
        if ($at->lte($window->end_at)) {
            return $this->result(true, 'OPEN', $window->end_at);
        }

        $until = $window->exceptions()
            ->where('branch_id', $branchId)
            ->where('extended_until', '>=', $at)
            ->max('extended_until');
        if ($until !== null) {
            return $this->result(true, 'OPEN_BY_EXTENSION', Carbon::parse($until));
        }

        return $this->result(false, 'CLOSED', $window->end_at);
    }

    /** @return array{open: bool, reason_code: string, until: ?string} */
    private function result(bool $open, string $reason, ?CarbonInterface $until = null): array
    {
        return ['open' => $open, 'reason_code' => $reason, 'until' => InstituteClock::iso($until)];
    }
}
