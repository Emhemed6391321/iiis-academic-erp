<?php

namespace Tests\Feature\Reports;

use App\Exceptions\Results\GateDenied;
use App\Models\Results\ResultRelease;
use App\Services\Results\ResultGate;

/** T027 / US5: named lists are blocked until central approval, through the ONE gate of 005 (SC-003). */
class ListsGateTest extends ReportsTestCase
{
    private function q(array $q = []): string
    {
        return http_build_query($q + ['academic_year_id' => $this->yearId, 'branch_id' => $this->branchA->id, 'round' => 'FIRST']);
    }

    private function fetch(string $list, array $q = [], $user = null)
    {
        return $this->actingAs($user ?? $this->hq())->getJson('/api/v1/reports/lists/' . $list . '?' . $this->q($q));
    }

    private function fixture(string $state): void
    {
        $this->makeResult($this->branchA, ['stat' => 'PASSED', 'name' => 'أحمد', 'pct' => 88.5]);
        $this->makeResult($this->branchA, ['stat' => 'PASSED', 'name' => 'بلال', 'pct' => 70]);
        $this->makeResult($this->branchA, ['stat' => 'FAILED', 'name' => 'جابر', 'pct' => 20]);
        $this->release($this->branchA, $state);
    }

    public function test_passed_and_failed_lists_are_refused_before_central_approval_with_an_arabic_reason(): void
    {
        $this->fixture(ResultRelease::STATE_BRANCH_READY);

        foreach (['passed', 'failed'] as $list) {
            $this->fetch($list)->assertStatus(422)->assertJsonPath('code', 'NOT_CENTRALLY_APPROVED')->assertJsonPath('success', false)
                ->assertJsonPath('status', 'error');
            $this->assertNotSame('', trim((string) $this->fetch($list)->json('message')));
        }
    }

    public function test_after_central_approval_the_lists_are_produced(): void
    {
        $this->fixture(ResultRelease::STATE_CENTRAL_APPROVED);

        $passed = $this->fetch('passed')->assertOk();
        $this->assertSame(2, $passed->json('data.pagination.total'));
        $this->assertEqualsCanonicalizing(['أحمد', 'بلال'], collect($passed->json('data.rows'))->map(fn ($r) => explode(' ', $r['student_name'])[0])->all());
        $this->assertSame(1, $this->fetch('failed')->assertOk()->json('data.pagination.total'));
        $this->fetch('passed', [], $this->userWithRole('branch_manager', $this->branchA))->assertOk();
    }

    public function test_the_lists_ask_the_gate_with_the_right_capability_and_never_rederive_approval(): void
    {
        $this->fixture(ResultRelease::STATE_NONE);
        $calls = [];
        $this->mock(ResultGate::class, function ($mock) use (&$calls): void {
            $mock->shouldReceive('assert')->andReturnUsing(function (...$args) use (&$calls): void {
                $calls[] = $args;
            });
        });

        $this->fetch('passed')->assertOk();
        $this->fetch('failed')->assertOk();
        $this->fetch('general-result')->assertOk();

        $this->assertSame([$this->branchA->id, $this->yearId, 'FIRST', 'PASS_FAIL_LISTS'], $calls[0]);
        $this->assertSame('PASS_FAIL_LISTS', $calls[1][3]);
        $this->assertSame('GENERAL_SHEET', $calls[2][3]);
    }

    public function test_a_gate_denial_from_005_is_translated_to_the_report_error(): void
    {
        $this->fixture(ResultRelease::STATE_CENTRAL_APPROVED);
        $this->mock(ResultGate::class, fn ($m) => $m->shouldReceive('assert')->andThrow(GateDenied::for('PASS_FAIL_LISTS', 'BRANCH_READY', 'CENTRAL_APPROVED')));

        $this->fetch('passed')->assertStatus(422)->assertJsonPath('code', 'NOT_CENTRALLY_APPROVED');
    }

