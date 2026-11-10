<?php

namespace Tests\Feature\Academic;

use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;

/** The default rules of a year that has none: an editable draft, also for a year whose code matches no pack label. */
class DefaultRulesInstallTest extends AcademicTestCase
{
    private const BASE = '/api/v1/academic';

    private function year(string $code, bool $locked = false): int
    {
        return (int) DB::table('academic_years')->insertGetId([
            'name' => 'عام ' . $code, 'code' => $code, 'start_date' => '2026-09-01', 'end_date' => '2027-06-30',
            'is_current' => false, 'is_locked' => $locked, 'status' => $locked ? 'LOCKED' : 'ACTIVE', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_a_year_typed_the_other_way_round_gets_the_rules_of_its_starting_year_as_an_editable_draft(): void
    {
        $this->actingAs($this->superAdmin());
        $yearId = $this->year('2027-2026م');

        $res = $this->postJson(self::BASE . "/rule-sets/{$yearId}/default-rules")->assertStatus(201);

        $versionId = (int) $res->json('data.id');
        $version = DB::table('rule_set_versions')->where('id', $versionId)->first();
        $this->assertSame('DRAFT', $version->status);
        $this->assertSame($yearId, (int) DB::table('rule_sets')->where('id', $version->rule_set_id)->value('academic_year_id'));
        $this->assertGreaterThan(20, DB::table('subject_rules')->where('rule_set_version_id', $versionId)->count());
        $this->assertNotEmpty(json_decode($version->policy, true)['grade_bands'] ?? []);

        // the draft is editable like any other: the policy can be saved
        $policy = json_decode($version->policy, true);
        $this->putJson(self::BASE . "/rule-versions/{$versionId}/policy", ['policy' => $policy, 'row_version' => (int) $version->row_version])->assertOk();
    }

    public function test_a_second_request_is_refused_and_nothing_is_added(): void
    {
        $this->actingAs($this->superAdmin());
        $yearId = $this->year('2027-2026');
        $this->postJson(self::BASE . "/rule-sets/{$yearId}/default-rules")->assertStatus(201);
        $rules = DB::table('subject_rules')->count();

        $this->postJson(self::BASE . "/rule-sets/{$yearId}/default-rules")->assertStatus(422)->assertJsonPath('code', 'ALREADY_HAS_VERSION');
        $this->assertSame($rules, DB::table('subject_rules')->count());
    }

    public function test_a_year_after_every_pack_takes_the_latest_one_and_a_closed_year_is_refused(): void
    {
        $this->actingAs($this->superAdmin());
        $future = $this->year('2031-2032');
        $this->postJson(self::BASE . "/rule-sets/{$future}/default-rules")->assertStatus(201);

        $closed = $this->year('2030-2031', true);
        $this->postJson(self::BASE . "/rule-sets/{$closed}/default-rules")->assertStatus(422)->assertJsonPath('code', 'YEAR_CLOSED');
        $this->assertFalse(DB::table('rule_sets')->where('academic_year_id', $closed)->exists());
    }

    public function test_a_user_without_the_edit_permission_is_refused(): void
    {
        $yearId = $this->year('2027-2026');
        $this->actingAs($this->userWithRole('branch_manager'));

        $this->postJson(self::BASE . "/rule-sets/{$yearId}/default-rules")->assertStatus(403);
    }
}
