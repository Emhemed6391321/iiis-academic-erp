<?php

namespace Tests\Feature\Documents;

use App\Models\Role;
use App\Support\Documents\DocumentSettings;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\DbSnapshot;

/** T007: additive, guarded, restrictive, reversible only while empty; gate G3; super_admin holds the 8 permissions. */
class MigrationsTest extends DocumentsTestCase
{
    private const FILES = [
        'types' => '2026_12_20_000001_create_document_types_and_templates_tables',
        'issued' => '2026_12_20_000002_create_issued_documents_tables',
        'slots' => '2026_12_20_000003_add_signatory_override_and_document_slots',
        'permissions' => '2026_12_20_000004_add_documents_permissions',
        'seed' => '2026_12_20_000005_seed_document_types_templates_settings',
    ];

    private const NEW_TABLES = ['document_types', 'document_templates', 'issued_documents', 'issued_document_snapshots', 'issued_document_events'];

    private const PERMISSIONS = [
        'documents.issue_branch', 'documents.issue_central', 'documents.reprint', 'documents.reissue',
        'documents.revoke', 'documents.approve_central', 'documents.templates.manage', 'documents.archive.view',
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

    public function test_every_migration_exists_and_the_tables_are_created(): void
    {
        foreach (self::FILES as $name) {
            $this->assertFileExists(database_path("migrations/{$name}.php"));
        }
        foreach (self::NEW_TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
        $this->assertTrue(Schema::hasColumn('official_document_signatories', 'custom_name_override'));
    }

    public function test_running_every_migration_twice_changes_nothing(): void
    {
        $tables = array_merge(self::NEW_TABLES, [
            'students', 'student_enrollments', 'marks', 'enrollment_results', 'document_verifications',
            'official_document_signatories', 'permissions', 'roles', 'role_permissions', 'administrative_settings',
        ]);
        $this->runAll();
        $before = DbSnapshot::capture($tables);
        $this->runAll();

        $this->assertSame([], DbSnapshot::changed($before, DbSnapshot::capture($tables)));
    }

    public function test_only_the_signatory_override_column_is_added_to_an_existing_table(): void
    {
        $columns = array_column(Schema::getColumns('official_document_signatories'), 'name');
        $this->assertContains('custom_name_override', $columns);
        foreach (['id', 'document_code', 'slot_key', 'slot_label', 'job_position_id', 'user_id', 'custom_title_override', 'is_active', 'show_name', 'show_title'] as $original) {
            $this->assertContains($original, $columns);
        }
        $this->assertNotContains('serial_label', array_column(Schema::getColumns('document_verifications'), 'name'));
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
        $this->assertGreaterThan(12, $total);
    }

    public function test_the_unique_indexes_and_string_statuses_exist(): void
    {
        $expected = [
            'document_types' => [['code'], ['serial_prefix']],
            'document_templates' => [['document_type_id', 'academic_year_id', 'version']],
            'issued_documents' => [['document_uuid'], ['serial_label'], ['document_type_id', 'serial_year', 'serial_no']],
            'issued_document_snapshots' => [['issued_document_id']],
        ];
        foreach ($expected as $table => $uniques) {
            $actual = collect(Schema::getIndexes($table))->filter(fn ($i) => $i['unique'])->map(fn ($i) => $i['columns'])->all();
            foreach ($uniques as $columns) {
                $this->assertContains($columns, $actual, "{$table} unique (" . implode(',', $columns) . ')');
            }
        }
        $columns = collect(Schema::getColumns('issued_documents'))->keyBy('name');
        $this->assertStringContainsString('varchar', strtolower($columns['status']['type']));
        $this->assertTrue($columns['hash_signature']['nullable'], 'the HMAC is only known after the ISSUING step');
        $this->assertTrue(Schema::hasColumns('issued_documents', ['supersedes_id', 'source_changed_at', 'print_count', 'approved_central_by', 'revoked_by', 'result_label']));
    }

    public function test_the_snapshots_and_events_are_protected_at_the_database_layer(): void
    {
        $guard = app(\App\Services\Safety\AppendOnlyGuard::class);
        $this->assertTrue($guard->isInstalled('issued_document_snapshots'));
        $this->assertTrue($guard->isInstalled('issued_document_events'));
    }

    public function test_the_fourteen_types_and_one_published_template_each_are_seeded(): void
    {
        $this->assertSame(16, DB::table('document_types')->count()); // 2.22.0 added TRANSFER_TRANSCRIPT, 2.24.0 P2_REPORT_CARD, 2.31.0 GRADE3_FAIL_FORM
        $this->assertSame(0, DB::table('document_types')->where('is_active', 1)->whereNotExists(function ($q) {
            $q->select(DB::raw(1))->from('document_templates')->whereColumn('document_templates.document_type_id', 'document_types.id')
                ->where('status', 'PUBLISHED')->whereNull('academic_year_id');
        })->count());
        $this->assertSame('DPS', $this->docType('DIPLOMA_PASS_STATEMENT')->serial_prefix);
        $this->assertSame('CENTRAL', $this->docType('DIPLOMA_PASS_FORM')->scope);
        $this->assertSame('BRANCH', $this->docType('TRANSFER_PASS_FORM')->scope);
        $this->assertTrue((bool) $this->docType('TRANSFER_GENERAL_TRANSCRIPT')->requires_central_approval);
        $this->assertFalse((bool) $this->docType('TRANSFER_PASS_FORM')->requires_central_approval);
    }

    public function test_every_seeded_template_config_is_valid_against_the_contract(): void
    {
        foreach (DB::table('document_templates')->get() as $row) {
            \App\Models\DocumentTemplate::assertValidConfig(json_decode($row->config, true));
            $this->assertNotEmpty(json_decode($row->config, true)['signature_slots']);
        }
        $this->expectException(\InvalidArgumentException::class);
        \App\Models\DocumentTemplate::assertValidConfig(['header' => [], 'title' => 'x', 'signature_slots' => [['slot_key' => 'a']], 'extra' => 1]);
    }

    public function test_settings_default_to_the_html_renderer(): void
    {
        $this->assertSame('html', DocumentSettings::renderer());
        $this->assertSame('html', DB::table('administrative_settings')->where('key', 'documents.renderer')->value('value'));
        $this->assertSame('false', DB::table('administrative_settings')->where('key', 'documents.use_new_issuance')->value('value'));
    }

    public function test_new_signature_slots_are_seeded_and_existing_ones_untouched(): void
    {
        foreach (['transfer_general_transcript', 'transfer_pass_form', 'student_id_letter', 'seat_numbers_list', 'mark_sheet',
            'diploma_general_transcript', 'diploma_pass_statement', 'diploma_pass_form', 'grade3_pass_statement', 'grade3_transcript'] as $code) {
            $this->assertGreaterThanOrEqual(2, DB::table('official_document_signatories')->where('document_code', $code)->count(), $code);
        }
        DB::table('official_document_signatories')->where('document_code', 'diploma_pass_statement')->where('slot_key', 'approved_by')->update(['custom_title_override' => 'تعديل المخدم']);
        $this->migration('slots')->up();
        $this->assertSame('تعديل المخدم', DB::table('official_document_signatories')->where('document_code', 'diploma_pass_statement')->where('slot_key', 'approved_by')->value('custom_title_override'));
    }

    public function test_super_admin_holds_all_eight_permissions_and_the_matrix_follows_integration_3_2(): void
    {
        $holds = fn (string $role) => DB::table('role_permissions')
            ->join('roles', 'roles.id', '=', 'role_permissions.role_id')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('roles.name', $role)->where('permissions.code', 'like', 'documents.%')->pluck('permissions.code')->sort()->values()->all();

        $all = self::PERMISSIONS;
        sort($all);
        $this->assertSame($all, $holds('super_admin'));
        // 2.18.3 (2027_02_20_000001) added the archive to both branch roles
        $this->assertSame(['documents.archive.view', 'documents.issue_branch', 'documents.reprint'], $holds('branch_manager'));
        $this->assertSame(['documents.archive.view', 'documents.issue_branch', 'documents.reprint'], $holds('branch_exams_officer'));
        $this->assertSame(['documents.archive.view', 'documents.issue_branch', 'documents.issue_central', 'documents.reissue', 'documents.reprint'], $holds('hq_documents_unit_head'));
        $this->assertSame(['documents.approve_central', 'documents.archive.view', 'documents.issue_central', 'documents.reprint', 'documents.revoke', 'documents.templates.manage'], $holds('hq_studies_exams_office_director'));
        $this->assertSame([], $holds('hq_it_office'));
    }

    public function test_a_missing_director_role_fails_the_permissions_migration_and_writes_nothing(): void
    {
        Role::where('name', 'hq_studies_exams_office_director')->update(['name' => 'tmp_gone']);
        DB::table('role_permissions')->whereIn('permission_id', DB::table('permissions')->where('code', 'like', 'documents.%')->pluck('id'))->delete();
        DB::table('permissions')->where('code', 'like', 'documents.%')->delete();

        try {
            $this->migration('permissions')->up();
            $this->fail('gate G3 must fail without the director role');
        } catch (ModelNotFoundException) {
            $this->assertSame(0, DB::table('permissions')->where('code', 'like', 'documents.%')->count());
        }
    }

    public function test_a_missing_documents_head_role_is_skipped_with_a_log_line(): void
    {
        Role::where('name', 'hq_documents_unit_head')->update(['name' => 'tmp_gone2']);
        Log::spy();
        $this->migration('permissions')->up();
        Log::shouldHaveReceived('info')->withArgs(fn ($m) => str_contains((string) $m, 'hq_documents_unit_head'))->atLeast()->once();
    }

    public function test_down_refuses_while_rows_exist(): void
    {
        $this->assertGreaterThan(0, DB::table('document_types')->count());
        $this->expectException(RuntimeException::class);
        $this->migration('types')->down();
    }

    public function test_down_of_the_archive_tables_refuses_with_an_issued_document(): void
    {
        $user = $this->superAdmin();
        $student = $this->enrollStudent($this->branchA);
        app(\App\Services\Documents\DocumentSerialAssigner::class)->allocate(
            $this->docType('CONDUCT_CERTIFICATE'), 2026, $this->rowAttributes($student, $user),
        );
        $this->expectException(RuntimeException::class);
        $this->migration('issued')->down();
    }
}
