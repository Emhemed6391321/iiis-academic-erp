<?php

namespace Database\Factories\Marks;

use App\Models\Marks\Mark;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test fixture: an EMPTY required cell. mark_sheet_id, enrollment_id and branch_id must be supplied by the caller.
 *
 * @extends Factory<Mark>
 */
class MarkFactory extends Factory
{
    protected $model = Mark::class;

    public function definition(): array
    {
        return [
            'raw_value' => null,
            'entry_status' => Mark::EMPTY,
            'is_required' => true,
            'roster_state' => Mark::ROSTER_ACTIVE,
            'version' => 1,
        ];
    }

    public function value(float $value): static
    {
        return $this->state(['raw_value' => $value, 'entry_status' => Mark::VALUE]);
    }
}
