<?php

namespace Tests\Feature\Academic;

use App\Models\RuleSetVersion;
use App\Services\Academic\RuleSetVersionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsRuleSets;

/** T069 / contracts/api.md "حزم القواعد": permission matrix, 404, compare, print, rules:verify. */
class RuleSetEndpointsTest extends AcademicTestCase
{
    use BuildsRuleSets;

    private const BASE = '/api/v1/academic';

    private function director()
    {
        return $this->userWithRole('hq_studies_exams_office_director');
    }

    private function draft(string $year = '2019-2020', ?callable $mutate = null): int
    {
        return $this->draftFromFixture($this->yearId($year), 'y2018_plus', $mutate);
    }

    private function publishDraft(int $id): RuleSetVersion
    {
        $this->actingAs($this->superAdmin());

        return app(RuleSetVersionService::class)->publish(RuleSetVersion::findOrFail($id));
    }

    public function test_permission_matrix(): void
    {
        $id = $this->draft();
        $yearId = $this->yearId('2020-2021');

        // no rules permission at all
        $this->actingAs($this->userWithRole('hq_it_office'));
        $this->getJson(self::BASE . '/rule-sets')->assertForbidden();
        $this->getJson(self::BASE . "/rule-versions/{$id}")->assertForbidden();

        // view only (branch manager): reads, never writes
        $this->actingAs($this->userWithRole('branch_manager', $this->branchA));
        $this->getJson(self::BASE . '/rule-sets?year_id=' . $this->yearId('2019-2020'))->assertOk();
        $this->getJson(self::BASE . "/rule-versions/{$id}")->assertOk();
        $this->postJson(self::BASE . "/rule-versions/{$id}/validate")->assertOk();
        $this->getJson(self::BASE . "/rule-versions/{$id}/print")->assertOk();
        $this->postJson(self::BASE . "/rule-sets/{$yearId}/versions", ['mode' => 'blank'])->assertForbidden();
        $this->postJson(self::BASE . "/rule-versions/{$id}/publish")->assertForbidden();
        $this->postJson(self::BASE . "/rule-versions/{$id}/withdraw", ['reason' => 'سبب كاف للسحب'])->assertForbidden();

        // view + edit without publish (US10-3): can create, cannot publish
        $this->actingAs($this->userWithRole('hq_exams_director'));
        $this->postJson(self::BASE . "/rule-sets/{$yearId}/versions", ['mode' => 'blank'])->assertCreated()->assertJsonPath('status', 'success');
        $this->postJson(self::BASE . "/rule-versions/{$id}/publish")->assertForbidden();
        $this->assertSame('DRAFT', RuleSetVersion::find($id)->status);

        // director holds all three
        $this->actingAs($this->director());
        $this->postJson(self::BASE . "/rule-versions/{$id}/publish")->assertOk()->assertJsonPath('data.status', 'PUBLISHED');
    }

    public function test_unknown_ids_are_404(): void
    {
        $this->actingAs($this->director());
        $this->getJson(self::BASE . '/rule-versions/999999')->assertNotFound();
        $this->postJson(self::BASE . '/rule-versions/999999/validate')->assertNotFound();
        $this->postJson(self::BASE . '/rule-versions/999999/publish')->assertNotFound();
        $this->postJson(self::BASE . '/rule-versions/999999/withdraw', ['reason' => 'سبب كاف للسحب'])->assertNotFound();
        $this->getJson(self::BASE . '/rule-versions/999999/print')->assertNotFound();
        $this->postJson(self::BASE . '/rule-sets/999999/versions', ['mode' => 'blank'])->assertNotFound();
        $this->getJson(self::BASE . '/rule-versions/compare?a=999999&b=999998')->assertNotFound();
    }

    public function test_list_create_show_and_validate(): void
    {
        $this->actingAs($this->director());
        $yearId = $this->yearId('2019-2020');
        $sourceId = $this->publishDraft($this->draft('2018-2019'))->id;
        $this->actingAs($this->director());

        $created = $this->postJson(self::BASE . "/rule-sets/{$yearId}/versions", ['mode' => 'copy', 'source_version_id' => $sourceId])
            ->assertCreated()->json('data');
        $this->assertSame('DRAFT', $created['status']);
        $this->assertSame(1, $created['version_no']);

        $this->postJson(self::BASE . "/rule-sets/{$yearId}/versions", ['mode' => 'copy'])->assertStatus(422);
        $this->postJson(self::BASE . "/rule-sets/{$yearId}/versions", ['mode' => 'weird'])->assertStatus(422);
        $this->postJson(self::BASE . "/rule-sets/{$yearId}/versions", ['mode' => 'blank'])->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');

        $list = $this->getJson(self::BASE . "/rule-sets?year_id={$yearId}")->assertOk()->json('data');
        $this->assertSame([$created['id']], array_column($list[0]['versions'], 'id'));

        $shown = $this->getJson(self::BASE . "/rule-versions/{$created['id']}")->assertOk()->json('data');
        $this->assertArrayHasKey('policy', $shown);
        $this->assertSame([1, 2, 3], array_map('intval', array_keys($shown['levels'])));
        $this->assertArrayHasKey('validation', $shown);

        $validation = $this->postJson(self::BASE . "/rule-versions/{$created['id']}/validate")->assertOk()->json('data');
        $this->assertSame([], $validation['errors']);
        $this->assertArrayHasKey('warnings', $validation);
    }

