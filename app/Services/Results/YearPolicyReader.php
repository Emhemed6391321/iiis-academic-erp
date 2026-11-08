<?php

namespace App\Services\Results;

use App\Domain\Rules\Snapshot\YearPolicy;

/**
 * The only place 005 reads the year policy of a rule-set snapshot, and only through the canonical paths of INTEGRATION 4.2
 * (second_round.*, repeat.*, appeals.*, supplementary.*). Pure: no database, no clock. Every value is data of the year,
 * never a constant of this code (Constitution II).
 */
final readonly class YearPolicyReader
{
    public function __construct(private YearPolicy $policy) {}

    /** Unexcused-absence limit for the enrollment type; null = no limit configured. */
    public function absenceLimit(string $enrollmentType): ?int
    {
        return $this->policy->absenceLimitByType[$enrollmentType] ?? null;
    }

    /** second_round.excused_absence_treatment: SECOND_ROUND | SPECIAL_EXAM. */
    public function excusedAbsenceTreatment(): string
    {
        return $this->policy->excusedAbsenceTreatment;
    }

    /** second_round.fail_outcome (D3). */
    public function failOutcome(): string
    {
        return $this->policy->failOutcome;
    }

    /** repeat.max_consecutive_by_type: how many consecutive failed years the type tolerates; null = unlimited. */
    public function maxConsecutiveFails(string $enrollmentType): ?int
    {
        $max = $this->policy->repeat['max_consecutive_by_type'][$enrollmentType] ?? null;

        return $max === null ? null : (int) $max;
    }

    /** @return array{enabled: bool, count: int, then: ?string} repeat.exceptional_year (Q-005a) */
    public function exceptionalYear(): array
    {
        $raw = $this->policy->repeat['exceptional_year'] ?? [];

        return [
            'enabled' => (bool) ($raw['enabled'] ?? false),
            'count' => (int) ($raw['count'] ?? 0),
            'then' => isset($raw['then']) ? (string) $raw['then'] : null,
        ];
    }

    /** enrollment_changes.intisab_renewal_days (M-20): days after the rollover in which the branch confirms a PROVISIONAL Intisab follow-up; null = not configured (nothing expires). */
    public function intisabRenewalDays(): ?int
    {
        return $this->policy->intisabRenewalDays;
    }

    /** enrollment_changes.suspension_window_days: days from the year start in which a suspension may be requested; null = not configured. */
    public function suspensionWindowDays(): ?int
    {
        return $this->policy->suspensionWindowDays;
    }

    /** registration_age.intisab_min_age of this year (Q-005b, P-5): never a constant of the code; null = not configured. */
    public function intisabMinAge(): ?int
    {
        return $this->policy->intisabMinAge;
    }

    public function supplementaryEnabled(): bool
    {
        return (bool) ($this->policy->supplementary['enabled'] ?? false);
    }

    public function supplementaryMaxSubjects(): ?int
    {
        $max = $this->policy->supplementary['max_subjects'] ?? null;

        return $max === null ? null : (int) $max;
    }
}