    public function test_general_result_is_allowed_after_branch_final_before_central_approval(): void
    {
        $this->fixture(ResultRelease::STATE_BRANCH_READY);

        $r = $this->fetch('general-result')->assertOk();

        $this->assertSame(3, $r->json('data.pagination.total'));
        $this->assertSame(['PRELIMINARY'], collect($r->json('data.rows'))->pluck('approval_state')->unique()->values()->all());
        $this->fetch('passed')->assertStatus(422);
    }

    public function test_general_result_is_refused_before_the_branch_finalised(): void
    {
        $this->fixture(ResultRelease::STATE_NONE);

        $this->fetch('general-result')->assertStatus(422);
    }

    public function test_the_central_user_is_bound_by_the_same_gate(): void
    {
        $this->fixture(ResultRelease::STATE_BRANCH_READY);

        $this->fetch('passed', [], $this->superAdmin())->assertStatus(422)->assertJsonPath('code', 'NOT_CENTRALLY_APPROVED');
    }

    public function test_only_name_and_numbers_are_shown_never_the_national_id_or_the_address(): void
    {
        $this->fixture(ResultRelease::STATE_CENTRAL_APPROVED);
        $nid = \App\Models\Student::withoutGlobalScopes()->orderBy('id')->get()->last()->national_id;

        $r = $this->fetch('passed')->assertOk();
        $json = $r->getContent();

        $this->assertStringNotContainsString((string) $nid, $json);
        foreach (['national_id', 'address', 'phone', 'birth_date', 'mother_name'] as $secret) {
            $this->assertStringNotContainsString($secret, $json, $secret);
        }
        $row = $r->json('data.rows.0');
        $this->assertArrayHasKey('student_name', $row);
        $this->assertArrayHasKey('academic_number', $row);
        $this->assertArrayHasKey('seat_number', $row);
        $this->assertArrayHasKey('level', $row);
    }

    public function test_the_context_carries_year_branch_round_and_level_metadata(): void
    {
        $this->fixture(ResultRelease::STATE_CENTRAL_APPROVED);
        $this->makeResult($this->branchA, ['level' => 2, 'name' => 'ياسر']);

        $r = $this->fetch('passed', ['study_level_id' => $this->level(1)->id])->assertOk();

        $this->assertSame(2, $r->json('data.pagination.total'), 'the level filter narrows the list');
        $this->assertSame($this->branchA->name, $r->json('data.meta.context.branch'));
        $this->assertSame('FIRST', $r->json('data.meta.context.round'));
        $this->assertSame($this->year($this->yearId)->name, $r->json('data.meta.context.academic_year'));
        $this->assertNotNull($r->json('data.meta.context.round_label'));
    }

    public function test_lists_are_paginated_to_at_most_two_hundred(): void
    {
        $this->fixture(ResultRelease::STATE_CENTRAL_APPROVED);

        $this->fetch('passed', ['per_page' => 1])->assertOk()->assertJsonPath('data.pagination.per_page', 1)->assertJsonPath('data.pagination.last_page', 2);
        $this->fetch('passed', ['per_page' => 201])->assertStatus(422);
    }

    public function test_isolation_own_ok_foreign_403_central_must_name_a_branch(): void
    {
        $this->fixture(ResultRelease::STATE_CENTRAL_APPROVED);
        $this->makeResult($this->branchB, ['name' => 'سالم']);
        $this->release($this->branchB, ResultRelease::STATE_CENTRAL_APPROVED);
        $manager = $this->userWithRole('branch_manager', $this->branchA);

        $this->fetch('passed', [], $manager)->assertOk();
        $this->fetch('passed', ['branch_id' => $this->branchB->id], $manager)->assertStatus(403);
        $names = collect($this->fetch('passed', ['branch_id' => $this->branchA->id], $manager)->json('data.rows'))->pluck('student_name')->implode(' ');
        $this->assertStringNotContainsString('سالم', $names);

        $this->actingAs($this->hq())->getJson('/api/v1/reports/lists/passed?academic_year_id=' . $this->yearId)->assertStatus(422);
        $this->actingAs($this->userWithRole('hq_it_office'))->getJson('/api/v1/reports/lists/passed?' . $this->q())->assertStatus(403);
        $this->closeModule();
        $this->fetch('passed')->assertStatus(423);
    }
}
