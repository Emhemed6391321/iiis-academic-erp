<?php

namespace Database\Factories\Marks;

use App\Models\Marks\MarkSheet;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * Test fixture: a DRAFT sheet. Override branch_id / academic_year_id / study_level_id / subject_id / period_key as needed;
 * the defaults point at existing rows so the foreign keys hold. Created without the branch scope side effects.
 *
 * @extends Factory<MarkSheet>
 */
class MarkSheetFactory extends Factory
{
    protected $model = MarkSheet::class;

    public function definition(): array
    {
        return [
            'branch_id' => DB::table('branches')->orderBy('id')->value('id'),
            'academic_year_id' => DB::table('academic_years')->orderByDesc('is_current')->orderBy('id')->value('id'),
            'study_level_id' => DB::table('study_years')->orderBy('level_order')->value('id'),
            'subject_id' => DB::table('subjects')->orderBy('id')->value('id'),
            'period_key' => 'S1_EXAM',
            'source' => MarkSheet::SOURCE_ENTRY,
            'round' => 'FIRST',
            'component' => MarkSheet::COMPONENT_EXAM,
            'requires_central' => false,
            'status' => MarkSheet::STATUS_DRAFT,
            'reapproval' => false,
            'version' => 1,
        ];
    }

    public function central(): static
    {
        return $this->state(['requires_central' => true]);
    }

    public function status(string $status): static
    {
        return $this->state(['status' => $status]);
    }
}
