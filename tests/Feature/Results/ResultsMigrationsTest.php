<?php

namespace Tests\Feature\Results;

use App\Models\Permission;
use App\Models\Role;
use App\Services\Safety\AppendOnlyGuard;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\AcademicTestCase;
use Tests\Support\DbSnapshot;
use Tests\Support\Fingerprint;

/** T006 / data-model / SC-011: additive, guarded, restrictive, reversible only while empty, no change to existing tables. */
class ResultsMigrationsTest extends AcademicTestCase
{
    private const FILES = [
        'results' => '2026_12_10_000001_create_results_tables',
        'rounds' => '2026_12_10_000002_create_rounds_and_releases_tables',
        'appeals' => '2026_12_10_000003_create_appeals_tables',
        'changes' => '2026_12_10_000004_create_enrollment_change_requests_table',
        'rollover' => '2026_12_10_000005_create_rollover_tables',
        'recompute' => '2026_12_10_000006_create_recompute_and_year_closing_tables',
        'permissions' => '2026_12_10_000007_seed_results_permissions_and_settings',
    ];

    private const NEW_TABLES = [
        'subject_results', 'enrollment_results', 'round_assignments', 'round_assignment_subjects', 'result_releases',
        'appeals', 'appeal_subjects', 'enrollment_change_requests', 'rollover_runs', 'rollover_items',
        'result_recompute_runs', 'year_closing_events',
    ];

    private const PERMISSIONS = [
        'results.view', 'results.compute', 'results.request_release', 'results.approve_release', 'results.announce',
        'appeals.file', 'appeals.review', 'appeals.decide',
        'enrollment_changes.request', 'enrollment_changes.apply_suspension', 'enrollment_changes.decide',
        'rollover.plan', 'rollover.run', 'rollover.override', 'year.close',
        'results.recompute_request', 'results.recompute_approve',
    ];

