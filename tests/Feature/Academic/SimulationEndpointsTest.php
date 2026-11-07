<?php

namespace Tests\Feature\Academic;

use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsRuleSets;
use Tests\Unit\Rules\RuleFixtures;

/** T096 / contracts/api.md "المعاينة والمحاكاة": permissions and validation of the simulation endpoints. */
class SimulationEndpointsTest extends AcademicTestCase
{
    use BuildsRuleSets;

    private const BASE = '/api/v1/academic';

    private int $versionId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->versionId = $this->draftFromFixture($this->yearId('2019-2020'));
    }

    private function body(array $override = []): array
    {
        $marks = [];
        foreach (RuleFixtures::marksSubjects('marks/transcript_2023_24_round2.json') as $code => $data) {
            $marks[(string) $code] = $data;
        }

        return array_replace(['level' => 3, 'enrollment_type' => 'REGULAR', 'round' => 'SECOND', 'marks' => $marks, 'flags' => ['medical_report' => false]], $override);
    }

    public function test_branch_users_may_simulate_but_cannot_save_or_delete_cases(): void
    {
        $this->actingAs($this->userWithRole('branch_manager', $this->branchA));

        $this->postJson(self::BASE . "/rule-versions/{$this->versionId}/simulate", $this->body())->assertOk();
        $this->getJson(self::BASE . '/simulation-cases')->assertOk();
        $caseId = $this->seedGoldenCase();
        $this->postJson(self::BASE . "/simulation-cases/{$caseId}/run", ['version_id' => $this->versionId])->assertOk();

        $this->postJson(self::BASE . '/simulation-cases', $this->body(['name' => 'x']))->assertForbidden();
        $this->deleteJson(self::BASE . "/simulation-cases/{$caseId}")->assertForbidden();
        $this->assertSame(1, DB::table('rule_simulation_cases')->count());
    }

    public function test_a_user_without_rules_view_cannot_simulate(): void
    {
        $this->actingAs($this->userWithRole('hq_student_affairs'));

        $this->postJson(self::BASE . "/rule-versions/{$this->versionId}/simulate", $this->body())->assertForbidden();
        $this->getJson(self::BASE . '/simulation-cases')->assertForbidden();
    }

    public function test_guests_are_rejected(): void
    {
        $this->postJson(self::BASE . "/rule-versions/{$this->versionId}/simulate", $this->body())->assertUnauthorized();
    }

    public function test_validation_errors_are_422(): void
    {
        $this->actingAs($this->userWithRole('hq_studies_exams_office_director'));
        $url = self::BASE . "/rule-versions/{$this->versionId}/simulate";

        $this->postJson($url, [])->assertStatus(422);
        $this->postJson($url, $this->body(['round' => 'THIRD']))->assertStatus(422);
        $this->postJson($url, $this->body(['enrollment_type' => 'GUEST']))->assertStatus(422);
        $this->postJson($url, $this->body(['level' => 0]))->assertStatus(422);
        $this->postJson($url, $this->body(['marks' => []]))->assertStatus(422);
        $this->postJson($url, $this->body(['marks' => ['abc' => ['total_only' => 5]]]))->assertStatus(422);
        $this->postJson($url, $this->body(['marks' => ['3101' => ['absence' => 'MAYBE']]]))->assertStatus(422);
        $this->postJson($url, $this->body(['marks' => ['3101' => ['total_only' => 'lots']]]))->assertStatus(422);
        $this->postJson($url . '?compare_with=999999', $this->body())->assertStatus(422);
        $this->postJson($url . '?compare_with=abc', $this->body())->assertStatus(422);
        $this->postJson(self::BASE . '/rule-versions/999999/simulate', $this->body())->assertNotFound();
    }

    public function test_a_level_without_rules_in_the_version_is_a_422_not_an_empty_verdict(): void
    {
        $this->actingAs($this->userWithRole('hq_studies_exams_office_director'));

        $this->postJson(self::BASE . "/rule-versions/{$this->versionId}/simulate", $this->body(['level' => 9]))
            ->assertStatus(422)->assertJsonPath('code', 'NO_RULES_FOR_LEVEL');
    }

    public function test_case_validation_and_run_validation(): void
    {
        $this->actingAs($this->userWithRole('hq_studies_exams_office_director'));
        $caseId = $this->seedGoldenCase();

        $this->postJson(self::BASE . '/simulation-cases', $this->body())->assertStatus(422); // no name
        $this->postJson(self::BASE . '/simulation-cases', $this->body(['name' => 'ok', 'round' => 'X']))->assertStatus(422);
        $this->postJson(self::BASE . "/simulation-cases/{$caseId}/run", [])->assertStatus(422);
        $this->postJson(self::BASE . "/simulation-cases/{$caseId}/run", ['version_id' => 999999])->assertStatus(422);
        $this->postJson(self::BASE . '/simulation-cases/999999/run', ['version_id' => $this->versionId])->assertNotFound();
        $this->deleteJson(self::BASE . '/simulation-cases/999999')->assertNotFound();
    }
}
