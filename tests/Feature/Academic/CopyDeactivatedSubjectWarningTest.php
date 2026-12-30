<?php

namespace Tests\Feature\Academic;

use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsRuleSets;

/** Spec 003 edge case: copying a version that holds a deactivated subject keeps its rows and warns. */
class CopyDeactivatedSubjectWarningTest extends AcademicTestCase
{
    use BuildsRuleSets;

    public function test_copy_keeps_the_rows_and_names_the_deactivated_subject(): void
    {
        $source = $this->draftFromFixture($this->yearId('2018-2019'));
        $this->actingAs($this->userWithRole('hq_studies_exams_office_director'));
        $rows = fn (int $id) => DB::table('subject_rules')->where('rule_set_version_id', $id)->count();
        $copy = fn (string $year) => $this->postJson('/api/v1/academic/rule-sets/' . $this->yearId($year) . '/versions', ['mode' => 'copy', 'source_version_id' => $source])
            ->assertCreated()->json('data');

        $normal = $copy('2019-2020');
        $this->assertSame([], $normal['warnings']);

        $subjectId = DB::table('subject_rules')->where('rule_set_version_id', $source)->value('subject_id');
        DB::table('subjects')->where('id', $subjectId)->update(['is_active' => false]);
        $name = DB::table('subjects')->where('id', $subjectId)->value('default_name');

        $copied = $copy('2020-2021');
        $this->assertCount(1, $copied['warnings']);
        $this->assertStringContainsString($name, $copied['warnings'][0]['message']);
        $this->assertSame($rows($source), $rows($copied['id']));
    }
}
