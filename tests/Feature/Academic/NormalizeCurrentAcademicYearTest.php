<?php

namespace Tests\Feature\Academic;

use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;

/**
 * Owner request 2026-11-28: the live working year was code «2027-2026», name «1448», no labels, next to an unused LOCKED twin
 * «2026-2027» that received the year's DRAFT rule set and course names. The migration renames, moves and copies; it deletes nothing.
 */
class NormalizeCurrentAcademicYearTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;

    private function migration(): object
    {
        return require database_path('migrations/2027_02_18_000001_normalize_current_academic_year.php');
    }

    /** @return array{twin: int, current: int} the shape found on the live data */
    private function liveShape(): array
    {
        $now = now();
        // the seeded 2026-2027 year plays the unused LOCKED twin; a new row is the working year typed by hand
        $twin = (int) DB::table('academic_years')->where('code', '2026-2027')->value('id');
        DB::table('academic_years')->where('id', $twin)->update(['name' => '1448', 'is_current' => false, 'is_locked' => true, 'status' => 'LOCKED',
            'label_gregorian' => '2026-2027', 'label_hijri' => '1448-1449', 'label_hijri_is_proposed' => true]);
        DB::table('rule_sets')->where('academic_year_id', $twin)->delete(); // test fixture only: start from the live shape
        $current = DB::table('academic_years')->insertGetId([
            'code' => '2027-2026', 'name' => '1448', 'start_date' => '2026-09-06', 'end_date' => '2027-07-01', 'is_current' => true,
            'is_locked' => false, 'status' => 'ACTIVE', 'label_gregorian' => null, 'label_hijri' => null,
            'label_hijri_is_proposed' => false, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('subject_year_names')->where('academic_year_id', $twin)->delete(); // fixture: exactly three names below
        DB::table('students')->where('enrolled_academic_year_id', $twin)->update(['enrolled_academic_year_id' => $current]); // the live shape: every student on the working year
        if (\Illuminate\Support\Facades\Schema::hasTable('student_enrollments')) {
            DB::table('student_enrollments')->where('academic_year_id', $twin)->update(['academic_year_id' => $current]);
        }
        // the 2026-2027 DRAFT rule set sits on the twin, by its code (as the 2.16 seed left it on the live site)
        $set = DB::table('rule_sets')->insertGetId(['academic_year_id' => $twin, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('rule_set_versions')->insert(['rule_set_id' => $set, 'version_no' => 1, 'status' => 'DRAFT', 'policy' => '{}', 'created_at' => $now, 'updated_at' => $now]);
        foreach (DB::table('subjects')->limit(3)->pluck('id') as $subjectId) {
            DB::table('subject_year_names')->insert(['subject_id' => $subjectId, 'academic_year_id' => $twin, 'name' => 'مقرر ' . $subjectId, 'created_at' => $now, 'updated_at' => $now]);
        }

        return ['twin' => $twin, 'current' => $current];
    }

    public function test_the_live_shape_is_normalized_without_deleting_anything(): void
    {
        $ids = $this->liveShape();
        $this->assertTrue(DB::table('rule_sets')->where('academic_year_id', $ids['twin'])->exists(), 'fixture: the rule set sits on the twin');
        $years = DB::table('academic_years')->count();
        $audit = DB::table('system_audit_trails')->count();

        $this->migration()->up();

        $current = DB::table('academic_years')->find($ids['current']);
        $this->assertSame(['2026-2027', '2026-2027م', '2026-2027', '1448-1449'], [$current->code, $current->name, $current->label_gregorian, $current->label_hijri]);
        $this->assertSame(1, (int) $current->is_current);
        $twin = DB::table('academic_years')->find($ids['twin']);
        $this->assertSame(['2026-2027-old', '2026-2027م (مكرر قديم)', null, null], [$twin->code, $twin->name, $twin->label_gregorian, $twin->label_hijri]);
        $this->assertSame('LOCKED', $twin->status);

        $this->assertTrue(DB::table('rule_sets')->where('academic_year_id', $ids['current'])->exists(), 'the DRAFT rule set follows the working year');
        $this->assertFalse(DB::table('rule_sets')->where('academic_year_id', $ids['twin'])->exists());
        $this->assertSame(3, DB::table('subject_year_names')->where('academic_year_id', $ids['current'])->count(), 'course names copied');
        $this->assertSame(3, DB::table('subject_year_names')->where('academic_year_id', $ids['twin'])->count(), 'and kept on the twin');
        $this->assertSame($years, DB::table('academic_years')->count(), 'no year is deleted');
        $this->assertSame($audit + 1, DB::table('system_audit_trails')->count(), 'one audited entry');

        $this->migration()->up();
        $this->assertSame($audit + 1, DB::table('system_audit_trails')->count(), 'a second run changes nothing');
    }

    public function test_a_twin_that_holds_students_is_left_alone(): void
    {
        $ids = $this->liveShape();
        // a student on the twin means it is not the unused duplicate
        $student = $this->enrollStudent($this->branchA);
        DB::table('students')->where('id', $student->id)->update(['enrolled_academic_year_id' => $ids['twin']]);
        $this->migration()->up();

        $this->assertSame('2026-2027', DB::table('academic_years')->where('id', $ids['twin'])->value('code'));
        $this->assertSame('2027-2026', DB::table('academic_years')->where('id', $ids['current'])->value('code'));
    }

    public function test_a_published_rule_set_stays_with_its_year(): void
    {
        $ids = $this->liveShape();
        $set = DB::table('rule_sets')->where('academic_year_id', $ids['twin'])->value('id');
        DB::table('rule_set_versions')->where('rule_set_id', $set)->update(['status' => 'PUBLISHED']);

        $this->migration()->up();

        $this->assertTrue(DB::table('rule_sets')->where('academic_year_id', $ids['twin'])->exists(), 'a published version belongs to the year it was published for');
        $this->assertSame('2026-2027', DB::table('academic_years')->where('id', $ids['current'])->value('code'), 'the names are still fixed');
    }

    public function test_a_year_named_another_way_gets_the_common_name(): void
    {
        $id = (int) DB::table('academic_years')->where('code', '2026-2027')->value('id');
        $this->assertSame('1448هـ الموافق 2026/2027م', DB::table('academic_years')->where('id', $id)->value('name'), 'fixture: the seeded name');

        $this->migration()->up();

        $this->assertSame('2026-2027م', DB::table('academic_years')->where('id', $id)->value('name'));
        $this->assertSame('2026-2027', DB::table('academic_years')->where('id', $id)->value('code'), 'the code is already right');
    }

    public function test_a_year_already_well_named_is_not_touched(): void
    {
        DB::table('academic_years')->where('code', '2026-2027')->update(['name' => '2026-2027م']);
        $before = DB::table('academic_years')->orderBy('id')->get(['id', 'code', 'name', 'label_gregorian', 'label_hijri'])->toArray();
        $audit = DB::table('system_audit_trails')->count();

        $this->migration()->up();

        $this->assertEquals($before, DB::table('academic_years')->orderBy('id')->get(['id', 'code', 'name', 'label_gregorian', 'label_hijri'])->toArray());
        $this->assertSame($audit, DB::table('system_audit_trails')->count());
    }
}
