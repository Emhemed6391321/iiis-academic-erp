<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicReviewItem;
use App\Models\RuleSimulationCase;
use App\Services\Academic\RulePackSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\DbSnapshot;

/** T083 / data-model 4.2 / 4.3: thirteen DRAFT rule sets seeded from the rulepack_* data files. */
class RulePackSeedTest extends AcademicTestCase
{
    private const PACK_2015 = ['2015-2016', '2016-2017'];
    private const PACK_2017 = ['2017-2018'];
    private const PACK_2018 = ['2018-2019', '2019-2020', '2020-2021', '2021-2022', '2022-2023', '2023-2024', '2024-2025', '2025-2026', '2026-2027', '2027-2028'];

    protected function setUp(): void
    {
        parent::setUp();
        app(RulePackSeeder::class)->run();
    }

    private function versionOf(string $year): object
    {
        $yearId = DB::table('academic_years')->where('code', $year)->value('id');
        $setId = DB::table('rule_sets')->where('academic_year_id', $yearId)->value('id');
        $this->assertNotNull($setId, "rule set for {$year}");

        return DB::table('rule_set_versions')->where('rule_set_id', $setId)->where('version_no', 1)->first();
    }

    private function rules(object $version)
    {
        return DB::table('subject_rules as r')
            ->join('study_years as y', 'y.id', '=', 'r.study_year_id')
            ->join('subjects as s', 's.id', '=', 'r.subject_id')
            ->where('r.rule_set_version_id', $version->id)
            ->select('r.*', 'y.level_order', 's.official_code', 's.internal_code')
            ->get();
    }

    public function test_thirteen_rule_sets_each_with_one_draft_version(): void
    {
        $this->assertSame(13, DB::table('rule_sets')->count());
        $this->assertSame(13, DB::table('rule_set_versions')->count());
        $this->assertSame(13, DB::table('rule_set_versions')->where('status', 'DRAFT')->where('version_no', 1)->count());
        $this->assertSame(0, DB::table('rule_set_versions')->whereNotNull('published_at')->orWhereNotNull('snapshot')->orWhereNotNull('content_hash')->count(), 'nothing is auto-published');
        $this->assertSame(0, DB::table('rule_set_versions')->whereNotNull('frozen_at')->count());
    }

    public function test_pack_2015_has_thirteen_subjects_in_level_three_only_and_total_112000(): void
    {
        foreach (self::PACK_2015 as $year) {
            $version = $this->versionOf($year);
            $rules = $this->rules($version);
            $this->assertSame([3], $rules->pluck('level_order')->unique()->values()->map(fn ($v) => (int) $v)->all());
            $this->assertSame(13, $rules->where('enrollment_type', 'REGULAR')->count());
            $this->assertSame(13, $rules->where('enrollment_type', 'INTISAB')->count());
            $this->assertSame(['3' => 112000], json_decode($version->policy, true)['expected_totals']);
            $this->assertEquals(1120, $rules->where('enrollment_type', 'REGULAR')->sum('max_mark'));
        }
    }

    public function test_pack_2017_has_eleven_subjects_and_total_96000(): void
    {
        $version = $this->versionOf('2017-2018');
        $rules = $this->rules($version);
        $this->assertSame(11, $rules->where('enrollment_type', 'REGULAR')->count());
        $this->assertSame(['3' => 96000], json_decode($version->policy, true)['expected_totals']);
        $this->assertEquals(960, $rules->where('enrollment_type', 'REGULAR')->sum('max_mark'));
    }

    public function test_pack_2018_plus_has_three_levels_of_twelve_for_ten_years(): void
    {
        foreach (self::PACK_2018 as $year) {
            $version = $this->versionOf($year);
            $regular = $this->rules($version)->where('enrollment_type', 'REGULAR');
            foreach ([1, 2, 3] as $level) {
                $this->assertSame(12, $regular->where('level_order', $level)->count(), "{$year} level {$level}");
                $this->assertEquals(880, $regular->where('level_order', $level)->sum('max_mark'));
            }
            $this->assertSame(['1' => 88000, '2' => 88000, '3' => 88000], json_decode($version->policy, true)['expected_totals']);
        }
    }

