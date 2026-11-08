<?php

namespace Tests\Feature\Import;

use App\Services\Import\TemplateSpec;
use Database\Seeders\ImportFixtureSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\BuildsExecutionFixtures;
use Tests\Support\BuildsImportFixtures;

/** T059: the synthetic-data command is deterministic, refuses production, produces the 20% / 2% / 1% mix, and the demo seeder stays inside staging. */
class PerfSeedTest extends AcademicTestCase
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

    /** @return array<string, string> file name => sha256 */
    private function hashes(string $dir): array
    {
        $out = [];
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*.csv') ?: [] as $f) {
            $out[basename($f)] = hash_file('sha256', $f);
        }
        ksort($out);

        return $out;
    }

    private function perfSeed(string $dir, array $o = []): \Illuminate\Testing\PendingCommand
    {
        return $this->artisan('import:perf-seed', $o + ['--out' => $dir, '--students' => 200, '--marks' => 600, '--seed' => 3]);
    }

    public function test_the_same_seed_gives_the_same_files_and_a_different_seed_does_not(): void
    {
        $a = $this->importTmp . '/a';
        $b = $this->importTmp . '/b';
        $c = $this->importTmp . '/c';
        $this->perfSeed($a)->assertExitCode(0);
        DB::table('students')->delete();
        $this->perfSeed($b)->assertExitCode(0);
        DB::table('students')->delete();
        $this->perfSeed($c, ['--seed' => 4])->assertExitCode(0);
        $this->assertSame($this->hashes($a), $this->hashes($b));
        $this->assertNotSame($this->hashes($a), $this->hashes($c));
        $this->assertSame(['enrollments.csv', 'marks-001.csv', 'students.csv'], array_keys($this->hashes($a)));
    }

    public function test_it_refuses_to_run_in_production_and_without_an_output_folder_or_code_tables(): void
    {
        $this->app['env'] = 'production';
        $this->perfSeed($this->importTmp . '/p')->assertExitCode(1);
        $this->assertFileDoesNotExist($this->importTmp . '/p/students.csv');
        $this->assertSame(0, DB::table('students')->count());
        $this->app['env'] = 'testing';
        $this->artisan('import:perf-seed')->assertExitCode(1);
        DB::table('import_code_maps')->where('map_type', 'subject')->update(['is_active' => false]);
        $this->perfSeed($this->importTmp . '/q')->assertExitCode(1);
    }

    public function test_the_mix_is_twenty_percent_existing_two_percent_errors_and_one_percent_look_alikes(): void
    {
        $dir = $this->importTmp . '/mix';
        $this->perfSeed($dir, ['--students' => 400, '--marks' => 1200])->assertExitCode(0);
        $this->assertSame(80, DB::table('students')->count(), '20% already exist');

        $lines = file($dir . '/students.csv', FILE_IGNORE_NEW_LINES);
        $this->assertCount(401, $lines);
        $this->assertSame(implode(',', TemplateSpec::headers('students')), $lines[0]);
        $this->assertSame(1200, array_sum(array_map(fn ($f) => count(file($f)) - 1, glob($dir . '/marks-*.csv'))));

        $id = $this->actingAs($this->itUser())->post('/api/v1/import/batches', ['template_type' => 'students', 'file' => new \Illuminate\Http\UploadedFile($dir . '/students.csv', 'students.csv', null, null, true)], ['Accept' => 'application/json'])->assertStatus(201)->json('data.id');
        $this->validateBatch($id);
        $codes = $this->issueCodes($id);
        $this->assertSame(8, $codes['E_TYPE'] ?? 0, 'the 2% scattered errors (bad dates)');
        fwrite(STDERR, "LIVE " . json_encode(DB::table("students")->where("family_name", "البرعصي65")->get(["first_name","father_name","grandfather_name","birth_date"]), JSON_UNESCAPED_UNICODE) . "
"); $fuzzy = DB::table('import_rows')->where('import_batch_id', $id)->where('match_status', 'needs_review')->count();
        $this->assertGreaterThanOrEqual(3, $fuzzy, 'the 1% look-alikes wait for a person to decide');
        $this->assertSame(80, DB::table('import_rows')->where('import_batch_id', $id)->where('match_status', 'exact')->count(), 'the existing 20% are exact matches');
    }

    public function test_the_marks_files_respect_the_row_cap_per_file(): void
    {
        config(['import.max_file_rows' => 500]);
        $dir = $this->importTmp . '/cap';
        $this->perfSeed($dir, ['--marks' => 1300, '--students' => 400])->assertExitCode(0);
        $files = glob($dir . '/marks-*.csv');
        $this->assertCount(3, $files);
        foreach ($files as $f) {
            $this->assertLessThanOrEqual(500, count(file($f)) - 1);
        }
    }

    public function test_the_demo_seeder_builds_a_small_validated_batch_that_touches_no_live_table(): void
    {
        $this->itUser();
        $live = $this->rowSnapshot('students');
        (new ImportFixtureSeeder())->run();
        $batch = DB::table('import_batches')->first();
        $this->assertNotNull($batch);
        $this->assertLessThanOrEqual(100, (int) $batch->rows_total);
        $this->assertContains($batch->status, ['validated', 'needs_review']);
        $this->assertNull($batch->approved_by);
        $this->assertSame($live, $this->rowSnapshot('students'));

        $this->app['env'] = 'production';
        $this->expectException(\RuntimeException::class);
        (new ImportFixtureSeeder())->run();
    }
}
