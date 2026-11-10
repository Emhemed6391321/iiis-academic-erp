<?php

namespace Tests\Feature\Academic;

use App\Domain\Rules\Engine\RuleEngine;
use App\Domain\Rules\Input\StudentMarks;
use App\Models\AcademicYear;
use App\Models\RuleSetVersion;
use App\Services\Academic\RuleSetSnapshotBuilder;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Unit\Rules\RuleFixtures;

/**
 * T085 / SC-001: the three Excel packs are entered into blank versions ONLY through the HTTP endpoints the rule editor
 * uses (create blank version, PUT policy, PUT rules in batches, validate). No seeder and no code change take part; the
 * data comes from the golden pack files, which stand for the Excel sheets.
 */
class Sc001UiOnlyEntryTest extends AcademicTestCase
{
    private const BASE = '/api/v1/academic';
    private const FIELDS = [
        'max_mark', 'min_mark', 'max_coursework', 'max_exam', 'exam_min_mode', 'exam_min_percent_bp', 'exam_min_rounding',
        'exam_min_value', 'require_total_min', 'require_exam_min', 'raise_points', 'raise_scope', 'raise_in_second_round',
        'second_round_max_exam', 'is_exemptible', 'term_scheme', 'combine_method', 'terms',
    ];

    /** @var array<int, int> fixture subject id => database subject id */
    private array $subjectMap = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Historical years are closed; these tests edit rules, so they work on open years.
        \Illuminate\Support\Facades\DB::table('academic_years')->update(['is_locked' => false]);
        $this->actingAs($this->userWithRole('hq_studies_exams_office_director'));
    }

    /** Enters one pack through HTTP and returns the version id. */
    private function enter(string $fixture, string $year): int
    {
        $raw = RuleFixtures::raw("rulesets/{$fixture}.json");
        $yearId = (int) AcademicYear::where('code', $year)->value('id');
        $this->assertSame(0, DB::table('rule_sets')->where('academic_year_id', $yearId)->count(), 'a blank year: nothing seeded');

        $id = (int) $this->postJson(self::BASE . "/rule-sets/{$yearId}/versions", ['mode' => 'blank'])->assertCreated()->json('data.id');
        $this->putJson(self::BASE . "/rule-versions/{$id}/policy", ['policy' => $raw['policy'], 'row_version' => 1])->assertOk();

        $payload = [];
        foreach ($raw['rules'] as $rule) {
            $row = ['level' => $rule['level'], 'subject_id' => $this->dbSubject($rule), 'enrollment_type' => $rule['enrollment_type']];
            foreach (self::FIELDS as $field) {
                $row[$field] = $rule[$field];
            }
            $payload[] = $row;
        }
        foreach (array_chunk($payload, 30) as $batch) {
            $this->putJson(self::BASE . "/rule-versions/{$id}/rules", ['rules' => $batch])->assertOk();
        }
        $this->assertSame(count($raw['rules']), DB::table('subject_rules')->where('rule_set_version_id', $id)->count());

        return $id;
    }

    private function dbSubject(array $rule): int
    {
        $fixtureId = $rule['subject_id'];
        if (! isset($this->subjectMap[$fixtureId])) {
            $query = DB::table('subjects');
            $found = $rule['official_code'] !== null
                ? $query->where('official_code', $rule['official_code'])->value('id')
                : $query->where('kind', 'LEGACY')->where('default_name', $rule['name'])->value('id');
            $this->assertNotNull($found, "subject {$rule['name']} exists in the catalogue");
            $this->subjectMap[$fixtureId] = (int) $found;
        }

        return $this->subjectMap[$fixtureId];
    }

    public function test_the_three_packs_validate_with_zero_errors_after_http_only_entry(): void
    {
        foreach ([['y2015_16', '2015-2016'], ['y2017_18', '2017-2018'], ['y2018_plus', '2018-2019']] as [$fixture, $year]) {
            $id = $this->enter($fixture, $year);
            $result = $this->postJson(self::BASE . "/rule-versions/{$id}/validate")->assertOk();
            $this->assertSame([], $result->json('data.errors'), "{$fixture} must validate with 0 errors");
        }
    }

    public function test_the_2018_plus_pack_entered_by_http_reproduces_517_of_880_acceptable(): void
    {
        $id = $this->enter('y2018_plus', '2018-2019');
        $this->postJson(self::BASE . "/rule-versions/{$id}/publish")->assertOk();

        $builder = app(RuleSetSnapshotBuilder::class);
        $version = RuleSetVersion::findOrFail($id);
        $snapshot = $builder->hydrate($version, $builder->content($version));

        $marks = [];
        foreach (RuleFixtures::marksSubjects('marks/transcript_2023_24_round2.json') as $code => $data) {
            $marks[(int) DB::table('subjects')->where('official_code', (int) $code)->value('id')] = $data;
        }
        $result = (new RuleEngine())->evaluate($snapshot, StudentMarks::fromArray($marks), RuleFixtures::ctx(3, 'REGULAR', 'SECOND'))->toArray();

        $this->assertSame(51700, $result['total_mark']);
        $this->assertSame(88000, $result['total_max']);
        $this->assertSame(5875, $result['percent_bp']);
        $this->assertSame('58.75', $result['percent_display']);
        $this->assertSame(['key' => 'ACCEPTABLE', 'label' => 'مقبول'], $result['grade_band']);
        $this->assertSame('PASSED', $result['outcome']);
        $this->assertSame($version->fresh()->content_hash, $result['content_hash']);
    }

    public function test_the_2017_18_pack_entered_by_http_totals_96000(): void
    {
        $id = $this->enter('y2017_18', '2017-2018');
        $this->postJson(self::BASE . "/rule-versions/{$id}/publish")->assertOk();

        $builder = app(RuleSetSnapshotBuilder::class);
        $version = RuleSetVersion::findOrFail($id);
        $snapshot = $builder->hydrate($version, $builder->content($version));
        $total = 0;
        foreach ($snapshot->subjectRules(3, 'REGULAR') as $rule) {
            $total += $rule->maxMark;
        }
        $this->assertSame(11, count($snapshot->subjectRules(3, 'REGULAR')));
        $this->assertSame(96000, $total);
    }
}
