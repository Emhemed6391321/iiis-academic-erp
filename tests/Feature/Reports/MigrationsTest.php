<?php

namespace Tests\Feature\Reports;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\AcademicTestCase;

/** T004: 008 migrations are additive, idempotent, carry the 12 permissions with the INTEGRATION 3.2 role matrix, and refuse to roll back with data. */
class MigrationsTest extends AcademicTestCase
{
    public const CODES = [
        'reports.stats.comparison', 'reports.stats.gender', 'reports.stats.subjects', 'reports.stats.grades', 'reports.stats.top_students',
        'reports.stats.lists', 'reports.stats.admin', 'reports.stats.periodic', 'reports.stats.periodic.submit',
        'reports.export', 'reports.view_preliminary', 'reports.settings.manage',
    ];

    private const FILES = [
        '2027_01_15_000001_create_aggregate_tables', '2027_01_15_000002_create_report_support_tables',
        '2027_01_15_000003_add_report_source_indexes', '2027_01_15_000004_add_reports_permissions',
    ];

    private function held(string $role): array
    {
        $codes = Role::where('name', $role)->firstOrFail()->permissions()->whereIn('code', self::CODES)->pluck('code')->all();
        sort($codes);

        return $codes;
    }

    private function sorted(array $codes): array
    {
        sort($codes);

        return $codes;
    }

    public function test_tables_and_unique_keys_exist(): void
    {
        foreach (['aggregate_slices', 'result_aggregates', 'subject_result_aggregates', 'report_settings', 'report_runs', 'periodic_branch_reports'] as $t) {
            $this->assertTrue(Schema::hasTable($t), $t);
        }
        $this->assertTrue(Schema::hasIndex('aggregate_slices', 'uk_aggregate_slice'));
        $this->assertTrue(Schema::hasIndex('result_aggregates', 'uk_result_aggregate'));
        $this->assertTrue(Schema::hasIndex('subject_result_aggregates', 'uk_subject_result_aggregate'));
        $this->assertTrue(Schema::hasIndex('report_settings', 'uk_report_setting'));
        $this->assertTrue(Schema::hasIndex('periodic_branch_reports', 'uk_periodic_report'));
    }

    public function test_source_indexes_exist_on_the_005_tables(): void
    {
        $this->assertTrue(Schema::hasIndex('enrollment_results', 'idx_rep_enrollment_results_slice'));
        $this->assertTrue(Schema::hasIndex('subject_results', 'idx_rep_subject_results_subject'));
    }

    public function test_every_migration_is_idempotent_and_the_second_run_changes_nothing(): void
    {
        $before = $this->snapshot();
        foreach (self::FILES as $file) {
            (require database_path("migrations/{$file}.php"))->up();
        }
        $this->assertSame($before, $this->snapshot());
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        $out = [];
        foreach (['aggregate_slices', 'result_aggregates', 'report_settings', 'permissions', 'role_permissions', 'enrollment_results'] as $t) {
            $out[$t] = DB::table($t)->count();
        }
        $out['indexes'] = collect(DB::select("select name from sqlite_master where type = 'index' order by name"))->pluck('name')->all();

        return $out;
    }

    public function test_default_settings_are_seeded_once(): void
    {
        $this->assertSame(
            ['export_row_cap', 'outlier_threshold', 'periodic_due_days'],
            DB::table('report_settings')->whereNull('academic_year_id')->orderBy('key')->pluck('key')->all(),
        );
        $this->assertSame(30, json_decode((string) DB::table('report_settings')->where('key', 'outlier_threshold')->value('value')));
    }

    public function test_twelve_permissions_exist_with_a_display_name(): void
    {
        $this->assertCount(12, array_unique(self::CODES));
        foreach (self::CODES as $code) {
            $this->assertNotSame('', trim((string) Permission::where('code', $code)->value('display_name')), $code);
        }
    }

    public function test_super_admin_and_central_roles_hold_the_catalog(): void
    {
        $this->assertSame($this->sorted(self::CODES), $this->held('super_admin'));
        $all = array_values(array_diff(self::CODES, ['reports.stats.periodic.submit']));
        $this->assertSame($this->sorted($all), $this->held('hq_studies_exams_office_director'));
        $this->assertSame($this->sorted($all), $this->held('hq_exams_director'));
        $this->assertSame($this->sorted(['reports.stats.lists', 'reports.export']), $this->held('hq_documents_unit_head'));
    }

    public function test_branch_roles_never_get_comparison_preliminary_or_settings(): void
    {
        foreach (['branch_manager', 'branch_exams_officer'] as $role) {
            $held = $this->held($role);
            foreach (['reports.stats.comparison', 'reports.view_preliminary', 'reports.settings.manage'] as $forbidden) {
                $this->assertNotContains($forbidden, $held, "{$role} must not hold {$forbidden}");
            }
            $this->assertContains('reports.stats.periodic.submit', $held);
            $this->assertContains('reports.stats.lists', $held);
        }
    }

    public function test_it_and_student_affairs_hold_none(): void
    {
        foreach (['hq_it_office', 'hq_student_affairs'] as $role) {
            $this->assertSame([], $this->held($role), $role);
        }
    }

    public function test_down_refuses_while_data_exists(): void
    {
        DB::table('report_settings')->count() > 0 or $this->fail('settings seeded');
        $this->expectException(RuntimeException::class);
        (require database_path('migrations/2027_01_15_000002_create_report_support_tables.php'))->down();
    }
}
