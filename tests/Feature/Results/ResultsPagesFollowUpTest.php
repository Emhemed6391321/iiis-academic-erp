<?php

namespace Tests\Feature\Results;

use App\Models\Results\EnrollmentResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;

/** Follow-up fixes of the results pages: rollover board gating, results round filter and paging, Arabic validation lines. */
class ResultsPagesFollowUpTest extends ResultsTestCase
{
    public function test_overdue_board_and_year_close_box_need_rollover_plan(): void
    {
        $this->openResultsModule();
        DB::table('rollover_runs')->insert([
            'branch_id' => $this->branchA->id, 'from_year_id' => $this->yearId, 'to_year_id' => $this->yearBId, 'status' => 'RUNNING',
            'deadline_at' => now()->subDays(3), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $renewalOnly = $this->userWithPermissions(['enrollment_changes.request', 'year.close'], null, 'GLOBAL_SCOPE');
        $page = $this->actingAs($renewalOnly)->get('/rollover?from_year=' . $this->yearId . '&to_year=' . $this->yearBId)->assertOk()->getContent();
        $this->assertStringNotContainsString('id="overdue-board"', $page);
        $this->assertStringNotContainsString('id="year-close"', $page);

        $planner = $this->userWithPermissions(['rollover.plan', 'year.close'], null, 'GLOBAL_SCOPE');
        $page = $this->actingAs($planner)->get('/rollover?from_year=' . $this->yearId . '&to_year=' . $this->yearBId)->assertOk()->getContent();
        $this->assertStringContainsString('id="overdue-board"', $page);
        $this->assertStringContainsString('id="year-close"', $page);
    }

    public function test_results_page_filters_by_round_and_pages(): void
    {
        $this->publishBothYears();
        $this->openResultsModule();
        $first = $this->enrollIn($this->yearId, $this->branchA);
        $second = $this->enrollIn($this->yearId, $this->branchA);
        EnrollmentResult::factory()->outcome('PROMOTED')->create(['enrollment_id' => $first->id, 'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId]);
        EnrollmentResult::factory()->outcome('PROMOTED')->create(['enrollment_id' => $second->id, 'branch_id' => $this->branchA->id, 'academic_year_id' => $this->yearId, 'round' => 'SECOND']);
        $user = $this->resultsUser('branch_exams_officer', $this->branchA);

        $page = $this->actingAs($user)->get("/results?year={$this->yearId}")->assertOk()->getContent();
        $this->assertStringContainsString('data-enrollment="' . $first->id . '"', $page);
        $this->assertStringNotContainsString('data-enrollment="' . $second->id . '"', $page);
        $this->assertStringContainsString('عدد القيود: 1', $page);

        $page = $this->actingAs($user)->get("/results?year={$this->yearId}&round=SECOND")->assertOk()->getContent();
        $this->assertStringContainsString('data-enrollment="' . $second->id . '"', $page);
        $this->assertStringNotContainsString('data-enrollment="' . $first->id . '"', $page);
    }

    public function test_validation_messages_are_arabic_when_the_locale_is_ar(): void
    {
        app()->useLangPath(dirname(__DIR__, 3) . '/lang');
        app()->setLocale('ar');
        $v = validator(['name' => ''], ['name' => 'required']);
        $this->assertSame('الاسم مطلوب.', $v->errors()->first('name'));
        $this->assertNotSame('validation.required', Lang::get('validation.required'));
    }
}
