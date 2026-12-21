<?php

namespace Tests\Feature\Import;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\DbSnapshot;

/** T006: the four 007 migrations are additive, idempotent, loud about missing upstream tables and reversible only while empty. */
class MigrationsTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;

    private const FILES = [
        'tables' => '2027_01_05_000001_create_import_tables',
        'provenance' => '2027_01_05_000002_add_import_provenance_columns',
        'codes' => '2027_01_05_000003_seed_import_code_maps',
        'permissions' => '2027_01_05_000004_add_import_permissions',
    ];

    private const IMPORT_TABLES = [
        'import_batches', 'import_rows', 'import_issues', 'import_row_keys', 'import_code_maps', 'legacy_study_numbers',
        'import_discrepancies', 'import_field_changes', 'import_runtime_locks',
    ];

    private const PROVENANCE_TABLES = ['students', 'student_enrollments', 'mark_sheets', 'marks', 'enrollment_results', 'subject_results'];

    private const PERMISSIONS = [
        'import.view', 'import.upload', 'import.codes.manage', 'import.matches.resolve', 'import.approve', 'import.execute',
        'import.rollback', 'import.discrepancies.review',
    ];

    private function migration(string $key): object
    {
        return require database_path('migrations/' . self::FILES[$key] . '.php');
    }

    private function runAll(): void
    {
        foreach (array_keys(self::FILES) as $key) {
            $this->migration($key)->up();
        }
    }

    public function test_files_exist_and_every_table_is_created(): void
    {
        foreach (self::FILES as $name) {
            $this->assertFileExists(database_path("migrations/{$name}.php"));
        }
        foreach (self::IMPORT_TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
    }

    public function test_lookup_indexes_exist_and_the_migration_repeats_safely(): void
    {
        (require database_path('migrations/2027_03_22_000001_add_import_lookup_indexes.php'))->up();
        $this->assertTrue(Schema::hasIndex('import_issues', 'idx_import_issues_row'));
        $this->assertTrue(Schema::hasIndex('import_rows', 'idx_import_rows_person'));
        $this->assertTrue(Schema::hasIndex('students', 'idx_students_ministry_student_id'));
    }

    /** 2.24.0: SQLite must reach the rows of one sheet (or one student) through their own index, not through import_voided_at. */
    public function test_the_voided_indexes_hold_voided_rows_only_and_are_not_chosen_for_live_rows(): void
    {
        (require database_path('migrations/2027_03_22_000003_narrow_import_voided_indexes.php'))->up();
        $this->migration('provenance')->up(); // repeating the old migration does not bring the wide index back
        foreach (self::PROVENANCE_TABLES as $table) {
            $sql = DB::table('sqlite_master')->where('name', "idx_{$table}_import_voided")->value('sql');
            $this->assertStringContainsString('is not null', (string) $sql, $table);
        }
        $plan = implode(' ', array_column(DB::select('explain query plan select * from marks where import_voided_at is null and mark_sheet_id = 1 order by id'), 'detail'));
        $this->assertStringContainsString('uk_mark', $plan);
        $this->assertTrue(Schema::hasIndex('mark_sheets', 'idx_sheet_year_subject'));
    }

    public function test_provenance_columns_exist_on_the_six_tables_with_a_unique_row_index(): void
    {
        foreach (self::PROVENANCE_TABLES as $table) {
            $this->assertTrue(Schema::hasColumns($table, ['import_batch_id', 'import_row_id', 'import_voided_at']), $table);
            $unique = collect(Schema::getIndexes($table))->contains(fn ($i) => $i['unique'] && $i['columns'] === ['import_row_id']);
            $this->assertTrue($unique, "{$table}.import_row_id unique");
            $this->assertTrue(Schema::hasIndex($table, ['import_batch_id']), "{$table}.import_batch_id index");
            $this->assertTrue(Schema::hasIndex($table, ['import_voided_at']), "{$table}.import_voided_at index");
        }
        $this->assertTrue(Schema::hasIndex('students', ['birth_date']));
    }

    public function test_many_null_row_ids_are_allowed_but_a_repeated_value_is_not(): void
    {
        $a = $this->enrollStudent($this->branchA);
        $b = $this->enrollStudent($this->branchA);
        $this->assertNull(DB::table('students')->where('id', $a->id)->value('import_row_id'));
        $this->assertNull(DB::table('students')->where('id', $b->id)->value('import_row_id'));

        DB::table('students')->where('id', $a->id)->update(['import_row_id' => 77]);
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        DB::table('students')->where('id', $b->id)->update(['import_row_id' => 77]);
    }

    public function test_running_every_migration_twice_changes_nothing(): void
    {
        $tables = array_merge(self::IMPORT_TABLES, self::PROVENANCE_TABLES, ['permissions', 'roles', 'role_permissions', 'branches', 'subjects', 'academic_years']);
        $this->runAll();
        $before = DbSnapshot::capture($tables);
        $this->runAll();
        $this->assertSame([], DbSnapshot::changed($before, DbSnapshot::capture($tables)));
    }

    public function test_the_provenance_migration_changes_no_existing_data(): void
    {
        $this->enrollStudent($this->branchA);
        $before = DbSnapshot::capture(self::PROVENANCE_TABLES);
        $this->migration('provenance')->up();
        $this->assertSame([], DbSnapshot::changed($before, DbSnapshot::capture(self::PROVENANCE_TABLES)));
    }

    public function test_the_migration_fails_loudly_naming_the_missing_upstream_table(): void
    {
        Schema::disableForeignKeyConstraints();
        Schema::drop('subject_results');
        try {
            $this->migration('provenance')->up();
            $this->fail('a missing 005 table must stop the migration');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('subject_results', $e->getMessage());
        }
    }

    public function test_every_foreign_key_of_the_new_tables_restricts_deletion(): void
    {
        $withFk = 0;
        foreach (self::IMPORT_TABLES as $table) {
            foreach (Schema::getForeignKeys($table) as $fk) {
                $withFk++;
                $this->assertSame('restrict', strtolower($fk['on_delete']), "{$table}.{$fk['columns'][0]}");
            }
        }
        $this->assertGreaterThan(5, $withFk);
        foreach (self::PROVENANCE_TABLES as $table) {
            foreach (Schema::getForeignKeys($table) as $fk) {
                $this->assertNotContains('import_batch_id', $fk['columns']);
                $this->assertNotContains('import_row_id', $fk['columns']);
            }
        }
    }

    public function test_the_shape_of_the_key_columns_and_indexes(): void
    {
        $this->assertTrue(Schema::hasColumns('import_batches', ['public_no', 'status', 'template_type', 'file_sha256', 'phase', 'cursor_row_id', 'parent_batch_id', 'backup_ledger_id']));
        $this->assertTrue(collect(Schema::getIndexes('import_batches'))->contains(fn ($i) => $i['unique'] && $i['columns'] === ['public_no']));
        $this->assertTrue(collect(Schema::getIndexes('import_rows'))->contains(fn ($i) => $i['unique'] && $i['columns'] === ['import_batch_id', 'file_row_no']));
        $this->assertTrue(collect(Schema::getIndexes('import_row_keys'))->contains(fn ($i) => $i['unique'] && $i['columns'] === ['import_batch_id', 'natural_key']));
        $this->assertTrue(collect(Schema::getIndexes('legacy_study_numbers'))->contains(fn ($i) => $i['unique'] && $i['columns'] === ['student_id', 'number']));
        $this->assertTrue(Schema::hasIndex('legacy_study_numbers', ['number']));
        $this->assertTrue(collect(Schema::getIndexes('legacy_study_numbers'))->contains(fn ($i) => $i['unique'] && $i['columns'] === ['import_row_id']));
        foreach (['import_batches' => 'status', 'import_rows' => 'status', 'import_issues' => 'severity'] as $table => $column) {
            $this->assertSame('varchar', strtolower(collect(Schema::getColumns($table))->firstWhere('name', $column)['type_name']), "{$table}.{$column} is a plain string");
        }
        $this->assertSame('varchar', strtolower(collect(Schema::getColumns('legacy_study_numbers'))->firstWhere('name', 'number')['type_name']), 'study numbers keep their leading zeros');
    }

    public function test_code_maps_are_seeded_from_the_catalog_and_the_seed_is_reapplied_without_duplicates(): void
    {
        $this->assertGreaterThan(0, DB::table('import_code_maps')->where('map_type', 'enrollment_type')->count());
        $this->assertSame(2, DB::table('import_code_maps')->where('map_type', 'gender')->count());
        $this->assertSame(1, DB::table('import_code_maps')->where('map_type', 'section')->count());
        $this->migration('codes')->up(); // the subject catalogue is seeded after the migration ran: the first re-run may add its rows
        $count = DB::table('import_code_maps')->count();
        $this->migration('codes')->up();
        $this->assertSame($count, DB::table('import_code_maps')->count());

        $branch = DB::table('branches')->whereNotNull('exam_center_code')->first();
        if ($branch) {
            $row = DB::table('import_code_maps')->where('map_type', 'branch')->where('external_code', (string) $branch->exam_center_code)->first();
            $this->assertNotNull($row);
            $this->assertSame((int) $branch->id, (int) $row->target_id);
        }
    }

    public function test_the_eight_permissions_exist_and_follow_the_role_matrix(): void
    {
        $super = Role::where('name', 'super_admin')->firstOrFail();
        foreach (self::PERMISSIONS as $code) {
            $permission = Permission::where('code', $code)->first();
            $this->assertNotNull($permission, $code);
            $this->assertSame('import', $permission->module, $code);
            $this->assertTrue($super->permissions()->where('code', $code)->exists(), "super_admin lacks {$code}");
        }
        $this->assertSame(8, Permission::where('code', 'like', 'import.%')->count());

        $matrix = [
            'hq_it_office' => self::PERMISSIONS,
            'hq_studies_exams_office_director' => ['import.view', 'import.discrepancies.review'],
            'hq_exams_director' => [], 'hq_student_affairs' => [], 'branch_manager' => [], 'branch_exams_officer' => [],
        ];
        foreach ($matrix as $roleName => $expected) {
            $role = Role::where('name', $roleName)->first();
            if ($role === null) {
                continue;
            }
            $actual = $role->permissions()->where('code', 'like', 'import.%')->pluck('code')->sort()->values()->all();
            $this->assertSame(collect($expected)->sort()->values()->all(), $actual, $roleName);
        }
    }

    public function test_a_missing_director_role_fails_the_permissions_migration_before_writing_anything(): void
    {
        DB::table('role_permissions')->whereIn('permission_id', Permission::where('code', 'like', 'import.%')->pluck('id'))->delete();
        Permission::where('code', 'like', 'import.%')->delete();
        DB::table('roles')->where('name', 'hq_studies_exams_office_director')->update(['name' => 'hq_director_renamed_for_test']);

        try {
            $this->migration('permissions')->up();
            $this->fail('gate G3: the migration must fail without the director role');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            $this->assertStringContainsString('hq_studies_exams_office_director', $e->getMessage());
        }
        $this->assertSame(0, Permission::where('code', 'like', 'import.%')->count());
    }

    public function test_down_refuses_while_data_exists_and_works_when_empty(): void
    {
        // provenance: refuses while a row carries a batch id
        $s = $this->enrollStudent($this->branchA);
        DB::table('students')->where('id', $s->id)->update(['import_batch_id' => 5]);
        try {
            $this->migration('provenance')->down();
            $this->fail('down() must refuse while imported rows exist');
        } catch (RuntimeException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('students', 'import_batch_id'));
        DB::table('students')->where('id', $s->id)->update(['import_batch_id' => null]);

        // tables: refuses while a batch exists
        DB::table('import_batches')->insert(['public_no' => 'IMP-2026-0001', 'status' => 'uploaded', 'template_type' => 'students', 'created_at' => now(), 'updated_at' => now()]);
        try {
            $this->migration('tables')->down();
            $this->fail('down() must refuse while a batch exists');
        } catch (RuntimeException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        $this->assertTrue(Schema::hasTable('import_batches'));

        // empty: both go
        DB::table('import_batches')->delete();
        $this->migration('codes')->down();
        $this->migration('provenance')->down();
        foreach (self::PROVENANCE_TABLES as $table) {
            $this->assertFalse(Schema::hasColumn($table, 'import_row_id'), $table);
        }
        $this->migration('tables')->down();
        foreach (self::IMPORT_TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }
    }
}
