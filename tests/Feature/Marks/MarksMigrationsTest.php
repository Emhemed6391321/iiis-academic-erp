<?php

namespace Tests\Feature\Marks;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\AcademicTestCase;
use Tests\Support\DbSnapshot;

/** T006 / data-model "Planned migrations" / SC-007: additive, guarded, restrictive, reversible only while empty. */
class MarksMigrationsTest extends AcademicTestCase
{
    private const FILES = [
        'core' => '2026_12_01_000001_create_marks_core_tables',
        'unlock' => '2026_12_01_000002_create_unlock_requests_table',
        'seats' => '2026_12_01_000003_create_seat_and_confidential_tables',
        'systems' => '2026_12_01_000004_create_academic_year_grade_systems_table',
        'permissions' => '2026_12_01_000005_seed_marks_permissions_and_roles',
        'patterns' => '2026_12_01_000006_seed_default_seat_patterns',
    ];

    private const NEW_TABLES = [
        'mark_sheets', 'marks', 'mark_approval_events', 'unlock_requests', 'seat_number_patterns', 'seat_numbers',
        'confidential_numbers', 'academic_year_grade_systems',
    ];

    private const PERMISSIONS = [
        'marks.view', 'marks.enter', 'marks.enter_diploma', 'marks.approve_branch', 'marks.approve_central', 'marks.unlock_request',
        'marks.unlock_decide', 'marks.seats_branch', 'marks.seats_central', 'marks.confidential_manage', 'marks.audit_view',
    ];

    private const LEGACY = ['grade_batches', 'student_grades', 'grade_logs', 'students', 'courses', 'branches', 'users'];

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
        $tables = array_merge(self::NEW_TABLES, self::LEGACY, ['permissions', 'roles', 'role_permissions']);
        $this->runAll(); // the first run also fills rows for years the seeder created after the schema migrations
        $before = DbSnapshot::capture($tables);
        $this->runAll();
        $after = DbSnapshot::capture($tables);

