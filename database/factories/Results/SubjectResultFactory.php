<?php

namespace Database\Factories\Results;

use App\Models\Results\SubjectResult;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test fixture: a COMPUTED first-round PASS. branch_id, enrollment_id and subject_id must be supplied by the caller.
 *
 * @extends Factory<SubjectResult>
 */
class SubjectResultFactory extends Factory
{
    protected $model = SubjectResult::class;

    public function definition(): array
    {
        return [
            'round' => 'FIRST',
            'source' => SubjectResult::SOURCE_COMPUTED,
            'state' => SubjectResult::STATE_COMPUTED,
            'outcome' => SubjectResult::OUTCOME_PASS,
            'computed_at' => now(),
        ];
    }

    public function outcome(string $outcome): static
    {
        return $this->state(['outcome' => $outcome]);
    }
}