    public function test_intisab_rows_are_exam_only_and_flagged_for_review(): void
    {
        foreach (['2015-2016', '2017-2018', '2019-2020'] as $year) {
            $version = $this->versionOf($year);
            $intisab = $this->rules($version)->where('enrollment_type', 'INTISAB');
            $this->assertGreaterThan(0, $intisab->count());
            foreach ($intisab as $row) {
                $this->assertEquals(0, $row->max_coursework);
                $this->assertEquals($row->max_mark, $row->max_exam);
            }
            $this->assertNotNull($this->review($version->id, 'intisab_rules'), "{$year} INTISAB review item");
        }
    }

    public function test_computer_and_english_minimum_is_seeded_per_year_per_subject(): void
    {
        foreach ([...self::PACK_2015, ...self::PACK_2017, ...self::PACK_2018] as $year) {
            $rules = $this->rules($this->versionOf($year))->where('enrollment_type', 'REGULAR');
            $mins = $rules->filter(fn ($r) => in_array((int) $r->official_code % 1000, [111, 112], true));
            $this->assertGreaterThan(0, $mins->count());
            foreach ($mins as $row) {
                $this->assertEquals(32, $row->min_mark, "{$year} {$row->official_code}");
            }
            $this->assertNotNull($this->review($this->versionOf($year)->id, 'min_mark_32'), "{$year} C-7 review item");
        }

        // editing one year leaves another untouched: the value is a per-year row, not a global setting
        $a = $this->versionOf('2019-2020');
        $ruleId = $this->rules($a)->first(fn ($r) => (int) $r->official_code === 1111 && $r->enrollment_type === 'REGULAR')->id;
        DB::table('subject_rules')->where('id', $ruleId)->update(['min_mark' => 40]);
        $b = $this->versionOf('2020-2021');
        $other = $this->rules($b)->first(fn ($r) => (int) $r->official_code === 1111 && $r->enrollment_type === 'REGULAR');
        $this->assertEquals(32, $other->min_mark);
    }

    public function test_raise_policy_is_subject_total_and_exam_min_with_one_point_also_in_second_round(): void
    {
        foreach (self::PACK_2018 as $year) {
            foreach ($this->rules($this->versionOf($year)) as $row) {
                $this->assertSame('SUBJECT_TOTAL_AND_EXAM_MIN', $row->raise_scope);
                $this->assertEquals(1, $row->raise_points);
                $this->assertEquals(1, $row->raise_in_second_round);
            }
        }
        $this->assertNotNull($this->review($this->versionOf('2019-2020')->id, 'raise_scope'));
    }

    public function test_policy_defaults_absence_appeals_and_age(): void
    {
        foreach (DB::table('rule_set_versions')->get() as $version) {
            $policy = json_decode($version->policy, true);
            $this->assertSame('SECOND_ROUND', $policy['second_round']['excused_absence_treatment']);
            $this->assertSame(['REGULAR' => 4, 'INTISAB' => 3], $policy['second_round']['absence_limit_by_type']);
            $this->assertSame('ANNOUNCEMENT_IS_DAY_1', $policy['appeals']['day_counting']);
            $this->assertNotNull($this->review($version->id, 'day_counting'));
            $this->assertNotNull($this->review($version->id, 'intisab_min_age'));
        }

        foreach ([...self::PACK_2015, ...self::PACK_2017, '2018-2019', '2025-2026'] as $year) {
            $this->assertSame(22, json_decode($this->versionOf($year)->policy, true)['registration_age']['intisab_min_age'], $year);
        }
        foreach (['2026-2027', '2027-2028'] as $year) {
            $this->assertSame(19, json_decode($this->versionOf($year)->policy, true)['registration_age']['intisab_min_age'], $year);
        }
    }