        $this->assertSame([], DbSnapshot::changed($before, $after));
    }

    public function test_every_foreign_key_of_the_new_tables_restricts_deletion(): void
    {
        foreach (self::NEW_TABLES as $table) {
            foreach (Schema::getForeignKeys($table) as $fk) {
                $this->assertSame('restrict', strtolower($fk['on_delete']), "{$table}.{$fk['columns'][0]}");
            }
        }
        $this->assertNotEmpty(Schema::getForeignKeys('mark_sheets'));
        $this->assertNotEmpty(Schema::getForeignKeys('marks'));
    }

    public function test_the_unique_indexes_exist_with_the_contract_columns(): void
    {
        $expected = [
            'mark_sheets' => ['uk_sheet' => ['branch_id', 'academic_year_id', 'study_level_id', 'subject_id', 'period_key', 'round']],
            'marks' => ['uk_mark' => ['mark_sheet_id', 'enrollment_id']],
            'unlock_requests' => ['uk_unlock_open' => ['open_key']],
            'seat_numbers' => [
                'uk_seat' => ['academic_year_id', 'scope', 'branch_key', 'seat_number'],
                'uk_seat_enrollment' => ['enrollment_id', 'scope'],
            ],
            'confidential_numbers' => ['uk_conf_year_code' => ['academic_year_id', 'code']],
        ];
        foreach ($expected as $table => $indexes) {
            $actual = collect(Schema::getIndexes($table))->keyBy('name');
            foreach ($indexes as $name => $columns) {
                $this->assertTrue($actual->has($name), "{$table}.{$name}");
                $this->assertTrue($actual[$name]['unique'], "{$table}.{$name} unique");
                $this->assertSame($columns, $actual[$name]['columns'], "{$table}.{$name} columns");
            }
        }
        $this->assertTrue(collect(Schema::getIndexes('unlock_requests'))->contains(fn ($i) => $i['unique'] && $i['columns'] === ['request_number']));
    }

    public function test_the_shape_of_the_core_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('mark_sheets', [
            'branch_id', 'academic_year_id', 'study_level_id', 'subject_id', 'period_key', 'operational_window_id', 'source', 'round',
            'component', 'rule_set_version_id', 'requires_central', 'status', 'teacher_name', 'reapproval', 'version',
            'branch_approved_by', 'branch_approved_at', 'central_approved_by', 'central_approved_at', 'returned_by', 'returned_at', 'return_reason',
        ]));
        $this->assertTrue(Schema::hasColumns('marks', [
            'mark_sheet_id', 'enrollment_id', 'branch_id', 'raw_value', 'entry_status', 'is_required', 'max_value', 'min_value',
            'roster_state', 'unlock_request_id', 'version', 'last_batch_uuid', 'entered_by', 'updated_by',
        ]));
        $this->assertTrue(Schema::hasColumns('mark_approval_events', ['mark_sheet_id', 'action', 'from_status', 'to_status', 'actor_id', 'note', 'unlock_request_id', 'created_at']));
        $this->assertTrue(Schema::hasColumns('unlock_requests', ['request_number', 'open_key', 'origin_type', 'origin_id', 'administrative_request_id', 'status', 'mark_id']));
        // no derived column ever exists (Principle V)
        foreach (['total', 'percentage', 'band', 'pass', 'result'] as $derived) {
            $this->assertFalse(Schema::hasColumn('marks', $derived), $derived);
        }
        foreach (['mark_sheets' => 'status', 'marks' => 'entry_status', 'unlock_requests' => 'status'] as $table => $column) {
            $this->assertSame('varchar', strtolower(collect(Schema::getColumns($table))->firstWhere('name', $column)['type_name']), "{$table}.{$column} is a plain string");
        }
    }

    public function test_the_approval_event_table_is_append_only_in_the_database(): void
    {
        $this->assertTrue(app(\App\Services\Safety\AppendOnlyGuard::class)->isInstalled('mark_approval_events'));
    }

    public function test_down_refuses_while_a_new_table_holds_rows(): void
    {
        $this->assertGreaterThan(0, DB::table('seat_number_patterns')->count(), 'seeded by migration 6');
        foreach (['seats', 'systems'] as $key) {
            try {
                $this->migration($key)->down();
                $this->fail("{$key}::down() must refuse");
            } catch (RuntimeException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertTrue(Schema::hasTable('seat_number_patterns'));
        $this->assertTrue(Schema::hasTable('academic_year_grade_systems'));
    }

    public function test_down_drops_empty_tables_only(): void
    {
        DB::table('seat_number_patterns')->delete();
        DB::table('academic_year_grade_systems')->delete();
        $this->migration('seats')->down();
        $this->assertFalse(Schema::hasTable('seat_numbers'));
        $this->assertFalse(Schema::hasTable('seat_number_patterns'));
        $this->assertFalse(Schema::hasTable('confidential_numbers'));
        $this->migration('systems')->down();
        $this->assertFalse(Schema::hasTable('academic_year_grade_systems'));
    }

    public function test_the_eleven_permissions_exist_and_super_admin_holds_them_all(): void
    {
        $super = Role::where('name', 'super_admin')->firstOrFail();
        foreach (self::PERMISSIONS as $code) {
            $permission = Permission::where('code', $code)->first();
            $this->assertNotNull($permission, $code);
            $this->assertSame('marks', $permission->module, $code);
            $this->assertTrue($super->permissions()->where('code', $code)->exists(), "super_admin lacks {$code}");
        }
        $this->assertSame(11, Permission::where('code', 'like', 'marks.%')->count());
    }

    public function test_default_role_matrix_follows_integration_3_2(): void
    {
        $matrix = [
            'branch_manager' => ['marks.view', 'marks.enter', 'marks.approve_branch', 'marks.unlock_request', 'marks.seats_branch', 'marks.audit_view'], // audit_view: M-10 (migration 2026_12_01_000007)
            'branch_exams_officer' => ['marks.view', 'marks.enter', 'marks.approve_branch', 'marks.unlock_request', 'marks.seats_branch'],
            'hq_studies_exams_office_director' => ['marks.approve_central', 'marks.unlock_decide', 'marks.seats_branch', 'marks.seats_central',
                'marks.confidential_manage', 'marks.audit_view', 'marks.view', 'marks.approve_branch', 'marks.enter_diploma'],
            'hq_exams_director' => ['marks.approve_central', 'marks.enter_diploma', 'marks.view'],
            'hq_it_office' => [],
            'hq_student_affairs' => [],
        ];
        foreach ($matrix as $roleName => $expected) {
            $actual = Role::where('name', $roleName)->firstOrFail()->permissions()->where('code', 'like', 'marks.%')->pluck('code')->sort()->values()->all();
            $this->assertSame(collect($expected)->sort()->values()->all(), $actual, $roleName);
        }
    }

    public function test_a_missing_director_role_fails_the_migration_before_writing_anything(): void
    {
        DB::table('role_permissions')->whereIn('permission_id', Permission::where('code', 'like', 'marks.%')->pluck('id'))->delete();
        Permission::where('code', 'like', 'marks.%')->delete();
        DB::table('roles')->where('name', 'hq_studies_exams_office_director')->update(['name' => 'hq_director_renamed_for_test']);

        try {
            $this->migration('permissions')->up();
            $this->fail('gate G3: the migration must fail without the director role');
        } catch (ModelNotFoundException $e) {
            $this->assertStringContainsString('hq_studies_exams_office_director', $e->getMessage());
        }
        $this->assertSame(0, Permission::where('code', 'like', 'marks.%')->count(), 'nothing is written before the gate passes');
    }

    public function test_optional_roles_that_are_missing_are_skipped_with_a_log_line(): void
    {
        DB::table('role_permissions')->whereIn('permission_id', Permission::where('code', 'like', 'marks.%')->pluck('id'))->delete();
        DB::table('roles')->where('name', 'hq_exams_director')->update(['name' => 'hq_exams_director_renamed_for_test']);
        Log::spy();

        $this->migration('permissions')->up();

        Log::shouldHaveReceived('info')->withArgs(fn ($message) => str_contains((string) $message, 'hq_exams_director'))->once();
        $this->assertSame(11, Role::where('name', 'super_admin')->firstOrFail()->permissions()->where('code', 'like', 'marks.%')->count());
        $this->assertSame(5, Role::where('name', 'branch_manager')->firstOrFail()->permissions()->where('code', 'like', 'marks.%')->count());
    }

    public function test_the_year_system_backfill_marks_years_with_legacy_batches_as_legacy_and_is_idempotent(): void
    {
        $year = (int) DB::table('academic_years')->where('code', '2019-2020')->value('id');
        DB::table('academic_year_grade_systems')->delete();
        DB::table('grade_batches')->insert([
            'batch_code' => 'LEG-004-TEST', 'branch_id' => $this->branchA->id, 'academic_year_id' => $year,
            'study_year_id' => DB::table('study_years')->value('id'), 'department_id' => DB::table('departments')->value('id'),
            'semester' => 1, 'exam_type' => 'REGULAR', 'status' => 'DRAFT', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $legacyBefore = DbSnapshot::capture(['grade_batches', 'student_grades', 'grade_logs']);

        $this->migration('systems')->up();
        $first = DB::table('academic_year_grade_systems')->orderBy('academic_year_id')->get(['academic_year_id', 'system'])->map(fn ($r) => (array) $r)->all();
        $this->migration('systems')->up();
        $second = DB::table('academic_year_grade_systems')->orderBy('academic_year_id')->get(['academic_year_id', 'system'])->map(fn ($r) => (array) $r)->all();

        $this->assertSame($first, $second);
        $this->assertSame(DB::table('academic_years')->count(), count($first));
        $this->assertSame('LEGACY', DB::table('academic_year_grade_systems')->where('academic_year_id', $year)->value('system'));
        $this->assertSame(1, DB::table('academic_year_grade_systems')->where('system', 'LEGACY')->count());
        $this->assertSame($legacyBefore, DbSnapshot::capture(['grade_batches', 'student_grades', 'grade_logs']), 'SC-007: legacy tables untouched');
    }

    public function test_default_seat_patterns_exist_once_per_year_and_scope_and_a_rerun_adds_none(): void
    {
        $this->migration('patterns')->up();
        $years = DB::table('academic_years')->count();
        $this->assertSame($years * 2, DB::table('seat_number_patterns')->count());
        $this->assertSame(0, DB::table('seat_number_patterns')->whereNotNull('locked_at')->count());
        $this->migration('patterns')->up();
        $this->assertSame($years * 2, DB::table('seat_number_patterns')->count());
        $this->assertSame(['BRANCH', 'CENTRAL'], DB::table('seat_number_patterns')->distinct()->orderBy('scope')->pluck('scope')->all());
    }

    public function test_the_migrations_never_write_to_the_legacy_grade_tables(): void
    {
        foreach (self::FILES as $name) {
            $code = file_get_contents(database_path("migrations/{$name}.php"));
            foreach (['grade_batches', 'student_grades', 'grade_logs'] as $legacy) {
                $this->assertDoesNotMatchRegularExpression(
                    "/table\\('{$legacy}'\\)\\s*(->\\w+\\([^;]*?\\))*?\\s*->(insert|update|delete|truncate|upsert)/is",
                    $code,
                    "{$name} must only read {$legacy}",
                );
                $this->assertDoesNotMatchRegularExpression("/Schema::(table|drop\\w*|rename)\\(\\s*'{$legacy}'/", $code, "{$name} must not alter {$legacy}");
            }
        }
    }

    public function test_the_branch_manager_audit_grant_migration_is_idempotent_and_additive(): void
    {
        $roleId = DB::table('roles')->where('name', 'branch_manager')->value('id');
        $permId = DB::table('permissions')->where('code', 'marks.audit_view')->value('id');
        $total = DB::table('role_permissions')->count();
        $grant = fn () => DB::table('role_permissions')->where('role_id', $roleId)->where('permission_id', $permId)->count();
        $this->assertSame(1, $grant());

        DB::table('role_permissions')->where('role_id', $roleId)->where('permission_id', $permId)->delete();
        $migration = require database_path('migrations/2026_12_01_000007_grant_marks_audit_view_to_branch_manager.php');
        $migration->up();
        $migration->up();
        $this->assertSame(1, $grant());
        $this->assertSame($total, DB::table('role_permissions')->count(), 'only the missing grant was re-inserted');
    }
}
