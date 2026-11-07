<?php

namespace Tests\Feature\Academic;

use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;

/** T115 / plan.md rehearsal step 4: row count + sha256 per table; a changed protected row fails the diff. */
class SnapshotCountsCommandsTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearStudents();
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'snapcounts_' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function snap(string $name, ?string $columnsFrom = null): string
    {
        $path = $this->dir . DIRECTORY_SEPARATOR . $name;
        $this->artisan('academic:snapshot-counts', array_filter(['--out' => $path, '--columns-from' => $columnsFrom]))->assertExitCode(0);

        return $path;
    }

    public function test_snapshot_records_count_and_sha_per_table(): void
    {
        $this->enrollStudent($this->branchA);
        $path = $this->snap('a.json');

        $data = json_decode(file_get_contents($path), true);
        $this->assertSame(1, $data['tables']['students']['count']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $data['tables']['students']['sha256']);
        foreach (['student_grades', 'grade_batches', 'grade_logs', 'courses', 'branches', 'users'] as $t) {
            $this->assertArrayHasKey($t, $data['tables']);
        }
        $this->assertArrayNotHasKey('sqlite_sequence', $data['tables']);
    }

    public function test_identical_snapshots_pass(): void
    {
        $this->enrollStudent($this->branchA);
        $a = $this->snap('a.json');
        $b = $this->snap('b.json');

        $this->artisan('academic:diff-counts', ['before' => $a, 'after' => $b])->assertExitCode(0);
    }

    public function test_a_tampered_student_row_is_flagged(): void
    {
        $s = $this->enrollStudent($this->branchA);
        $a = $this->snap('a.json');
        DB::table('students')->where('id', $s->id)->update(['family_name' => 'تم العبث']);
        $b = $this->snap('b.json');

        $this->artisan('academic:diff-counts', ['before' => $a, 'after' => $b])
            ->expectsOutputToContain('students')
            ->assertExitCode(1);
    }

    public function test_allowed_growth_passes_but_other_growth_fails(): void
    {
        $this->enrollStudent($this->branchA);
        $a = $this->snap('a.json');
        DB::table('academic_years')->insert(['name' => '2040/2041', 'code' => '2040-2041', 'start_date' => '2040-09-01', 'end_date' => '2041-06-30', 'is_current' => false]);
        $b = $this->snap('b.json');
        $this->artisan('academic:diff-counts', ['before' => $a, 'after' => $b])->assertExitCode(0);

        $this->enrollStudent($this->branchA);
        $c = $this->snap('c.json');
        $this->artisan('academic:diff-counts', ['before' => $b, 'after' => $c])->assertExitCode(1);
    }

    public function test_new_tables_are_allowed_and_new_columns_do_not_fail_when_columns_are_pinned(): void
    {
        $this->enrollStudent($this->branchA);
        $a = $this->snap('a.json');
        \Illuminate\Support\Facades\Schema::table('branches', fn ($t) => $t->string('zz_extra', 5)->nullable());
        $b = $this->snap('b.json', $a);

        $this->artisan('academic:diff-counts', ['before' => $a, 'after' => $b])->assertExitCode(0);
    }

    public function test_a_missing_input_fails(): void
    {
        $this->artisan('academic:diff-counts', ['before' => 'nope1.json', 'after' => 'nope2.json'])->assertExitCode(1);
    }
}
