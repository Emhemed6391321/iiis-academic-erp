<?php

namespace Tests\Feature\Rollover;

use App\Models\Results\RolloverRun;

/**
 * T095: the console renders in Arabic RTL with no raw codes, shows the two-failed-years rows coloured, the blocked list with its
 * reasons, the progress, the reconciliation and the overdue board; the buttons it offers follow the permissions.
 */
class RolloverPageRenderTest extends RolloverTestCase
{
    private function url(array $extra = []): string
    {
        return '/rollover?' . http_build_query(['from_year' => $this->yearId, 'to_year' => $this->yearBId, 'branch' => $this->branchA->id] + $extra);
    }

    private function codes(): array
    {
        return ['PROMOTE', 'REPEAT', 'GRADUATE', 'BLOCKED', 'TWO_CONSECUTIVE_FAILS', 'NOT_CENTRAL_APPROVED', 'INCOMPLETE', 'OPEN_APPEAL', 'DROPOUT', 'PENDING_CHANGE_REQUEST', 'COMPLETED_WITH_ERRORS', 'PLANNED', 'RUNNING'];
    }

    public function test_the_preview_page_renders_rtl_arabic_with_the_blocked_list_and_coloured_rows(): void
    {
        $this->cohortWorld();
        $twice = $this->enrolledAfter(['REPEAT'], 'REPEAT');
        $this->enrollIn($this->yearId, $this->branchA);

        $html = $this->actingAs($this->director())->get($this->url())->assertOk()->getContent();

        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString('الترحيل السنوي', $html);
        $this->assertStringContainsString('class="twofail', $html);
        $this->assertStringContainsString('رسوب عامين متتاليين', $html);
        $this->assertStringContainsString('النتيجة غير مكتملة', $html);
        $this->assertStringContainsString('data-enrollment="' . $twice->id . '"', $html);
        $this->assertStringContainsString('اعتماد الخطة', $html);
        foreach ($this->codes() as $code) {
            $this->assertStringNotContainsString('>' . $code . '<', $html, "raw code {$code} must not be shown");
        }
    }

    public function test_a_page_without_choices_explains_what_to_do(): void
    {
        $this->actingAs($this->director())->get('/rollover')->assertOk()->assertSee('اختر عام المصدر');
    }

    public function test_a_branch_without_central_approval_shows_the_reason_instead_of_an_error(): void
    {
        $this->enrolled('PROMOTED');

        $this->actingAs($this->director())->get($this->url())->assertOk()->assertSee('لا يُرحَّل الفرع قبل الاعتماد المركزي لنتائجه');
    }

    public function test_the_running_and_finished_states_show_progress_reconciliation_and_actions(): void
    {
        $this->cohortWorld();
        $this->enrolled('PROMOTED');
        $run = $this->startRun($this->plan());

        $html = $this->actingAs($this->director())->get($this->url())->assertOk()->getContent();
        $this->assertStringContainsString('id="btn-advance"', $html);
        $this->assertStringContainsString('id="btn-pause"', $html);
        $this->assertStringContainsString('قيد التنفيذ', $html);
        $this->assertStringNotContainsString('id="btn-start"', $html);

        $this->finish($run);
        $html = $this->actingAs($this->director())->get($this->url())->assertOk()->getContent();
        $this->assertStringContainsString('تقرير المطابقة', $html);
        $this->assertStringContainsString('متوازن', $html);
        $this->assertStringContainsString('id="btn-revert"', $html);
        $this->assertStringContainsString('تقرير المطابقة للطباعة', $html);
        $this->assertStringContainsString('مكتمل', $html);
    }

    public function test_an_item_in_error_offers_a_retry_and_is_listed_first(): void
    {
        ['repeat' => $repeat, 'promoted' => $promoted] = $this->cohortWorld();
        app(\App\Services\Academic\EnrollmentLedger::class)->create([
            'student_id' => $repeat->student_id, 'academic_year_id' => $this->yearBId, 'study_year_id' => $this->level(3)->id,
            'branch_id' => $this->branchA->id, 'enrollment_type' => 'REGULAR', 'source' => 'MANUAL',
        ]);
        $this->finish($this->startRun($this->plan()));

        $html = $this->actingAs($this->director())->get($this->url())->assertOk()->getContent();

        $this->assertStringContainsString('class="btn alt retry"', $html);
        $this->assertStringContainsString('مكتمل مع أخطاء', $html);
        $this->assertLessThan(strpos($html, 'data-enrollment="' . $promoted->id . '"'), strpos($html, 'data-enrollment="' . $repeat->id . '"'), 'the item in error is listed before the others');
    }

    public function test_buttons_follow_the_permissions(): void
    {
        $this->cohortWorld();
        $run = $this->plan();
        $planner = $this->userWithPermissions(['rollover.plan'], $this->branchA);
        $runner = $this->userWithPermissions(['rollover.plan', 'rollover.run'], $this->branchA);

        $html = $this->actingAs($planner)->get($this->url())->assertOk()->getContent();
        $this->assertStringNotContainsString('id="btn-start"', $html);
        $this->assertStringContainsString('id="btn-plan"', $html);

        $html = $this->actingAs($runner)->get($this->url())->assertOk()->getContent();
        $this->assertStringContainsString('id="btn-start"', $html);
        $this->assertStringNotContainsString('id="btn-revert"', $html);
        $this->assertStringNotContainsString('id="year-close"', $html);
        $this->assertSame(RolloverRun::STATUS_PLANNED, $run->fresh()->status, 'viewing changes nothing');
    }

    public function test_the_central_user_sees_the_overdue_board_and_the_year_close_box(): void
    {
        RolloverRun::withoutGlobalScopes()->create(['branch_id' => $this->branchB->id, 'from_year_id' => $this->yearId, 'to_year_id' => $this->yearBId, 'status' => 'RUNNING', 'deadline_at' => now()->subDays(3)]);
        $this->enrollIn($this->yearId, $this->branchA);

        $html = $this->actingAs($this->director())->get($this->url())->assertOk()->getContent();

        $this->assertStringContainsString('id="overdue-board"', $html);
        $this->assertStringContainsString($this->branchB->name, $html);
        $this->assertStringContainsString('id="year-close"', $html);
        $this->assertStringContainsString('فروع لم يكتمل ترحيلها', $html);
        $this->assertStringContainsString('id="btn-close-year"', $html);
    }

    public function test_divs_are_balanced(): void
    {
        $this->cohortWorld();
        $html = $this->actingAs($this->director())->get($this->url())->assertOk()->getContent();

        $this->assertSame(preg_match_all('/<div\b/i', $html), preg_match_all('/<\/div\s*>/i', $html));
        $view = file_get_contents(resource_path('views/results/rollover.blade.php'));
        $this->assertSame(preg_match_all('/<div\b/i', $view), preg_match_all('/<\/div\s*>/i', $view));
    }
}
