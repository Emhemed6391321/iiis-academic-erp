<?php

namespace Tests\Feature\Results;

use App\Models\Results\Appeal;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/** T061: the appeals page renders for each role in Arabic, shows only the actions the role may take, and prints no raw code. */
class AppealsPageRenderTest extends ResultsTestCase
{
    use BuildsAppeals;

    private function seeded(): int
    {
        Storage::fake('local');
        $s = $this->announcedWorld();
        [$id] = $this->escalatedAppeal($s['fail1']);
        $failAll = $this->failedSubjects($s['failAll']);
        $this->file($s['failAll'], [$failAll[0]])->assertStatus(201);

        return $id;
    }

    public function test_the_branch_officer_sees_the_review_sheet_and_the_branch_manager_the_filing_form(): void
    {
        $this->seeded();

        $page = $this->actingAs($this->reviewer())->get('/appeals')->assertOk()->getContent();
        $this->assertStringContainsString('الطعون على النتائج', $page);
        $this->assertStringContainsString('مراجعة الفرع', $page);
        $this->assertStringContainsString('class="btn alt save-review"', $page);
        $this->assertStringNotContainsString('class="d-decision"', $page);

        $manager = $this->actingAs($this->filer())->get('/appeals')->assertOk()->getContent();
        $this->assertStringContainsString('تقديم طعن جديد', $manager);
        $this->assertStringNotContainsString('class="btn alt save-review"', $manager);
    }

    public function test_hq_sees_the_decision_form_only_for_escalated_appeals_and_no_raw_codes(): void
    {
        $this->seeded();
        $page = $this->actingAs($this->director())->get('/appeals')->assertOk()->getContent();

        $this->assertSame(1, substr_count($page, 'class="btn decide"'), 'only the escalated appeal can be decided');
        $this->assertStringContainsString('محال إلى الإدارة العامة', $page);
        $this->assertStringContainsString('مقدّم', $page);
        $body = strip_tags(preg_replace('#<script.*?</script>|<style.*?</style>#s', '', $page));
        foreach (['ESCALATED', 'UNDER_REVIEW', 'FILED', 'DECIDED', 'CORRECTION', 'CONFIRMED', 'PENDING'] as $raw) {
            $this->assertStringNotContainsString($raw, $body, "raw code {$raw} leaked into the text");
        }
        $this->assertSame(substr_count($page, '<div'), substr_count($page, '</div>'), 'balanced divs');
    }

    public function test_the_status_filter_narrows_the_list(): void
    {
        $this->seeded();
        $page = $this->actingAs($this->director())->get('/appeals?status=ESCALATED')->assertOk()->getContent();
        $this->assertSame(1, substr_count($page, '<tr data-appeal='));
        $this->assertSame(2, Appeal::withoutGlobalScopes()->count());
    }

    public function test_the_additive_migration_is_idempotent(): void
    {
        $migration = require database_path('migrations/2026_12_11_000001_add_report_file_and_mark_to_appeals.php');
        $migration->up();
        $migration->up();
        foreach (['filing_reason', 'report_file_path', 'report_file_name', 'report_file_mime', 'report_file_hash'] as $column) {
            $this->assertTrue(Schema::hasColumn('appeals', $column), $column);
        }
        $this->assertTrue(Schema::hasColumn('appeal_subjects', 'mark_id'));
    }
}
