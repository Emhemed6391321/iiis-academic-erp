<?php

namespace Database\Factories\Results;

use App\Models\Results\EnrollmentResult;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test fixture: a COMPUTED first-round result. branch_id, academic_year_id and enrollment_id must be supplied by the
 * caller. Provenance columns stay NULL unless the test sets them (an imported official row has none).
 *
 * @extends Factory<EnrollmentResult>
 */
class EnrollmentResultFactory extends Factory
{
    protected $model = EnrollmentResult::class;

    public function definition(): array
    {
        return [
            'round' => EnrollmentResult::ROUND_FIRST,
            'source' => EnrollmentResult::SOURCE_COMPUTED,
            'state' => EnrollmentResult::STATE_COMPUTED,
            'outcome' => EnrollmentResult::OUTCOME_PROMOTED,
            'unexcused_absences' => 0,
            'computed_at' => now(),
        ];
    }

    public function outcome(string $outcome): static
    {
        return $this->state(['outcome' => $outcome]);
    }

    public function round(string $round): static
    {
        return $this->state(['round' => $round]);
    }

    public function imported(): static
    {
        return $this->state(['source' => EnrollmentResult::SOURCE_IMPORTED_OFFICIAL, 'rule_set_version_id' => null, 'engine_version' => null, 'inputs_hash' => null]);
    }
}
