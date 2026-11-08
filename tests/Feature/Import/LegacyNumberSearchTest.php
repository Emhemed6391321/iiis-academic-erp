<?php

namespace Tests\Feature\Import;

use App\Models\Import\LegacyStudyNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use LogicException;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\BuildsExecutionFixtures;
use Tests\Support\BuildsImportFixtures;

/** T048: the legacy study number is permanent, text, multi-valued, searchable by exact value or prefix, and branch-isolated. */
class LegacyNumberSearchTest extends AcademicTestCase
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

    private function number($student, string $number, string $source = 'import'): void
    {
        DB::table('legacy_study_numbers')->insert(['student_id' => $student->id, 'number' => $number, 'format' => strlen($number) === 9 ? '9' : 'other', 'source' => $source, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_exact_and_prefix_search_find_the_student_with_leading_zeros_intact(): void
    {
        $a = $this->liveStudent();
        $this->number($a, '007470001');
        $b = $this->liveStudent();
        $this->number($b, '007470002');
        $user = $this->userWithRole('super_admin');

        $exact = $this->actingAs($user)->getJson('/api/v1/import/students/search?legacy_number=007470001')->assertOk();
        $this->assertSame([$a->id], collect($exact->json('data.items'))->pluck('student_id')->all());
        $this->assertSame('007470001', $exact->json('data.items.0.matched_numbers.0.number'));

        $prefix = $this->actingAs($user)->getJson('/api/v1/import/students/search?legacy_number=0074700')->assertOk();
        $this->assertEqualsCanonicalizing([$a->id, $b->id], collect($prefix->json('data.items'))->pluck('student_id')->all());
        $this->actingAs($user)->getJson('/api/v1/import/students/search?legacy_number=74700')->assertOk()->assertJsonPath('data.total', 0);
        $this->actingAs($user)->getJson('/api/v1/import/students/search')->assertStatus(422);
    }

    public function test_a_branch_user_sees_only_his_own_branch_and_central_sees_all(): void
    {
        $a = $this->enrollStudent($this->branchA);
        $b = $this->enrollStudent($this->branchB);
        $this->number($a, '307470001');
        $this->number($b, '307470002');

        $manager = $this->userWithRole('branch_manager', $this->branchA);
        $r = $this->actingAs($manager)->getJson('/api/v1/import/students/search?legacy_number=30747')->assertOk();
        $this->assertSame([$a->id], collect($r->json('data.items'))->pluck('student_id')->all());
        $this->actingAs($manager)->getJson('/api/v1/import/students/search?legacy_number=307470002')->assertOk()->assertJsonPath('data.total', 0);

        $central = $this->actingAs($this->userWithRole('super_admin'))->getJson('/api/v1/import/students/search?legacy_number=30747')->assertOk();
        $this->assertCount(2, $central->json('data.items'));
    }

    public function test_search_needs_the_students_view_permission_and_does_not_depend_on_the_import_module(): void
    {
        $this->assertTrue(\App\Support\Modules\FeatureSwitch::isOpen('historical_import'));
        \App\Support\Modules\FeatureSwitch::set('historical_import', false);
        $a = $this->enrollStudent($this->branchA);
        $this->number($a, '307470003');
        $this->actingAs($this->userWithRole('branch_manager', $this->branchA))->getJson('/api/v1/import/students/search?legacy_number=3074')->assertOk();
        $this->actingAs($this->userWithRole('hq_it_office'))->getJson('/api/v1/import/students/search?legacy_number=3074')->assertStatus(403);
    }

    public function test_two_students_with_the_same_number_are_flagged_as_a_conflict(): void
    {
        $a = $this->liveStudent();
        $b = $this->liveStudent();
        $this->number($a, '307470009');
        $this->number($b, '307470009');
        $r = $this->actingAs($this->userWithRole('super_admin'))->getJson('/api/v1/import/students/search?legacy_number=307470009')->assertOk();
        $this->assertCount(2, $r->json('data.items'));
        $this->assertTrue($r->json('data.items.0.conflict'));
        $this->assertTrue($r->json('data.conflict'));
    }

    public function test_the_students_list_filters_by_legacy_number_and_respects_the_branch(): void
    {
        $a = $this->enrollStudent($this->branchA);
        $b = $this->enrollStudent($this->branchB);
        $this->number($a, '307470004');
        $this->number($b, '307470005');
        $r = $this->actingAs($this->userWithRole('branch_manager', $this->branchA))->getJson('/api/v1/students?legacy_number=3074700')->assertOk();
        $this->assertSame([$a->id], collect($r->json('data.data'))->pluck('id')->all());
    }

    public function test_the_student_file_shows_every_legacy_number_with_its_date_and_source(): void
    {
        $a = $this->enrollStudent($this->branchA);
        $this->number($a, '307470006');
        $this->number($a, '412345678', 'manual');
        DB::table('legacy_study_numbers')->where('student_id', $a->id)->update(['first_seen_year_id' => $this->yearId('2018-2019')]);
        $r = $this->actingAs($this->userWithRole('branch_manager', $this->branchA))->getJson("/api/v1/students/{$a->id}")->assertOk();
        $numbers = collect($r->json('student.legacy_numbers'));
        $this->assertEqualsCanonicalizing(['307470006', '412345678'], $numbers->pluck('number')->all());
        $this->assertEqualsCanonicalizing(['import', 'manual'], $numbers->pluck('source')->all());
        $this->assertNotNull($numbers->first()['created_at']);
    }

    public function test_a_number_can_neither_be_changed_nor_deleted(): void
    {
        $a = $this->liveStudent();
        $this->number($a, '307470007');
        $n = LegacyStudyNumber::query()->firstOrFail();
        $n->number = '307470008';
        try {
            $n->save();
            $this->fail('the number was changed');
        } catch (LogicException) {
            $this->assertSame('307470007', DB::table('legacy_study_numbers')->value('number'));
        }
        try {
            $n->refresh()->delete();
            $this->fail('the number was deleted');
        } catch (LogicException) {
            $this->assertSame(1, DB::table('legacy_study_numbers')->count());
        }
        foreach (Route::getRoutes() as $route) {
            if (str_contains($route->uri(), 'legacy')) {
                $this->assertSame(['GET', 'HEAD'], $route->methods(), $route->uri() . ' offers a write method');
            }
        }
        $this->actingAs($this->userWithRole('super_admin'))->deleteJson('/api/v1/import/students/search')->assertStatus(405);
    }

    public function test_a_non_standard_format_warns_without_blocking(): void
    {
        $id = $this->stage('students', [$this->studentRow(1, ['legacy_study_number' => '12345'])]);
        $this->assertArrayHasKey('W_LEGACY_FORMAT', $this->issueCodes($id));
        $this->assertSame('validated', DB::table('import_batches')->where('id', $id)->value('status'));
        $this->approveBatch($id)->assertOk();
        $this->execute($id)->assertExitCode(0);
        $this->assertSame('12345', DB::table('legacy_study_numbers')->value('number'));
        $this->assertSame('other', DB::table('legacy_study_numbers')->value('format'));
    }

    public function test_the_inbox_lists_the_files_dropped_for_big_uploads(): void
    {
        file_put_contents(config('import.inbox_path') . DIRECTORY_SEPARATOR . 'students-2018.xlsx', 'x');
        file_put_contents(config('import.inbox_path') . DIRECTORY_SEPARATOR . 'notes.txt', 'x');
        $r = $this->actingAs($this->itUser())->getJson('/api/v1/import/inbox')->assertOk();
        $this->assertSame(['students-2018.xlsx'], collect($r->json('data.items'))->pluck('name')->all());
        $this->actingAs($this->userWithRole('hq_studies_exams_office_director'))->getJson('/api/v1/import/inbox')->assertStatus(403);
    }

    /**
     * SC-008: a search over 300k legacy numbers answers in under two seconds. Group `load` (it takes about ten seconds; tagged so a CI can skip it).
     *
     * @group load
     */
    public function test_search_over_three_hundred_thousand_numbers_stays_under_two_seconds(): void
    {
        $student = $this->liveStudent();
        $now = now()->toDateTimeString();
        for ($start = 0; $start < 300000; $start += 5000) {
            $rows = [];
            for ($i = $start; $i < $start + 5000; $i++) {
                $rows[] = ['student_id' => $student->id, 'number' => str_pad((string) (300000000 + $i), 9, '0', STR_PAD_LEFT), 'format' => '9', 'source' => 'import', 'created_at' => $now, 'updated_at' => $now];
            }
            foreach (array_chunk($rows, 2000) as $part) {
                DB::table('legacy_study_numbers')->insert($part);
            }
        }
        $this->assertSame(300000, DB::table('legacy_study_numbers')->count());
        $user = $this->userWithRole('super_admin');
        $t = microtime(true);
        $this->actingAs($user)->getJson('/api/v1/import/students/search?legacy_number=300123456')->assertOk()->assertJsonPath('data.total', 1);
        $exact = microtime(true) - $t;
        $t = microtime(true);
        $this->actingAs($user)->getJson('/api/v1/import/students/search?legacy_number=3001234')->assertOk();
        $prefix = microtime(true) - $t;
        $this->assertLessThan(2.0, $exact, "exact search took {$exact}s");
        $this->assertLessThan(2.0, $prefix, "prefix search took {$prefix}s");
    }
}
