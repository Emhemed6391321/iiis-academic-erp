<?php

namespace Tests\Feature\Results;

use Illuminate\Support\Carbon;

/** T068: the requests page renders for each role in Arabic, offers only the actions the role may take, and prints no raw code. */
class EnrollmentChangesPageRenderTest extends EnrollmentChangeTestCase
{
    private const RAW = ['PENDING_HQ', 'SUGGESTED', 'APPROVED', 'APPLIED', 'REJECTED', 'CANCELLED', 'AUTO_SUGGESTED', 'MANUAL', 'EXCEPTIONAL_YEAR', 'SUSPENSION', 'WITHDRAWAL', 'TYPE_CHANGE', 'REGULAR', 'INTISAB', 'FAIL_FAIL'];

    private function body(string $page): string
    {
        return strip_tags(preg_replace('#<script.*?</script>|<style.*?</style>#s', '', $page));
    }

    private function seeded(): array
    {
        Carbon::setTestNow($this->yearStart()->addDays(5));
        $pending = (int) $this->submit('WITHDRAWAL', $this->fresh())->assertStatus(201)->json('data.id');
        $approved = $this->approved('SUSPENSION', $this->fresh());

        return [$pending, $approved];
    }

    public function test_the_branch_manager_sees_the_request_form_and_cancel_but_no_decision(): void
    {
        $this->seeded();
        $page = $this->actingAs($this->manager())->get('/enrollment-changes')->assertOk()->getContent();

        $this->assertStringContainsString('طلبات تغيير القيد', $page);
        $this->assertStringContainsString('تقديم طلب جديد', $page);
        $this->assertStringContainsString('class="btn alt cancel"', $page);
        $this->assertStringNotContainsString('class="btn decide"', $page);
        $this->assertStringNotContainsString('class="btn apply"', $page, 'the manager does not finalize a suspension');
    }

    public function test_the_exams_head_sees_the_final_suspension_button(): void
    {
        $this->seeded();
        $page = $this->actingAs($this->officer())->get('/enrollment-changes')->assertOk()->getContent();

        $this->assertSame(1, substr_count($page, 'class="btn apply"'));
        $this->assertStringContainsString('اعتماد الإيقاف نهائياً', $page);
        $this->assertStringNotContainsString('class="btn decide"', $page);
    }

    public function test_hq_sees_decision_buttons_only_for_pending_requests_and_no_raw_codes(): void
    {
        $this->seeded();
        $page = $this->actingAs($this->director())->get('/enrollment-changes')->assertOk()->getContent();

        $this->assertSame(2, substr_count($page, 'data-outcome="'), 'approve + reject for the single pending request');
        $this->assertStringContainsString('بانتظار الإدارة العامة', $page);
        $this->assertStringContainsString('معتمد ولم يُنفَّذ بعد', $page);
        $this->assertStringContainsString('سحب ملف', $page);
        $body = $this->body($page);
        foreach (self::RAW as $raw) {
            $this->assertStringNotContainsString($raw, $body, "raw code {$raw} leaked into the text");
        }
        $this->assertSame(substr_count($page, '<div'), substr_count($page, '</div>'), 'balanced divs');
    }

    public function test_filters_narrow_the_list(): void
    {
        $this->seeded();
        $page = $this->actingAs($this->director())->get('/enrollment-changes?status=APPROVED')->assertOk()->getContent();
        $this->assertSame(1, substr_count($page, '<tr data-change='));
        $page = $this->actingAs($this->director())->get('/enrollment-changes?type=WITHDRAWAL')->assertOk()->getContent();
        $this->assertSame(1, substr_count($page, '<tr data-change='));
    }
}
