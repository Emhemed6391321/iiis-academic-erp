<?php

namespace Tests\Feature\Import;

use App\Models\Import\ImportBatch;
use App\Models\Import\ImportCodeMap;
use App\Models\Subject;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;

/** T024: editable code tables (US2): add / edit / deactivate, never delete, audited with a reason, old subject names linked to the catalogue. */
class CodeMapsTest extends AcademicTestCase
{
    private const BASE = '/api/v1/import/code-maps';

    protected function setUp(): void
    {
        parent::setUp();
        FeatureSwitch::set('historical_import', true);
    }

    private function it()
    {
        return $this->actingAs($this->userWithRole('hq_it_office'));
    }

    private function audits(string $event): array
    {
        return DB::table('system_audit_trails')->where('event_type', $event)->orderBy('id')->get()->all();
    }

    public function test_each_map_type_can_be_added_edited_and_deactivated_with_an_audit_entry(): void
    {
        $subject = Subject::query()->where('kind', 'CURRENT')->firstOrFail();
        $year = \App\Models\AcademicYear::query()->firstOrFail();
        $cases = [
            'branch' => ['external_code' => '399', 'target_id' => $this->branchA->id],
            'subject' => ['external_code' => '9901', 'target_id' => $subject->id],
            'enrollment_type' => ['external_code' => '8', 'internal_code' => 'INTISAB'],
            'gender' => ['external_code' => '9', 'internal_code' => 'FEMALE'],
            'section' => ['external_code' => '7', 'target_id' => \App\Models\Department::query()->firstOrCreate(['code' => 'SEC-T'], ['name' => 'قسم اختبار'])->id],
            'year' => ['external_code' => '2099', 'target_id' => $year->id, 'academic_year_id' => $year->id, 'gregorian_year' => 2099],
        ];
        foreach ($cases as $type => $fields) {
            $created = $this->it()->postJson(self::BASE, ['map_type' => $type, 'reason' => 'إضافة رمز جديد للاختبار'] + $fields)->assertCreated();
            $id = $created->json('data.id');
            $this->it()->putJson(self::BASE . "/{$id}", ['map_type' => $type, 'note' => 'ملاحظة معدلة', 'reason' => 'تصحيح الملاحظة'] + $fields)->assertOk()
                ->assertJsonPath('data.note', 'ملاحظة معدلة');
            $this->it()->postJson(self::BASE . "/{$id}/deactivate", ['reason' => 'لم يعد مستعملاً'])->assertOk()->assertJsonPath('data.is_active', false);
        }
        $this->assertCount(18, $this->audits('IMPORT_CODE_CHANGED'), 'three audited changes per map type');
        $last = $this->audits('IMPORT_CODE_CHANGED')[17];
        $this->assertSame('لم يعد مستعملاً', $last->reason);
        $this->assertSame(true, json_decode($last->old_values, true)['is_active']);
        $this->assertSame(false, json_decode($last->new_values, true)['is_active']);
    }

    public function test_a_reason_is_mandatory_for_every_change(): void
    {
        $created = $this->it()->postJson(self::BASE, ['map_type' => 'branch', 'external_code' => '398', 'target_id' => $this->branchA->id, 'reason' => 'إضافة رمز'])->assertCreated();
        $id = $created->json('data.id');
        $before = count($this->audits('IMPORT_CODE_CHANGED'));

        $this->it()->postJson(self::BASE, ['map_type' => 'branch', 'external_code' => '397', 'target_id' => $this->branchA->id])->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->it()->putJson(self::BASE . "/{$id}", ['note' => 'x'])->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->it()->postJson(self::BASE . "/{$id}/deactivate", ['reason' => 'قص'])->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->assertSame($before, count($this->audits('IMPORT_CODE_CHANGED')));
        $this->assertTrue((bool) ImportCodeMap::find($id)->is_active);
    }

    public function test_there_is_no_delete_route_and_the_model_refuses_to_delete(): void
    {
        $map = ImportCodeMap::query()->where('map_type', 'branch')->firstOrFail();
        $this->it()->deleteJson(self::BASE . "/{$map->id}")->assertStatus(405);
        $this->it()->deleteJson(self::BASE)->assertStatus(405);
        $this->expectException(\LogicException::class);
        $map->delete();
    }

    public function test_a_code_used_by_staged_rows_keeps_its_code_and_offers_deactivation(): void
    {
        $created = $this->it()->postJson(self::BASE, ['map_type' => 'branch', 'external_code' => '396', 'target_id' => $this->branchA->id, 'reason' => 'رمز سيستعمل'])->assertCreated();
        $id = $created->json('data.id');
        $this->it()->getJson(self::BASE . "/{$id}")->assertJsonPath('data.in_use', false);

        $batch = ImportBatch::createWithNumber(['template_type' => 'enrollments']);
        DB::table('import_rows')->insert(['import_batch_id' => $batch->id, 'row_type' => 'enrollment', 'file_row_no' => 2, 'raw_json' => json_encode(['branch_code' => '396'], JSON_UNESCAPED_UNICODE), 'status' => 'pending', 'match_status' => 'none', 'created_at' => now(), 'updated_at' => now()]);

        $this->it()->getJson(self::BASE . "/{$id}")->assertJsonPath('data.in_use', true);
        $this->it()->putJson(self::BASE . "/{$id}", ['map_type' => 'branch', 'external_code' => '395', 'target_id' => $this->branchA->id, 'reason' => 'محاولة تغيير الرمز'])
            ->assertStatus(422)->assertJsonPath('code', 'CODE_IN_USE');
        $this->assertSame('396', ImportCodeMap::find($id)->external_code);
        // its target can still be corrected, and it can be deactivated
        $this->it()->putJson(self::BASE . "/{$id}", ['map_type' => 'branch', 'external_code' => '396', 'target_id' => $this->branchB->id, 'reason' => 'تصحيح المعهد المقابل'])->assertOk();
        $this->it()->postJson(self::BASE . "/{$id}/deactivate", ['reason' => 'معهد مغلق نهائياً'])->assertOk();
    }