    public function test_publish_with_errors_is_422_with_cell_paths_and_withdraw_needs_a_reason(): void
    {
        $bad = $this->draft('2019-2020', function (array $raw): array {
            $raw['rules'][0]['max_exam'] = 50;

            return $raw;
        });
        $this->actingAs($this->director());

        $response = $this->postJson(self::BASE . "/rule-versions/{$bad}/publish")->assertStatus(422)->assertJsonPath('status', 'error');
        $this->assertContains('SPLIT_SUM_MISMATCH', array_column($response->json('errors'), 'code'));
        $this->assertArrayHasKey('path', $response->json('errors.0'));

        $ok = $this->draft('2020-2021');
        $this->postJson(self::BASE . "/rule-versions/{$ok}/publish")->assertOk();
        $this->postJson(self::BASE . "/rule-versions/{$ok}/withdraw", [])->assertStatus(422);
        $this->postJson(self::BASE . "/rule-versions/{$ok}/withdraw", ['reason' => 'سحب للمراجعة بطلب المكتب'])->assertOk()->assertJsonPath('data.status', 'DRAFT');
    }

    public function test_compare_reports_added_removed_and_changed_values(): void
    {
        $quran = (int) DB::table('subjects')->where('official_code', 1101)->value('id');
        $a = $this->draft('2018-2019');
        $b = $this->draft('2019-2020', function (array $raw): array {
            $raw['policy']['appeals']['deadline_days'] = 5;
            $raw['rules'] = array_values(array_filter($raw['rules'], fn ($r) => ! ($r['subject_id'] === 1101 && $r['enrollment_type'] === 'REGULAR')));
            foreach ($raw['rules'] as $i => $r) {
                if ($r['subject_id'] === 1102 && $r['enrollment_type'] === 'REGULAR') {
                    $raw['rules'][$i]['raise_points'] = 2;
                }
            }

            return $raw;
        });
        $this->actingAs($this->director());

        $forward = collect($this->getJson(self::BASE . "/rule-versions/compare?a={$a}&b={$b}")->assertOk()->json('data.differences'));
        $deadline = $forward->firstWhere('path', 'policy.appeals.deadline_days');
        $this->assertSame(['changed', 3, 5], [$deadline['change'], $deadline['a'], $deadline['b']]);
        $this->assertSame('removed', $forward->firstWhere('path', "rules.1.{$quran}.REGULAR.max_mark")['change']);
        $this->assertSame('changed', $forward->firstWhere('path', 'rules.1.' . DB::table('subjects')->where('official_code', 1102)->value('id') . '.REGULAR.raise_points')['change']);

        $backward = collect($this->getJson(self::BASE . "/rule-versions/compare?a={$b}&b={$a}")->assertOk()->json('data.differences'));
        $this->assertSame('added', $backward->firstWhere('path', "rules.1.{$quran}.REGULAR.max_mark")['change']);

        $same = $this->getJson(self::BASE . "/rule-versions/compare?a={$a}&b={$a}")->assertOk()->json('data.differences');
        $this->assertSame([], $same);
        $this->getJson(self::BASE . '/rule-versions/compare?a=' . $a)->assertStatus(422);
    }

    public function test_print_view_lists_every_level_for_printing(): void
    {
        $id = $this->draft();
        $this->actingAs($this->director());

        $response = $this->get(self::BASE . "/rule-versions/{$id}/print");

        $response->assertOk();
        $this->assertStringContainsString('text/html', $response->headers->get('Content-Type'));
        $html = $response->getContent();
        $this->assertStringContainsString(DB::table('subjects')->where('official_code', 1101)->value('default_name'), $html);
        $this->assertStringContainsString(DB::table('subjects')->where('official_code', 3112)->value('default_name'), $html);
        $this->assertStringContainsString('REGULAR', $html);
        $this->assertStringContainsString('INTISAB', $html);
    }

    public function test_rules_verify_detects_direct_sql_tampering(): void
    {
        $version = $this->publishDraft($this->draft());
        $this->artisan('rules:verify')->assertExitCode(0);

        DB::table('subject_rules')->where('rule_set_version_id', $version->id)->orderBy('id')->limit(1)->update(['max_mark' => 99]);

        $this->artisan('rules:verify')->expectsOutputToContain("#{$version->id}")->assertExitCode(1);
    }

    public function test_rules_verify_detects_a_modified_stored_snapshot(): void
    {
        $version = $this->publishDraft($this->draft());
        $snapshot = $version->snapshot;
        $snapshot['policy']['appeals']['deadline_days'] = 30;
        DB::table('rule_set_versions')->where('id', $version->id)->update(['snapshot' => json_encode($snapshot)]);

        $this->artisan('rules:verify')->assertExitCode(1);
    }

    public function test_there_is_no_public_freeze_endpoint(): void
    {
        foreach (Route::getRoutes() as $route) {
            $this->assertStringNotContainsStringIgnoringCase('freeze', $route->uri(), $route->uri());
            $this->assertStringNotContainsStringIgnoringCase('freeze', $route->getActionName(), $route->uri());
        }
    }
}
