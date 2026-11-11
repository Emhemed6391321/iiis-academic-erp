<?php

namespace Tests\Feature\Academic;

use App\Domain\Rules\Support\Decimal;
use App\Models\RuleSetVersion;
use App\Services\Academic\RulePackSeeder;
use App\Services\Academic\RuleSetSnapshotBuilder;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Unit\Rules\RuleFixtures;

/**
 * T084 / G17: the snapshot of every seeded pack hashes to the canonical hash of the golden fixture of that pack, so the
 * seed cannot drift from the Excel. Three things are environment specific and are mapped to the fixture's values before
 * hashing: the subject ids (the fixtures use official codes and 9001..9005 for legacy subjects), the display order of
 * legacy subjects (a presentation order not stored in the database) and the configured level list of a pre-2018 pack
 * (levels 1-2 exist in the database but the Excel pack has none).
 */
class GoldenSeedParityTest extends AcademicTestCase
{
    private const DECIMALS = ['max_mark', 'min_mark', 'max_coursework', 'max_exam', 'exam_min_value', 'raise_points', 'second_round_max_exam'];

    protected function setUp(): void
    {
        parent::setUp();
        app(RulePackSeeder::class)->run();
    }

    /** @return array<string, array{fixture: string, years: string[]}> */
    public static function packs(): array
    {
        return [
            '2015' => ['y2015_16', ['2015-2016', '2016-2017']],
            '2017' => ['y2017_18', ['2017-2018']],
            '2018+' => ['y2018_plus', ['2018-2019', '2019-2020', '2020-2021', '2021-2022', '2022-2023', '2023-2024', '2024-2025', '2025-2026', '2026-2027', '2027-2028']],
        ];
    }

    /** @return array<string, mixed> */
    private function fixtureContent(string $fixture): array
    {
        $raw = RuleFixtures::raw("rulesets/{$fixture}.json");
        foreach ($raw['rules'] as &$rule) {
            foreach (self::DECIMALS as $field) {
                $rule[$field] = $rule[$field] === null ? null : Decimal::format(Decimal::fromScalar($rule[$field]));
            }
        }
        unset($rule);
        usort($raw['rules'], fn ($a, $b) => [$a['level'], $a['sort_order'], $a['subject_id'], $a['enrollment_type']] <=> [$b['level'], $b['sort_order'], $b['subject_id'], $b['enrollment_type']]);

        return ['schema_version' => $raw['schema_version'], 'levels' => $raw['levels'], 'policy' => $raw['policy'], 'rules' => $raw['rules']];
    }

    /** @return array<string, mixed> the seeded content with the three environment specific values mapped to the fixture's */
    private function seededContent(string $year, array $fixture): array
    {
        $yearId = DB::table('academic_years')->where('code', $year)->value('id');
        $versionId = DB::table('rule_set_versions as v')->join('rule_sets as s', 's.id', '=', 'v.rule_set_id')->where('s.academic_year_id', $yearId)->where('v.version_no', 1)->value('v.id');
        $content = app(RuleSetSnapshotBuilder::class)->content(RuleSetVersion::findOrFail($versionId));

        $byName = [];
        foreach ($fixture['rules'] as $rule) {
            $byName[$rule['level'] . '|' . $rule['name'] . '|' . $rule['enrollment_type']] = $rule;
        }
        foreach ($content['rules'] as &$rule) {
            $match = $byName[$rule['level'] . '|' . $rule['name'] . '|' . $rule['enrollment_type']] ?? null;
            $this->assertNotNull($match, "{$year}: seeded rule {$rule['level']}/{$rule['name']}/{$rule['enrollment_type']} has no counterpart in the golden pack");
            $rule['subject_id'] = $match['subject_id'];
            $rule['sort_order'] = $match['sort_order'];
        }
        unset($rule);
        usort($content['rules'], fn ($a, $b) => [$a['level'], $a['sort_order'], $a['subject_id'], $a['enrollment_type']] <=> [$b['level'], $b['sort_order'], $b['subject_id'], $b['enrollment_type']]);
        $content['levels'] = $fixture['levels'];

        return $content;
    }

    public function test_every_seeded_pack_hashes_to_its_golden_fixture(): void
    {
        $builder = app(RuleSetSnapshotBuilder::class);

        foreach (self::packs() as $pack => [$fixtureName, $years]) {
            $fixture = $this->fixtureContent($fixtureName);
            foreach ($years as $year) {
                $expected = $fixture;
                unset($expected['policy']['appeals']['day_counting']); // the office chooses it per year; packs leave it unset
                if ($pack === '2018+' && (int) substr($year, 0, 4) < 2026) {
                    $expected['policy']['registration_age']['intisab_min_age'] = 22; // Q-005b: 22 before 2026-2027, 19 from then on
                }
                $actual = $this->seededContent($year, $fixture);

                $this->assertCount(count($expected['rules']), $actual['rules'], "{$year} rule count");
                $this->assertEquals($expected, $actual, "{$year}: content differs");
                $this->assertSame($builder->hash($expected), $builder->hash($actual), "{$year}: seeded pack {$pack} differs from tests/Fixtures/academic/rulesets/{$fixtureName}.json");
            }
        }
    }

    public function test_the_seeded_packs_validate_without_errors(): void
    {
        $service = app(\App\Services\Academic\RuleSetVersionService::class);
        foreach (DB::table('rule_set_versions')->pluck('id') as $id) {
            $errors = array_filter($service->validate(RuleSetVersion::findOrFail($id)), fn ($v) => $v->severity === \App\Domain\Rules\Validation\Violation::ERROR);
            // the only open item of a freshly seeded draft is the day counting the office must choose
            $this->assertSame(['appeals.day_counting POLICY_CHOICE_REQUIRED'], array_values(array_map(fn ($v) => $v->path . ' ' . $v->code, $errors)), "version {$id}");
        }
    }
}