    public function test_the_reference_simulation_case_is_seeded_once_as_golden(): void
    {
        $case = RuleSimulationCase::where('name', 'كشف 2023-2024 المرجعي')->first();
        $this->assertNotNull($case);
        $this->assertTrue($case->is_golden);
        $this->assertSame('REGULAR', $case->enrollment_type);
        $this->assertSame('SECOND', $case->round);
        $this->assertSame(3, (int) DB::table('study_years')->where('id', $case->study_year_id)->value('level_order'));
        $this->assertCount(12, $case->marks);
        $this->assertSame(51700, $case->expected['total_mark']);
        $this->assertSame(88000, $case->expected['total_max']);
        $this->assertSame(5875, $case->expected['percent_bp']);
        $this->assertSame(1, RuleSimulationCase::count());
    }

    public function test_one_summary_audit_entry_and_review_items_for_uncertain_values(): void
    {
        $audit = DB::table('system_audit_trails')->where('event_type', 'ACADEMIC_SEED_APPLIED')->get();
        $this->assertCount(1, $audit);
        $payload = json_decode($audit[0]->payload, true);
        $this->assertSame(13, $payload['rule_sets_created']);
        $this->assertSame(13, $payload['versions_created']);
        $this->assertSame('rule_packs', $audit[0]->entity_type);
        $this->assertSame(0, DB::table('system_audit_trails')->whereIn('event_type', ['RULE_VERSION_CREATED', 'RULES_CHANGED'])->count(), 'summary only, no per-rule noise');

        $this->assertGreaterThanOrEqual(13 * 5, AcademicReviewItem::where('kind', 'SEED_ASSUMPTION')->where('entity_type', 'like', 'rule_version.%')->count());
    }

    public function test_the_seed_is_idempotent_and_never_touches_existing_versions(): void
    {
        $tables = ['rule_sets', 'rule_set_versions', 'subject_rules', 'rule_simulation_cases', 'academic_review_items', 'system_audit_trails'];
        $before = DbSnapshot::capture($tables);

        $stats = app(RulePackSeeder::class)->run();

        $this->assertSame([], DbSnapshot::changed($before, DbSnapshot::capture($tables)));
        $this->assertSame(0, $stats['versions_created']);

        // an office edit survives a rerun
        $version = $this->versionOf('2019-2020');
        DB::table('subject_rules')->where('rule_set_version_id', $version->id)->update(['min_mark' => 39]);
        app(RulePackSeeder::class)->run();
        $this->assertSame(0, DB::table('subject_rules')->where('rule_set_version_id', $version->id)->where('min_mark', '!=', 39)->count());
    }

    public function test_a_year_that_already_has_a_version_is_skipped(): void
    {
        $yearId = DB::table('academic_years')->where('code', '2019-2020')->value('id');
        $setId = DB::table('rule_sets')->where('academic_year_id', $yearId)->value('id');
        DB::table('subject_rules')->whereIn('rule_set_version_id', DB::table('rule_set_versions')->where('rule_set_id', $setId)->pluck('id'))->delete();
        DB::table('rule_set_versions')->where('rule_set_id', $setId)->delete();
        DB::table('rule_sets')->where('id', $setId)->delete();
        $setId = DB::table('rule_sets')->insertGetId(['academic_year_id' => $yearId, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('rule_set_versions')->insert(['rule_set_id' => $setId, 'version_no' => 1, 'status' => 'DRAFT', 'policy' => '{"schema_version":1}', 'policy_schema_version' => 1, 'row_version' => 1, 'created_at' => now(), 'updated_at' => now()]);

        app(RulePackSeeder::class)->run();

        $this->assertSame(1, DB::table('rule_set_versions')->where('rule_set_id', $setId)->count());
        $this->assertSame(0, DB::table('subject_rules')->whereIn('rule_set_version_id', DB::table('rule_set_versions')->where('rule_set_id', $setId)->pluck('id'))->count());
    }

    private function review(int $versionId, string $topic): ?AcademicReviewItem
    {
        return AcademicReviewItem::where('kind', 'SEED_ASSUMPTION')->where('entity_type', 'rule_version.' . $topic)->where('entity_id', $versionId)->first();
    }
}
