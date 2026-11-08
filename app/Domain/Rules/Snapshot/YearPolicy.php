<?php

namespace App\Domain\Rules\Snapshot;

/**
 * Year-level policy (rule_set_versions.policy, schema year-policy.schema.json). Shape is validated by
 * PolicyShapeValidator before a snapshot is built; fromArray only fills defaults for optional keys.
 */
final readonly class YearPolicy
{
    /**
     * @param  GradeBand[]  $gradeBands
     * @param  array<int, int>  $expectedTotals  level => hundredths
     * @param  array<string, ?int>  $absenceLimitByType
     * @param  array<string, mixed>  $repeat
     * @param  array<string, mixed>  $appeals
     * @param  array<string, mixed>  $supplementary
     * @param  string[]  $centralPeriodKeys
     */
    public function __construct(
        public int $schemaVersion,
        public string $roundingMode,
        public array $gradeBands,
        public array $expectedTotals,
        public string $overallPass,
        public bool $secondRoundEnabled,
        public ?int $maxFailedSubjects,
        public array $absenceLimitByType,
        public string $excusedAbsenceTreatment,
        public string $failOutcome,
        public array $repeat,
        public array $appeals,
        public array $supplementary,
        public bool $requireMedicalReport,
        public ?int $intisabMinAge,
        public array $centralPeriodKeys,
        public ?int $suspensionWindowDays,
        public ?int $topStudentsCount,
        public string $tieMode,
        public ?int $intisabRenewalDays = null,
    ) {}

    /** @param array<string, mixed> $p */
    public static function fromArray(array $p): self
    {
        $second = $p['second_round'] ?? [];

        return new self(
            schemaVersion: (int) ($p['schema_version'] ?? 1),
            roundingMode: (string) ($p['total_rounding']['mode'] ?? 'HALF_UP'),
            gradeBands: array_map(
                fn (array $b) => new GradeBand((string) $b['key'], (string) $b['label'], (int) $b['from_bp']),
                array_values($p['grade_bands'] ?? []),
            ),
            expectedTotals: array_map('intval', $p['expected_totals'] ?? []),
            overallPass: (string) ($p['overall_pass'] ?? 'ALL_SUBJECTS'),
            secondRoundEnabled: (bool) ($second['enabled'] ?? false),
            maxFailedSubjects: isset($second['max_failed_subjects']) ? (int) $second['max_failed_subjects'] : null,
            absenceLimitByType: array_map(fn ($v) => $v === null ? null : (int) $v, $second['absence_limit_by_type'] ?? []),
            excusedAbsenceTreatment: (string) ($second['excused_absence_treatment'] ?? 'SECOND_ROUND'),
            failOutcome: (string) ($second['fail_outcome'] ?? 'REPEAT_YEAR_ANY_FAIL'),
            repeat: $p['repeat'] ?? [],
            appeals: $p['appeals'] ?? [],
            supplementary: $p['supplementary'] ?? ['enabled' => false, 'max_subjects' => null],
            requireMedicalReport: (bool) ($p['exemption']['require_medical_report'] ?? false),
            intisabMinAge: isset($p['registration_age']['intisab_min_age']) ? (int) $p['registration_age']['intisab_min_age'] : null,
            centralPeriodKeys: array_values($p['central_approval']['required_period_keys'] ?? []),
            suspensionWindowDays: isset($p['enrollment_changes']['suspension_window_days']) ? (int) $p['enrollment_changes']['suspension_window_days'] : null,
            topStudentsCount: isset($p['reports']['top_students_count']) ? (int) $p['reports']['top_students_count'] : null,
            tieMode: (string) ($p['reports']['tie_mode'] ?? 'DENSE'),
            intisabRenewalDays: isset($p['enrollment_changes']['intisab_renewal_days']) ? (int) $p['enrollment_changes']['intisab_renewal_days'] : null,
        );
    }
}