    private const EXISTING = [
        'students', 'student_enrollments', 'grade_batches', 'student_grades', 'grade_logs', 'courses', 'branches', 'users',
        'marks', 'mark_sheets', 'administrative_requests', 'administrative_decisions',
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

    public function test_every_migration_file_exists_and_all_tables_are_created(): void
    {
        foreach (self::FILES as $name) {
            $this->assertFileExists(database_path("migrations/{$name}.php"));
        }
        foreach (self::NEW_TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
    }

    public function test_running_every_migration_twice_changes_nothing(): void
    {
        $tables = array_merge(self::NEW_TABLES, self::EXISTING, ['permissions', 'roles', 'role_permissions', 'system_central_settings']);
        $this->runAll();
        $before = DbSnapshot::capture($tables);
        $this->runAll();

        $this->assertSame([], DbSnapshot::changed($before, DbSnapshot::capture($tables)));
    }

    public function test_every_foreign_key_of_the_new_tables_restricts_deletion(): void
    {
        $total = 0;
        foreach (self::NEW_TABLES as $table) {
            foreach (Schema::getForeignKeys($table) as $fk) {
                $total++;
                $this->assertSame('restrict', strtolower($fk['on_delete']), "{$table}.{$fk['columns'][0]}");
            }
        }
        $this->assertGreaterThan(30, $total, 'the tables really are linked by foreign keys');
        $this->assertNotEmpty(Schema::getForeignKeys('enrollment_results'));
        $this->assertNotEmpty(Schema::getForeignKeys('rollover_items'));
    }

    public function test_the_unique_indexes_exist_with_the_contract_columns(): void
    {
        $expected = [
            'enrollment_results' => [['enrollment_id', 'round']],
            'subject_results' => [['enrollment_id', 'subject_id', 'round']],
            'result_releases' => [['branch_id', 'academic_year_id', 'round']],
            'round_assignments' => [['enrollment_id', 'round']],
            'round_assignment_subjects' => [['round_assignment_id', 'subject_id']],
            'appeals' => [['appeal_number'], ['open_key']],
            'appeal_subjects' => [['appeal_id', 'subject_id']],
            'enrollment_change_requests' => [['request_number'], ['open_key'], ['suspension_once_key']],
            'rollover_runs' => [['branch_id', 'from_year_id', 'to_year_id']],
            'rollover_items' => [['source_enrollment_id'], ['target_enrollment_id']],
        ];
        foreach ($expected as $table => $uniques) {
            $actual = collect(Schema::getIndexes($table))->filter(fn ($i) => $i['unique'])->map(fn ($i) => $i['columns'])->all();
            foreach ($uniques as $columns) {
                $this->assertContains($columns, $actual, "{$table} unique (" . implode(',', $columns) . ')');
            }
        }
    }

    public function test_provenance_columns_are_nullable_and_source_defaults_to_computed(): void
    {
        foreach (['enrollment_results', 'subject_results'] as $table) {
            $columns = collect(Schema::getColumns($table))->keyBy('name');
            foreach (['rule_set_version_id', 'engine_version', 'inputs_hash'] as $name) {
                $this->assertTrue($columns[$name]['nullable'], "{$table}.{$name} must be NULLABLE (imported official results)");
            }
            $this->assertStringContainsString('COMPUTED', (string) $columns['source']['default'], "{$table}.source default");
            $this->assertFalse($columns['source']['nullable']);
        }
        $this->assertTrue(Schema::hasColumns('enrollment_results', [
            'branch_id', 'academic_year_id', 'enrollment_id', 'round', 'state', 'outcome', 'unexcused_absences', 'percentage', 'grade_band', 'detail', 'missing_subjects', 'computed_at',
        ]));
        $this->assertTrue(Schema::hasColumns('subject_results', ['branch_id', 'enrollment_id', 'subject_id', 'round', 'state', 'outcome', 'detail', 'computed_at']));
        $this->assertFalse(Schema::hasColumn('enrollment_results', 'round_cycle'), 'renamed to round (INTEGRATION 4.4)');
    }

    public function test_statuses_are_plain_strings(): void
    {
        $strings = [
            'enrollment_results' => ['round', 'state', 'outcome', 'source'], 'subject_results' => ['round', 'state', 'outcome', 'source'],
            'round_assignments' => ['round', 'reason', 'status'], 'result_releases' => ['round', 'state'], 'appeals' => ['status'],
            'appeal_subjects' => ['review_outcome'], 'enrollment_change_requests' => ['type', 'origin', 'status'],
            'rollover_runs' => ['status'], 'rollover_items' => ['status', 'outcome'], 'result_recompute_runs' => ['status'],
            'year_closing_events' => ['action', 'basis'],
        ];
        foreach ($strings as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertSame('varchar', strtolower(collect(Schema::getColumns($table))->firstWhere('name', $column)['type_name']), "{$table}.{$column}");
            }
        }
    }

    public function test_the_year_closing_table_is_append_only_in_the_database(): void
    {
        $this->assertTrue(app(AppendOnlyGuard::class)->isInstalled('year_closing_events'));
    }

    public function test_down_refuses_while_a_new_table_holds_rows_and_drops_empty_ones(): void
    {
        $year = DB::table('academic_years')->value('id');
        $user = $this->superAdmin();
        DB::table('year_closing_events')->insert([
            'academic_year_id' => $year, 'action' => 'CLOSE', 'basis' => 'CENTRAL_DECISION', 'actor_id' => $user->id,
            'reason' => 'اختبار', 'created_at' => now(),
        ]);
        try {
            $this->migration('recompute')->down();
            $this->fail('down() must refuse while year_closing_events has rows');
        } catch (RuntimeException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        $this->assertTrue(Schema::hasTable('year_closing_events'));
        $this->assertTrue(Schema::hasTable('result_recompute_runs'));
    }

    public function test_down_drops_empty_tables_in_dependency_order(): void
    {
        foreach (['recompute', 'rollover', 'changes', 'appeals', 'rounds', 'results'] as $key) {
            $this->migration($key)->down();
        }
        foreach (self::NEW_TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }
        $this->runAll();
        $this->assertTrue(Schema::hasTable('enrollment_results'));
    }

    public function test_the_seventeen_permissions_exist_and_super_admin_holds_them_all(): void
    {
        $super = Role::where('name', 'super_admin')->firstOrFail();
        $this->assertCount(17, self::PERMISSIONS);
        foreach (self::PERMISSIONS as $code) {
            $this->assertNotNull(Permission::where('code', $code)->first(), $code);
            $this->assertTrue($super->permissions()->where('code', $code)->exists(), "super_admin lacks {$code}");
        }
        foreach (['results.rollover_override', 'results.close_year'] as $typo) {
            $this->assertNull(Permission::where('code', $typo)->first(), "{$typo} is a typo of INTEGRATION 3.2");
        }
    }

    public function test_a_missing_director_role_fails_the_migration_before_writing_anything(): void
    {
        DB::table('role_permissions')->whereIn('permission_id', Permission::whereIn('code', self::PERMISSIONS)->pluck('id'))->delete();
        Permission::whereIn('code', self::PERMISSIONS)->delete();
        DB::table('roles')->where('name', 'hq_studies_exams_office_director')->update(['name' => 'hq_director_renamed_for_test']);

        try {
            $this->migration('permissions')->up();
            $this->fail('gate G3: the migration must fail without the director role');
        } catch (ModelNotFoundException $e) {
            $this->assertStringContainsString('hq_studies_exams_office_director', $e->getMessage());
        }
        $this->assertSame(0, Permission::whereIn('code', self::PERMISSIONS)->count(), 'nothing is written before the gate passes');
    }

    public function test_optional_roles_that_are_missing_are_skipped_with_a_log_line(): void
    {
        DB::table('role_permissions')->whereIn('permission_id', Permission::whereIn('code', self::PERMISSIONS)->pluck('id'))->delete();
        DB::table('roles')->where('name', 'hq_exams_director')->update(['name' => 'hq_exams_director_renamed_for_test']);
        Log::spy();

        $this->migration('permissions')->up();

        Log::shouldHaveReceived('info')->withArgs(fn ($message) => str_contains((string) $message, 'hq_exams_director'))->once();
        $this->assertSame(17, Role::where('name', 'super_admin')->firstOrFail()->permissions()->whereIn('code', self::PERMISSIONS)->count());
    }

    public function test_the_rollover_v2_setting_is_seeded_on_and_never_overwritten(): void
    {
        $this->assertSame('1', (string) DB::table('system_central_settings')->where('setting_key', 'rollover_v2')->value('setting_value'));
        DB::table('system_central_settings')->where('setting_key', 'rollover_v2')->update(['setting_value' => '0']);
        $this->migration('permissions')->up();
        $this->assertSame('0', (string) DB::table('system_central_settings')->where('setting_key', 'rollover_v2')->value('setting_value'), 'a value edited later is kept');
    }

    public function test_existing_tables_are_untouched_and_student_enrollments_gains_no_column(): void
    {
        $columns = Schema::getColumnListing('student_enrollments');
        $fingerprint = Fingerprint::take();
        $this->runAll();
        $this->assertSame($columns, Schema::getColumnListing('student_enrollments'), '005 adds nothing to 003 student_enrollments');
        $this->assertSame([], Fingerprint::diff($fingerprint, Fingerprint::take()), 'SC-011: a re-run never touches existing data');
    }

    public function test_the_migrations_never_write_to_the_legacy_grade_tables(): void
    {
        foreach (self::FILES as $name) {
            $code = file_get_contents(database_path("migrations/{$name}.php"));
            foreach (['grade_batches', 'student_grades', 'grade_logs', 'student_enrollments', 'students'] as $existing) {
                $this->assertDoesNotMatchRegularExpression("/Schema::(table|drop\\w*|rename)\\(\\s*'{$existing}'/", $code, "{$name} must not alter {$existing}");
                $this->assertDoesNotMatchRegularExpression("/table\\('{$existing}'\\)\\s*(->\\w+\\([^;]*?\\))*?\\s*->(insert|update|delete|truncate|upsert)/is", $code, "{$name} must only read {$existing}");
            }
        }
    }
}
