<?php

namespace Tests\Feature\Academic;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** T065 / data-model 2.4-2.6, 2.9: structure, restrict foreign keys, unique keys, idempotency. */
class RuleSetMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const COLUMNS = [
        'rule_sets' => ['academic_year_id', 'notes'],
        'rule_set_versions' => [
            'rule_set_id', 'version_no', 'status', 'policy', 'policy_schema_version', 'snapshot', 'content_hash', 'row_version',
            'copied_from_version_id', 'change_reason', 'created_by', 'published_by', 'frozen_by', 'published_at', 'frozen_at',
            'superseded_at', 'first_used_at', 'freeze_ref', 'notes',
        ],
        'subject_rules' => [
            'rule_set_version_id', 'study_year_id', 'subject_id', 'enrollment_type', 'max_mark', 'min_mark', 'max_coursework', 'max_exam',
            'exam_min_mode', 'exam_min_percent_bp', 'exam_min_rounding', 'exam_min_value', 'require_total_min', 'require_exam_min',
            'raise_points', 'raise_scope', 'raise_in_second_round', 'second_round_max_exam', 'second_round_min_mark', 'second_round_exam_min', 'is_exemptible', 'term_scheme',
            'combine_method', 'terms', 'row_version', 'notes',
        ],
        'rule_simulation_cases' => ['name', 'study_year_id', 'enrollment_type', 'round', 'marks', 'flags', 'expected', 'is_golden', 'created_by'],
    ];

    private function migration(): object
    {
        return require database_path('migrations/2026_11_20_000007_create_rule_set_tables.php');
    }

    private function uniqueColumns(string $table): array
    {
        return collect(Schema::getIndexes($table))->filter(fn ($i) => $i['unique'])->map(fn ($i) => $i['columns'])->values()->all();
    }

    private function restrictedFks(string $table): array
    {
        $out = [];
        foreach (Schema::getForeignKeys($table) as $fk) {
            $out[$fk['columns'][0]] = strtolower($fk['on_delete']);
        }

        return $out;
    }

    public function test_tables_and_columns_exist(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            $this->assertTrue(Schema::hasTable($table), $table);
            foreach ($columns as $column) {
                $this->assertTrue(Schema::hasColumn($table, $column), "{$table}.{$column}");
            }
        }
    }

    public function test_unique_keys(): void
    {
        $this->assertContains(['academic_year_id'], $this->uniqueColumns('rule_sets'));
        $this->assertContains(['rule_set_id', 'version_no'], $this->uniqueColumns('rule_set_versions'));
        $this->assertContains(['rule_set_version_id', 'study_year_id', 'subject_id', 'enrollment_type'], $this->uniqueColumns('subject_rules'));
        $this->assertContains(['name'], $this->uniqueColumns('rule_simulation_cases'));
    }

    public function test_foreign_keys_restrict_deletion(): void
    {
        $expected = [
            'rule_sets' => ['academic_year_id'],
            'rule_set_versions' => ['rule_set_id'],
            'subject_rules' => ['rule_set_version_id', 'study_year_id', 'subject_id'],
            'rule_simulation_cases' => ['study_year_id'],
        ];
        foreach ($expected as $table => $columns) {
            $fks = $this->restrictedFks($table);
            foreach ($columns as $column) {
                $this->assertArrayHasKey($column, $fks, "{$table}.{$column} has a foreign key");
                $this->assertContains($fks[$column], ['restrict', 'no action'], "{$table}.{$column} must not cascade or null out");
            }
        }
    }

    public function test_a_second_rule_set_for_the_same_year_and_duplicate_version_numbers_are_rejected(): void
    {
        $yearId = (int) DB::table('academic_years')->value('id');
        $setId = DB::table('rule_sets')->insertGetId(['academic_year_id' => $yearId, 'created_at' => now(), 'updated_at' => now()]);
        $version = fn (int $no) => DB::table('rule_set_versions')->insert([
            'rule_set_id' => $setId, 'version_no' => $no, 'status' => 'DRAFT', 'policy' => '{}', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $version(1);

        try {
            $version(1);
            $this->fail('duplicate (rule_set_id, version_no) accepted');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
        try {
            DB::table('rule_sets')->insert(['academic_year_id' => $yearId, 'created_at' => now(), 'updated_at' => now()]);
            $this->fail('second rule set for a year accepted');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }

    public function test_a_year_with_a_rule_set_cannot_be_deleted_at_the_database_level(): void
    {
        $yearId = (int) DB::table('academic_years')->value('id');
        DB::table('rule_sets')->insert(['academic_year_id' => $yearId, 'created_at' => now(), 'updated_at' => now()]);

        $this->expectException(QueryException::class);
        DB::table('academic_years')->where('id', $yearId)->delete();
    }

    public function test_the_migration_is_idempotent_and_its_rollback_keeps_the_data(): void
    {
        $yearId = (int) DB::table('academic_years')->value('id');
        DB::table('rule_sets')->insert(['academic_year_id' => $yearId, 'created_at' => now(), 'updated_at' => now()]);

        $this->migration()->up();
        $this->migration()->up();
        $this->migration()->down();

        $this->assertTrue(Schema::hasTable('rule_sets'));
        $this->assertSame(1, DB::table('rule_sets')->count());
    }
}
