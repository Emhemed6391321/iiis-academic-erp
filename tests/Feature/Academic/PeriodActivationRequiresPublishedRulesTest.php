<?php

namespace Tests\Feature\Academic;

use App\Models\OperationalWindow;
use App\Models\RuleSetVersion;
use App\Services\Academic\AcademicYearLifecycleService;
use App\Services\Academic\RuleSetVersionService;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsRuleSets;

/** T070 / US4-5: no period except REGISTRATION opens for a year without an effective rule set. */
class PeriodActivationRequiresPublishedRulesTest extends AcademicTestCase
{
    use BuildsRuleSets;

    private int $yearId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->superAdmin());
        $this->yearId = app(AcademicYearLifecycleService::class)->create([
            'code' => '2031-2032', 'name' => 'عام 2031-2032', 'start_date' => '2031-09-01', 'end_date' => '2032-06-30',
        ])->id;
        $this->actingAs($this->userWithRole('hq_studies_exams_office_director'));
    }

    private function activate(string $key)
    {
        return $this->putJson("/api/v1/academic/years/{$this->yearId}/periods/{$key}", ['is_active' => true, 'start_at' => '2031-10-01 08:00:00', 'end_at' => '2031-10-30 14:00:00']);
    }

    public function test_activating_a_non_registration_period_without_published_rules_is_rejected(): void
    {
        foreach (array_diff(OperationalWindow::PERIOD_KEYS, ['REGISTRATION']) as $key) {
            $this->activate($key)->assertStatus(422)->assertJsonPath('code', 'NO_EFFECTIVE_RULES');
            $this->assertFalse((bool) OperationalWindow::where('academic_year_id', $this->yearId)->where('period_key', $key)->value('is_active'), $key);
        }
        $message = $this->activate('S1_EXAM')->json('message');
        $this->assertStringContainsString('إصدار قواعد منشور', $message);
    }

    public function test_a_draft_version_is_not_enough(): void
    {
        $this->draftFromFixture($this->yearId);

        $this->activate('S2_EXAM')->assertStatus(422)->assertJsonPath('code', 'NO_EFFECTIVE_RULES');
    }

    public function test_registration_is_exempt(): void
    {
        $this->activate('REGISTRATION')->assertOk()->assertJsonPath('data.is_active', true);
    }

    public function test_after_publishing_the_period_can_be_activated_and_closing_is_always_allowed(): void
    {
        $this->actingAs($this->superAdmin());
        app(RuleSetVersionService::class)->publish(RuleSetVersion::findOrFail($this->draftFromFixture($this->yearId)));
        $this->actingAs($this->userWithRole('hq_studies_exams_office_director'));

        $this->activate('S1_EXAM')->assertOk()->assertJsonPath('data.is_active', true);
        $this->putJson("/api/v1/academic/years/{$this->yearId}/periods/S1_EXAM", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
    }

    public function test_editing_dates_of_an_already_disabled_period_does_not_need_rules(): void
    {
        $this->putJson("/api/v1/academic/years/{$this->yearId}/periods/S1_EXAM", ['start_at' => '2031-10-01 08:00:00', 'end_at' => '2031-10-30 14:00:00'])
            ->assertOk()->assertJsonPath('data.is_active', false);
    }
}
