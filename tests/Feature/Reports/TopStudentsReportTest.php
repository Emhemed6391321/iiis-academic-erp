<?php

namespace Tests\Feature\Reports;

use App\Models\Results\ResultRelease;
use App\Models\RuleSetVersion;
use App\Services\Academic\RuleSetVersionService;
use Tests\Support\BuildsRuleSets;

/** T031/T033 (US4): top students per level from the year policy, first round passers only, behind the central-approval gate. */
class TopStudentsReportTest extends ReportsTestCase
{
    use BuildsRuleSets;

    private function q(array $q = []): string
    {
        return http_build_query($q + ['academic_year_id' => $this->yearId, 'branch_id' => $this->branchA->id]);
    }

    private function fetch(array $q = [], $user = null)
    {
        return $this->actingAs($user ?? $this->hq())->getJson('/api/v1/reports/top-students?' . $this->q($q));
    }

    private function policy(int $n, string $tie = 'DENSE'): void
    {
        $v = $this->draftFromFixture($this->yearId, 'y2018_plus', function (array $raw) use ($n, $tie) {
            $raw['policy']['reports'] = ['top_students_count' => $n, 'tie_mode' => $tie];

            return $raw;
        });
        app(RuleSetVersionService::class)->publish(RuleSetVersion::findOrFail($v));
    }

    private function students(): void
    {
        foreach ([[90, 'أ'], [85, 'ب'], [85, 'ج'], [80, 'د']] as [$pct, $name]) {
            $this->makeResult($this->branchA, ['stat' => 'PASSED', 'pct' => $pct, 'name' => $name, 'exam_total' => $pct]);
        }
        $this->makeResult($this->branchA, ['stat' => 'FAILED', 'pct' => 99, 'name' => 'راسب']);
        $this->makeResult($this->branchA, ['stat' => 'PASSED', 'pct' => 99, 'name' => 'ثانٍ', 'round' => 'SECOND']);
        $this->makeResult($this->branchA, ['stat' => 'PASSED', 'pct' => 70, 'name' => 'مستوى2', 'level' => 2]);
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED);
        $this->release($this->branchA, ResultRelease::STATE_CENTRAL_APPROVED, 'SECOND');
    }

    public function test_n_comes_from_the_year_policy_and_ties_at_the_cut_off_extend_the_list(): void
    {
        $this->policy(2);
        $this->students();

        $r = $this->fetch([], $this->hq())->assertOk();
        $level1 = collect($r->json('data.rows'))->where('level', $this->level(1)->name);

        $this->assertSame(['أ', 'ب', 'ج'], $level1->map(fn ($r) => explode(' ', $r['student_name'])[0])->values()->all(), 'N=2 dense: rank 1, then the two 85s share rank 2');
        $this->assertSame([1, 2, 2], $level1->pluck('rank')->all());
        $this->assertStringContainsString('1، 2، 2، 3', implode(' ', $r->json('data.meta.notes')), 'the tie rule is printed');
    }

    public function test_only_first_round_passers_of_an_approved_slice(): void
    {
        $this->policy(10);
        $this->students();

        $names = collect($this->fetch()->json('data.rows'))->map(fn ($r) => explode(' ', $r['student_name'])[0])->values()->all();

        $this->assertNotContains('راسب', $names);
        $this->assertNotContains('ثانٍ', $names, 'second round passers are not top students');
        $this->assertContains('مستوى2', $names, 'every level is ranked on its own');
    }

    public function test_n_follows_a_changed_policy_and_the_fallback_is_data_not_code(): void
    {
        $this->students(); // no published rule set for the year: the configured fallback applies
        config(['reports.top_students_fallback' => 1]);

        $level1 = collect($this->fetch()->json('data.rows'))->where('level', $this->level(1)->name);

        $this->assertSame(['أ'], $level1->map(fn ($r) => explode(' ', $r['student_name'])[0])->values()->all());
    }

    public function test_tie_mode_competition_from_the_policy_is_honoured(): void
    {
        $this->policy(3, 'COMPETITION');
        $this->students();

        $level1 = collect($this->fetch()->json('data.rows'))->where('level', $this->level(1)->name);

        $this->assertSame([1, 2, 2], $level1->pluck('rank')->all(), 'rank 4 (competition) is outside N=3');
    }

    public function test_the_central_approval_gate_blocks_it(): void
    {
        $this->students();
        $this->release($this->branchA, ResultRelease::STATE_BRANCH_READY);

        $this->fetch()->assertStatus(422)->assertJsonPath('code', 'NOT_CENTRALLY_APPROVED');
    }

    public function test_branch_isolation_and_permission(): void
    {
        $this->students();
        $manager = $this->userWithRole('branch_manager', $this->branchA);

        $this->fetch([], $manager)->assertOk();
        $this->fetch(['branch_id' => $this->branchB->id], $manager)->assertStatus(403);
        $this->fetch([], $this->userWithRole('hq_it_office'))->assertStatus(403);
        $this->closeModule();
        $this->fetch()->assertStatus(423);
    }
}
