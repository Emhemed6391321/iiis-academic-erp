<?php

namespace Tests\Feature\Academic;

use App\Exceptions\Academic\RuleSetException;
use App\Models\AcademicYear;
use App\Models\RuleSetVersion;
use App\Models\SubjectRule;
use App\Services\Academic\RuleSetResolver;
use App\Services\Academic\RuleSetVersionService;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsRuleSets;

/** T066 / research R5: copy, draft edit, publish (validator + snapshot + SHA-256), amend, withdraw, freeze, optimistic concurrency. */
class RuleSetVersionLifecycleTest extends AcademicTestCase
{
    use BuildsRuleSets;

    private RuleSetVersionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        // Historical years are closed; these tests edit rules and names, so they work on open years.
        $this->actingAs($this->superAdmin());
        $this->service = app(RuleSetVersionService::class);
    }

    private function published(string $yearCode = '2019-2020'): RuleSetVersion
    {
        $id = $this->draftFromFixture($this->yearId($yearCode));

        return $this->service->publish(RuleSetVersion::findOrFail($id));
    }

    /** SHA-256 of one version row and all its rules, to prove nothing changed. */
    private function fingerprint(int $versionId): string
    {
        $version = (array) DB::table('rule_set_versions')->where('id', $versionId)->first();
        $rules = DB::table('subject_rules')->where('rule_set_version_id', $versionId)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        return hash('sha256', json_encode([$version, $rules]));
    }

    private function audit(string $event)
    {
        return DB::table('system_audit_trails')->where('event_type', $event)->orderByDesc('id')->first();
    }

    public function test_copy_from_a_previous_year_leaves_the_source_untouched(): void
    {
        $source = $this->published('2018-2019');
        $before = $this->fingerprint($source->id);

        $copy = $this->service->createVersion(AcademicYear::where('code', '2019-2020')->firstOrFail(), 'copy', $source);

        $this->assertSame($before, $this->fingerprint($source->id), 'source version and rules are byte-identical');
        $this->assertSame('DRAFT', $copy->status);
        $this->assertSame(1, $copy->version_no);
        $this->assertSame($source->id, (int) $copy->copied_from_version_id);
        $this->assertSame(DB::table('subject_rules')->where('rule_set_version_id', $source->id)->count(), DB::table('subject_rules')->where('rule_set_version_id', $copy->id)->count());
        $this->assertSame($source->policy, $copy->policy);
        $this->assertNull($copy->snapshot);
        $this->assertNotNull($this->audit('RULE_VERSION_CREATED'));
    }

    public function test_blank_version_and_the_reason_rule_for_later_versions(): void
    {
        $year = AcademicYear::where('code', '2020-2021')->firstOrFail();
        $v1 = $this->service->createVersion($year, 'blank');
        $this->assertSame(1, $v1->version_no);
        $this->assertSame(0, SubjectRule::where('rule_set_version_id', $v1->id)->count());

        try {
            $this->service->createVersion($year, 'blank');
            $this->fail('a second version without a reason must be refused');
        } catch (RuleSetException $e) {
            $this->assertSame('REASON_REQUIRED', $e->codeName);
        }
        $v2 = $this->service->createVersion($year, 'blank', null, 'إعادة بناء الحزمة من الصفر');
        $this->assertSame(2, $v2->version_no);
        $this->assertSame('إعادة بناء الحزمة من الصفر', $v2->change_reason);
    }

    public function test_a_draft_policy_edit_is_audited_with_old_and_new(): void
    {
        $draft = RuleSetVersion::findOrFail($this->draftFromFixture($this->yearId('2019-2020')));
        $policy = $draft->policy;
        $policy['appeals']['deadline_days'] = 5;

        $updated = $this->service->updatePolicy($draft, $policy, $draft->row_version);

        $this->assertSame(2, $updated->row_version);
        $row = $this->audit('RULE_POLICY_CHANGED');
        $this->assertSame(3, json_decode($row->old_values, true)['appeals.deadline_days']);
        $this->assertSame(5, json_decode($row->new_values, true)['appeals.deadline_days']);
    }

    public function test_a_draft_rule_edit_is_audited_field_by_field(): void
    {
        $draft = RuleSetVersion::findOrFail($this->draftFromFixture($this->yearId('2019-2020')));
        $rule = SubjectRule::where('rule_set_version_id', $draft->id)->where('enrollment_type', 'REGULAR')->orderBy('id')->firstOrFail();

        $saved = $this->service->saveRule($draft, [
            'level' => (int) DB::table('study_years')->where('id', $rule->study_year_id)->value('level_order'),
            'subject_id' => $rule->subject_id, 'enrollment_type' => 'REGULAR', 'raise_points' => 2,
        ], $rule->row_version);

        $this->assertSame($rule->id, $saved->id, 'upsert on the unique key updates the same row');
        $row = $this->audit('RULES_CHANGED');
        $this->assertEquals(1, json_decode($row->old_values, true)['raise_points']);
        $this->assertEquals(2, json_decode($row->new_values, true)['raise_points']);
    }

    public function test_publish_is_blocked_by_any_validator_error(): void
    {
        $id = $this->draftFromFixture($this->yearId('2019-2020'), 'y2018_plus', function (array $raw): array {
            $raw['rules'][0]['max_exam'] = 50; // coursework + exam no longer equals the maximum mark (SC-010)

            return $raw;
        });

        try {
            $this->service->publish(RuleSetVersion::findOrFail($id));
            $this->fail('publish must be blocked');
        } catch (RuleSetException $e) {
            $this->assertSame('PUBLISH_BLOCKED', $e->codeName);
            $this->assertContains('SPLIT_SUM_MISMATCH', array_column($e->errors, 'code'));
        }
        $version = RuleSetVersion::findOrFail($id);
        $this->assertSame('DRAFT', $version->status);
        $this->assertNull($version->snapshot);
        $this->assertNull($version->content_hash);
    }

    public function test_publish_is_refused_for_each_unset_year_choice_and_passes_when_all_are_set(): void
    {
        $cases = [
            ['appeals', 'day_counting', 'طريقة احتساب أيام التظلم'],
            ['appeals', 'deadline_days', 'عدد أيام التظلم'],
            ['second_round', 'excused_absence_treatment', 'معاملة الغياب بعذر'],
            ['registration_age', 'intisab_min_age', 'الحد الأدنى لسن الانتساب'],
        ];
        $versionNo = 0;
        foreach ($cases as [$section, $field, $label]) {
            foreach ([null, ''] as $blank) {
                $id = $this->draftFromFixture($this->yearId('2019-2020'), 'y2018_plus', function (array $raw) use ($section, $field, $blank): array {
                    if ($blank === null) {
                        unset($raw['policy'][$section][$field]);
                    } else {
                        $raw['policy'][$section][$field] = $blank;
                    }

                    return $raw;
                }, ++$versionNo);
                try {
                    $this->service->publish(RuleSetVersion::findOrFail($id));
                    $this->fail("publish must be refused without {$section}.{$field}");
                } catch (RuleSetException $e) {
                    $this->assertSame('PUBLISH_BLOCKED', $e->codeName);
                    $hit = collect($e->errors)->where('path', "{$section}.{$field}")->first(fn ($x) => str_contains($x['message'], $label));
                    $this->assertNotNull($hit, "{$section}.{$field}");
                }
                $this->assertSame('DRAFT', RuleSetVersion::findOrFail($id)->status);
            }
        }

        $this->assertSame('PUBLISHED', $this->published('2018-2019')->status);
    }

    public function test_publish_stores_the_snapshot_and_its_sha256(): void
    {
        $version = $this->published();

        $this->assertSame('PUBLISHED', $version->status);
        $this->assertNotNull($version->published_at);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $version->content_hash);
        $this->assertIsArray($version->snapshot);
        $this->assertCount(72, $version->snapshot['rules']);
        $this->assertSame($version->content_hash, app(\App\Services\Academic\RuleSetSnapshotBuilder::class)->hash($version->snapshot));
        $this->assertSame($version->content_hash, json_decode($this->audit('RULE_VERSION_PUBLISHED')->new_values, true)['content_hash']);
    }

    public function test_a_published_version_cannot_be_edited_directly_or_through_the_service(): void
    {
        $version = $this->published();
        $before = $this->fingerprint($version->id);

        $attempts = [
            fn () => $version->fresh()->update(['policy' => ['schema_version' => 1]]),
            fn () => SubjectRule::where('rule_set_version_id', $version->id)->firstOrFail()->update(['max_mark' => 1]),
            fn () => SubjectRule::where('rule_set_version_id', $version->id)->firstOrFail()->delete(),
            fn () => $this->service->updatePolicy($version->fresh(), $version->policy, $version->row_version),
            fn () => $this->service->saveRule($version->fresh(), ['level' => 1, 'subject_id' => 1, 'enrollment_type' => 'REGULAR', 'max_mark' => 1]),
            fn () => $version->fresh()->delete(),
        ];
        foreach ($attempts as $i => $attempt) {
            try {
                $attempt();
                $this->fail("attempt {$i} succeeded");
            } catch (RuleSetException $e) {
                $this->assertContains($e->codeName, ['VERSION_NOT_EDITABLE', 'FROZEN_IMMUTABLE'], "attempt {$i}");
            }
        }
        $this->assertSame($before, $this->fingerprint($version->id));
    }

    public function test_amend_creates_the_next_version_and_the_old_one_stays_effective_until_published(): void
    {
        $v1 = $this->published();
        $resolver = app(RuleSetResolver::class);

        try {
            $this->service->createAmendment($v1, '');
            $this->fail('reason is mandatory');
        } catch (RuleSetException $e) {
            $this->assertSame('REASON_REQUIRED', $e->codeName);
        }

        $v2 = $this->service->createAmendment($v1, 'تصحيح نسبة الرفع بقرار مكتب الدراسة');
        $this->assertSame(2, $v2->version_no);
        $this->assertSame('DRAFT', $v2->status);
        $this->assertSame('تصحيح نسبة الرفع بقرار مكتب الدراسة', $v2->change_reason);
        $this->assertSame(1, $resolver->effectiveFor($v1->ruleSet->academic_year_id)->versionNo, 'v1 stays effective while v2 is a draft');

        $this->service->publish($v2);
        $this->assertSame(2, $resolver->effectiveFor($v1->ruleSet->academic_year_id)->versionNo);
        $this->assertSame('DRAFT', $v1->fresh()->status, 'one published version per year');
        $this->assertSame('حلّ محله الإصدار 2', $this->audit('RULE_VERSION_WITHDRAWN')->reason);

        // an earlier version can be put back in force; it withdraws the later one
        $this->service->publish($v1->fresh());
        $this->assertSame(1, $resolver->effectiveFor($v1->ruleSet->academic_year_id)->versionNo);
        $this->assertSame('DRAFT', $v2->fresh()->status);
    }

    public function test_the_migration_leaves_one_published_version_per_year_and_the_same_one_in_force(): void
    {
        $v1 = $this->published();
        $this->service->markUsed($v1->id);
        $v2 = $this->service->publish($this->service->createAmendment($v1, 'تصحيح نسبة الرفع'));
        DB::table('rule_set_versions')->where('id', $v1->id)->update(['status' => 'PUBLISHED', 'published_at' => now()->subDay()]); // the state before 2.45.0
        $snapshot = $v1->fresh()->snapshot;

        (require database_path('migrations/2027_04_28_000001_one_published_rule_version_per_year.php'))->up();

        $this->assertSame('DRAFT', $v1->fresh()->status);
        $this->assertSame($snapshot, $v1->fresh()->snapshot, 'sheets opened on it still read it');
        $this->assertSame($v2->id, app(RuleSetResolver::class)->effectiveVersion($v1->ruleSet->academic_year_id)->id);
    }

    public function test_withdraw_needs_a_reason_and_an_unfrozen_version(): void
    {
        $version = $this->published();

        try {
            $this->service->withdraw($version, 'قصير');
            $this->fail('reason required');
        } catch (RuleSetException $e) {
            $this->assertSame('REASON_REQUIRED', $e->codeName);
        }

        $this->service->markUsed($version->id);
        $used = $this->service->withdraw($version->fresh(), 'سحب النسخة للمراجعة');
        $this->assertSame('DRAFT', $used->status, 'marks entered on it do not stop the withdrawal');
        $this->assertNotNull($used->snapshot, 'open sheets still read the rules they were opened on');

        $unused = $this->published('2020-2021');
        $draft = $this->service->withdraw($unused, 'سحب النسخة للمراجعة');
        $this->assertSame('DRAFT', $draft->status);
        $this->assertNull($draft->snapshot);
        $this->assertNull($draft->content_hash);
        $this->assertSame('سحب النسخة للمراجعة', $this->audit('RULE_VERSION_WITHDRAWN')->reason);
    }

    public function test_frozen_version_is_immutable_even_through_the_service(): void
    {
        $version = $this->published();
        $this->service->markUsed($version->id);
        $this->assertTrue($this->service->freeze($version->fresh(), 'APR-2027-0001', auth()->id()));
        $before = $this->fingerprint($version->id);

        $attempts = [
            fn () => $this->service->updatePolicy($version->fresh(), $version->policy, $version->fresh()->row_version),
            fn () => $this->service->saveRule($version->fresh(), ['level' => 1, 'subject_id' => 1, 'enrollment_type' => 'REGULAR', 'max_mark' => 1]),
            fn () => $this->service->withdraw($version->fresh(), 'محاولة سحب نسخة مجمدة'),
            fn () => $this->service->publish($version->fresh()),
            fn () => $version->fresh()->update(['notes' => 'x']),
            fn () => SubjectRule::where('rule_set_version_id', $version->id)->firstOrFail()->update(['notes' => 'x']),
        ];
        foreach ($attempts as $i => $attempt) {
            try {
                $attempt();
                $this->fail("frozen attempt {$i} succeeded");
            } catch (RuleSetException) {
                $this->assertTrue(true);
            }
        }
        $this->assertFalse($this->service->markUsed($version->id), 'markUsed never writes a frozen version');
        $this->assertSame($before, $this->fingerprint($version->id), 'SC-005: zero successful writes');
    }

    public function test_a_concurrent_edit_is_a_409_style_stale_row_version(): void
    {
        $draft = RuleSetVersion::findOrFail($this->draftFromFixture($this->yearId('2019-2020')));
        $policy = $draft->policy;
        $policy['appeals']['deadline_days'] = 4;
        $this->service->updatePolicy($draft, $policy, 1);

        $policy['appeals']['deadline_days'] = 6;
        try {
            $this->service->updatePolicy($draft->fresh(), $policy, 1);
            $this->fail('stale write accepted');
        } catch (RuleSetException $e) {
            $this->assertSame('STALE_ROW_VERSION', $e->codeName);
        }
        $this->assertSame(4, RuleSetVersion::find($draft->id)->policy['appeals']['deadline_days']);

        $rule = SubjectRule::where('rule_set_version_id', $draft->id)->firstOrFail();
        $level = (int) DB::table('study_years')->where('id', $rule->study_year_id)->value('level_order');
        $attrs = ['level' => $level, 'subject_id' => $rule->subject_id, 'enrollment_type' => $rule->enrollment_type, 'notes' => 'a'];
        $this->service->saveRule($draft->fresh(), $attrs, $rule->row_version);
        $this->expectException(RuleSetException::class);
        $this->service->saveRule($draft->fresh(), ['notes' => 'b'] + $attrs, $rule->row_version);
    }

    public function test_first_used_at_is_set_once_by_mark_used(): void
    {
        $draft = RuleSetVersion::findOrFail($this->draftFromFixture($this->yearId('2019-2020')));
        $this->assertFalse($this->service->markUsed($draft->id), 'a draft cannot be used');

        $version = $this->service->publish($draft);
        $this->assertNull($version->first_used_at);
        $this->assertTrue($this->service->markUsed($version->id));
        $first = $version->fresh()->first_used_at;
        $this->assertNotNull($first);
        $this->assertFalse($this->service->markUsed($version->id));
        $this->assertEquals($first, $version->fresh()->first_used_at);
    }
}