    public function test_a_duplicate_code_for_the_same_type_and_year_is_refused(): void
    {
        $this->it()->postJson(self::BASE, ['map_type' => 'branch', 'external_code' => '394', 'target_id' => $this->branchA->id, 'reason' => 'أول سطر'])->assertCreated();
        $this->it()->postJson(self::BASE, ['map_type' => 'branch', 'external_code' => '394', 'target_id' => $this->branchB->id, 'reason' => 'سطر مكرر'])
            ->assertStatus(422)->assertJsonPath('code', 'CODE_DUPLICATE');
    }

    public function test_an_active_line_needs_a_target_in_the_system(): void
    {
        $this->it()->postJson(self::BASE, ['map_type' => 'branch', 'external_code' => '393', 'reason' => 'بلا مقابل'])->assertStatus(422)->assertJsonPath('code', 'TARGET_REQUIRED');
        $this->it()->postJson(self::BASE, ['map_type' => 'branch', 'external_code' => '393', 'is_active' => false, 'reason' => 'محجوز لمعهد قادم'])->assertCreated();
    }

    public function test_historical_names_of_several_years_link_to_one_catalogue_subject(): void
    {
        $subject = Subject::query()->where('kind', 'CURRENT')->firstOrFail();
        $years = \App\Models\AcademicYear::query()->orderBy('id')->limit(2)->pluck('id')->all();
        $r = $this->it()->postJson(self::BASE . '/bulk-link-subjects', ['reason' => 'ربط أسماء قديمة', 'items' => [
            ['historical_name' => 'التفسير وعلوم القرآن', 'academic_year_id' => $years[0], 'subject_id' => $subject->id],
            ['historical_name' => 'تفسير القرآن الكريم', 'academic_year_id' => $years[1] ?? $years[0], 'subject_id' => $subject->id],
        ]])->assertOk();
        $this->assertCount(2, $r->json('data.items'));
        $this->assertSame(2, ImportCodeMap::query()->where('map_type', 'subject')->where('target_id', $subject->id)->whereNotNull('historical_name')->count());
        $this->assertCount(2, $this->audits('IMPORT_CODE_CHANGED'));
    }

    public function test_a_pre_2018_subject_without_a_code_gets_a_legacy_subject_and_an_h_code_and_the_equivalent_never_touches_results(): void
    {
        $current = Subject::query()->where('kind', 'CURRENT')->firstOrFail();
        $level = \App\Models\StudyYear::query()->firstOrFail();
        $resultsBefore = DB::table('subject_results')->count() . '/' . DB::table('enrollment_results')->count();

        $r = $this->it()->postJson(self::BASE . '/bulk-link-subjects', ['reason' => 'مقرر قديم بلا رمز', 'items' => [
            ['historical_name' => 'مادة قديمة محذوفة', 'create_legacy' => ['study_year_id' => $level->id], 'equivalent_subject_id' => $current->id],
        ]])->assertOk();

        $line = $r->json('data.items.0');
        $legacy = Subject::query()->findOrFail($line['target_id']);
        $this->assertSame('LEGACY', $legacy->kind);
        $this->assertSame($current->id, (int) $legacy->equivalent_subject_id);
        $this->assertMatchesRegularExpression('/^H-\d{5}$/', $line['internal_code']);
        $this->assertSame('مادة قديمة محذوفة', $legacy->default_name);
        $this->assertSame($resultsBefore, DB::table('subject_results')->count() . '/' . DB::table('enrollment_results')->count());
    }

    public function test_the_unmapped_names_a_batch_met_are_listed_for_bulk_linking(): void
    {
        $batch = ImportBatch::createWithNumber(['template_type' => 'marks']);
        foreach (['اسم قديم أ', 'اسم قديم ب', 'اسم قديم أ'] as $i => $name) {
            DB::table('import_issues')->insert(['import_batch_id' => $batch->id, 'code' => 'E_SUBJECT_UNMAPPED', 'severity' => 'blocker', 'value' => $name, 'created_at' => now(), 'updated_at' => now()]);
        }
        $r = $this->it()->getJson(self::BASE . "/unmapped-subjects?batch_id={$batch->id}")->assertOk();
        $this->assertSame(['اسم قديم أ', 'اسم قديم ب'], $r->json('data.items'));
    }

    public function test_listing_filters_by_type_and_shows_target_names_not_ids_only(): void
    {
        $this->it()->postJson(self::BASE, ['map_type' => 'branch', 'external_code' => '392', 'target_id' => $this->branchA->id, 'reason' => 'سطر للعرض'])->assertCreated();
        $r = $this->it()->getJson(self::BASE . '?map_type=branch&per_page=500')->assertOk();
        $this->assertNotEmpty($r->json('data.items'));
        foreach ($r->json('data.items') as $item) {
            $this->assertSame('branch', $item['map_type']);
        }
        $named = collect($r->json('data.items'))->first(fn ($i) => $i['target_id'] !== null);
        $this->assertNotNull($named['target_name']);
    }
}
