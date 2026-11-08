<?php

namespace Tests\Feature\Import;

use App\Services\Import\StudentMatcher;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\BuildsExecutionFixtures;
use Tests\Support\BuildsImportFixtures;

/** T037: person matching (national id -> passport/admin no -> legacy number), conflicts, fuzzy matches never automatic, SC-004. */
class StudentMatcherTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;
    use BuildsExecutionFixtures;
    use BuildsImportFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->execSetup();
    }

    protected function tearDown(): void
    {
        $this->cleanImport();
        parent::tearDown();
    }

    private function rowOf(int $batchId): object
    {
        return DB::table('import_rows')->where('import_batch_id', $batchId)->orderBy('id')->first();
    }

    public function test_exact_national_id_links_to_the_live_student_and_creates_no_new_one(): void
    {
        $live = $this->liveStudent(['national_id' => '219800000001']);
        $id = $this->stage('students', [$this->studentRow(1, ['identity_national_id' => '219800000001'])]);

        $row = $this->rowOf($id);
        $this->assertSame('exact', $row->match_status);
        $this->assertSame('link', $row->planned_action);
        $this->assertSame($live->id, (int) $row->matched_student_id);
    }

    public function test_a_new_person_is_planned_for_creation(): void
    {
        $id = $this->stage('students', [$this->studentRow(2)]);
        $row = $this->rowOf($id);
        $this->assertSame('none', $row->match_status);
        $this->assertSame('create', $row->planned_action);
        $this->assertNull($row->matched_student_id);
    }

    public function test_passport_and_administrative_number_match_non_libyans(): void
    {
        $a = $this->liveStudent(['national_id' => null, 'passport_number' => 'P7788', 'nationality' => 'مصري', 'nationality_category' => 'OTHER']);
        $b = $this->liveStudent(['national_id' => null, 'administrative_number' => 'ADM-55', 'nationality' => 'مصري', 'nationality_category' => 'OTHER']);
        $id = $this->stage('students', [
            $this->studentRow(3, ['identity_national_id' => null, 'identity_passport' => 'P7788', 'nationality' => 'مصري']),
            $this->studentRow(4, ['identity_national_id' => null, 'identity_admin_no' => 'ADM-55', 'nationality' => 'مصري']),
        ]);
        $rows = DB::table('import_rows')->where('import_batch_id', $id)->orderBy('id')->get();
        $this->assertSame([$a->id, $b->id], $rows->pluck('matched_student_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(['link', 'link'], $rows->pluck('planned_action')->all());
    }

    public function test_legacy_number_matches_through_the_legacy_table_and_the_ministry_number(): void
    {
        $a = $this->liveStudent();
        DB::table('legacy_study_numbers')->insert(['student_id' => $a->id, 'number' => '307400099', 'format' => '9', 'source' => 'import', 'created_at' => now(), 'updated_at' => now()]);
        $b = $this->liveStudent(['ministry_student_id' => '555000111']);
        $id = $this->stage('students', [
            $this->studentRow(5, ['identity_national_id' => null, 'legacy_study_number' => '307400099']),
            $this->studentRow(6, ['identity_national_id' => null, 'legacy_study_number' => '555000111']),
        ]);
        $rows = DB::table('import_rows')->where('import_batch_id', $id)->orderBy('id')->get();
        $this->assertSame([$a->id, $b->id], $rows->pluck('matched_student_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(['exact', 'exact'], $rows->pluck('match_status')->all());
    }

    public function test_national_id_of_one_student_with_legacy_number_of_another_is_a_conflict_hold(): void
    {
        $a = $this->liveStudent(['national_id' => '219800000010']);
        $b = $this->liveStudent();
        DB::table('legacy_study_numbers')->insert(['student_id' => $b->id, 'number' => '307400100', 'format' => '9', 'source' => 'import', 'created_at' => now(), 'updated_at' => now()]);
        $id = $this->stage('students', [$this->studentRow(7, ['identity_national_id' => '219800000010', 'legacy_study_number' => '307400100'])]);

        $row = $this->rowOf($id);
        $this->assertSame('conflict', $row->match_status);
        $this->assertSame('hold', $row->planned_action);
        $this->assertNull($row->matched_student_id);
        $this->assertArrayHasKey('E_IDENTITY_CONFLICT', $this->issueCodes($id));
        $this->assertNotSame($a->id, $b->id);
    }

    public function test_a_fuzzy_name_with_the_same_birth_date_always_needs_review_and_is_never_linked_automatically(): void
    {
        $live = $this->liveStudent([
            'first_name' => 'أحمد', 'father_name' => 'عبد الله', 'grandfather_name' => 'سالم', 'family_name' => 'الفيتوري', 'birth_date' => '2001-05-05',
        ]);
        $id = $this->stage('students', [$this->studentRow(8, [
            'identity_national_id' => '219800000777', 'legacy_study_number' => '307400200',
            'first_name' => 'احمد', 'father_name' => 'عبدالله', 'grandfather_name' => 'سالم', 'family_name' => 'الفيتورى', 'birth_date' => '2001-05-05',
        ])]);

        $row = $this->rowOf($id);
        $this->assertSame('needs_review', $row->match_status);
        $this->assertSame('hold', $row->planned_action);
        $this->assertSame($live->id, (int) $row->matched_student_id, 'the candidate is suggested, not applied');
        $this->assertArrayHasKey('W_NAME_DATE_MATCH', $this->issueCodes($id));
        $this->assertSame('needs_review', DB::table('import_batches')->where('id', $id)->value('status'));
    }

    public function test_same_name_with_a_different_birth_date_is_not_a_match(): void
    {
        $this->liveStudent(['first_name' => 'أحمد', 'father_name' => 'عبد الله', 'grandfather_name' => 'سالم', 'family_name' => 'الفيتوري', 'birth_date' => '2001-05-05']);
        $id = $this->stage('students', [$this->studentRow(9, ['first_name' => 'أحمد', 'father_name' => 'عبد الله', 'grandfather_name' => 'سالم', 'family_name' => 'الفيتوري', 'birth_date' => '2001-05-06'])]);
        $this->assertSame('none', $this->rowOf($id)->match_status);
    }

    public function test_the_same_person_repeated_inside_the_file_is_grouped_first_and_the_repeat_is_blocked(): void
    {
        $id = $this->stage('students', [$this->studentRow(10), $this->studentRow(10)]);
        $this->assertSame(1, $this->issueCodes($id)['E_DUP_IN_FILE'] ?? 0);
    }

    public function test_birth_date_is_required_in_the_students_file(): void
    {
        $id = $this->stage('students', [$this->studentRow(11, ['birth_date' => null])]);
        $issue = DB::table('import_issues')->where('import_batch_id', $id)->where('column_name', 'birth_date')->first();
        $this->assertNotNull($issue);
        $this->assertSame('blocker', $issue->severity);
        $this->assertStringContainsString('الصف 2', $issue->message_ar);
        $this->assertStringContainsString('birth_date', $issue->message_ar);
        $this->assertSame('invalid', $this->rowOf($id)->status);
    }

    public function test_name_folding_ignores_diacritics_alef_ya_and_ta_marbuta(): void
    {
        $this->assertSame(StudentMatcher::normalizeName('أَحمد عبدُ اللّه الفيتوريّ'), StudentMatcher::normalizeName('احمد عبد الله الفيتوري'));
        $this->assertSame(StudentMatcher::normalizeName('فاطمة موسى'), StudentMatcher::normalizeName('فاطمه موسي'));
    }

    public function test_twenty_percent_pre_existing_students_produce_zero_duplicates_after_execution(): void
    {
        $rows = [];
        $existing = [];
        for ($i = 1; $i <= 10; $i++) {
            $existing[$i] = $this->liveStudent(['national_id' => '2198300000' . str_pad((string) $i, 2, '0', STR_PAD_LEFT)]);
        }
        for ($i = 1; $i <= 50; $i++) {
            $rows[] = $i <= 10
                ? $this->studentRow($i, ['identity_national_id' => $existing[$i]->national_id, 'legacy_study_number' => '3075' . str_pad((string) $i, 5, '0', STR_PAD_LEFT)])
                : $this->studentRow($i);
        }
        $before = DB::table('students')->count();
        $id = $this->stageApproved('students', $rows);
        $this->execute($id)->assertExitCode(0);

        $this->assertSame($before + 40, DB::table('students')->count(), 'only the 40 new people were created');
        $this->assertSame(0, DB::table('students')->whereNotNull('national_id')->select('national_id')->groupBy('national_id')->havingRaw('count(*) > 1')->get()->count());
        $this->assertSame(50, DB::table('legacy_study_numbers')->where('import_batch_id', $id)->count(), 'every person, linked or new, holds the legacy number');
    }
}
