<?php

namespace Tests\Feature\Registration;

use App\Models\AdministrativeRequest;
use App\Models\Student;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** T005 - the seven 2026_11_12_* migrations (Constitution I: additive, guarded, idempotent, existing rows untouched). */
class RegistrationMigrationsTest extends RegistrationTestCase
{
    private const FILES = [
        '2026_11_12_000001_create_registration_drafts_tables',
        '2026_11_12_000002_extend_administrative_requests_and_decisions',
        '2026_11_12_000003_add_registration_permissions_and_roles',
        '2026_11_12_000004_add_computer_exemption_and_study_origin_to_students',
        '2026_11_12_000005_create_deadline_alerts_table',
        '2026_11_12_000006_seed_registration_settings',
        '2026_11_12_000007_backfill_pending_registration_requests',
    ];

    private const NEW_PERMISSIONS = [
        'students.approve_branch',
        'admin_requests.view_central',
        'admin_requests.decide.age_exception',
        'admin_requests.decide.grade_level',
        'admin_requests.decide.late_registration',
        'admin_requests.decide.non_libyan',
        'admin_requests.decide.core_data_change',
        'admin_requests.decide.enrollment_type_change',
        'admin_requests.decide.enrollment_status_change',
        'admin_requests.decide.transfer',
        'admin_requests.decide.exceptional_year',
    ];

    private function run_(string $name): void
    {
        (require database_path("migrations/{$name}.php"))->up();
    }

    private function runAll(): void
    {
        foreach (self::FILES as $f) {
            $this->run_($f);
        }
    }

    private function snapshot(string $table): array
    {
        return DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    public function test_migrations_are_idempotent_and_create_the_documented_objects(): void
    {
        $this->runAll();
        $this->runAll(); // second run must not fail nor duplicate anything

        foreach (['registration_drafts', 'registration_draft_files', 'administrative_request_files', 'deadline_alerts'] as $t) {
            $this->assertTrue(Schema::hasTable($t), $t);
        }
        foreach (['request_no', 'student_id', 'reasons', 'payload', 'source_type', 'source_id', 'workflow_managed', 'notified_at'] as $c) {
            $this->assertTrue(Schema::hasColumn('administrative_requests', $c), "administrative_requests.$c");
        }
        foreach (['decision_type', 'student_id', 'branch_id', 'supersedes_decision_id', 'reasons'] as $c) {
            $this->assertTrue(Schema::hasColumn('administrative_decisions', $c), "administrative_decisions.$c");
        }
        foreach (['computer_exempt', 'computer_exempt_at', 'studied_abroad'] as $c) {
            $this->assertTrue(Schema::hasColumn('students', $c), "students.$c");
        }
        $this->assertTrue(Schema::hasIndex('administrative_requests', 'uq_adminreq_no'));
        $this->assertTrue(Schema::hasIndex('deadline_alerts', 'uq_deadline_alert'));

        $triggers = DB::table('sqlite_master')->where('type', 'trigger')->pluck('name')->all();
        $this->assertContains('trg_decision_no_update', $triggers);
        $this->assertContains('trg_decision_no_delete', $triggers);
        $this->assertSame(1, count(array_keys($triggers, 'trg_decision_no_update')));
    }

    public function test_super_admin_holds_every_new_permission_and_no_retired_codes_exist(): void
    {
        $this->runAll();

        $sa = DB::table('roles')->where('name', 'super_admin')->value('id');
        foreach (self::NEW_PERMISSIONS as $code) {
            $pid = DB::table('permissions')->where('code', $code)->value('id');
            $this->assertNotNull($pid, "$code missing");
            $this->assertTrue(DB::table('role_permissions')->where('role_id', $sa)->where('permission_id', $pid)->exists(), "super_admin lacks $code");
        }
        $this->assertSame(11, DB::table('permissions')->whereIn('code', self::NEW_PERMISSIONS)->count());
        $this->assertSame(0, DB::table('permissions')->where('code', 'like', 'admin_requests.decide.grade_unlock%')->count());
        $this->assertSame(0, DB::table('permissions')->where('code', 'like', 'admin_requests.decide.results_approval%')->count());
        $this->assertSame(
            DB::table('permissions')->count(),
            DB::table('role_permissions')->where('role_id', $sa)->count(),
            'super_admin must hold every permission'
        );
    }

    public function test_role_and_job_position_are_created_and_existing_role_names_never_change(): void
    {
        $namesBefore = DB::table('roles')->where('name', '!=', 'hq_studies_exams_office_director')->orderBy('id')->pluck('name', 'id')->all();
        // simulate the live state: the new role does not exist yet
        $old = DB::table('roles')->where('name', 'hq_studies_exams_office_director')->value('id');
        if ($old) {
            DB::table('job_positions')->where('role_id', $old)->delete();
            DB::table('role_permissions')->where('role_id', $old)->delete();
            DB::table('users')->where('role_id', $old)->update(['role_id' => null]);
            DB::table('roles')->where('id', $old)->delete();
        }

        $this->run_('2026_11_12_000003_add_registration_permissions_and_roles');
        $this->run_('2026_11_12_000003_add_registration_permissions_and_roles');

        $role = DB::table('roles')->where('name', 'hq_studies_exams_office_director')->first();
        $this->assertNotNull($role);
        $this->assertSame('مدير مكتب الدراسة والامتحانات', $role->display_name);
        $this->assertSame('GLOBAL_SCOPE', $role->scope_type);
        $this->assertSame(1, DB::table('roles')->where('name', 'hq_studies_exams_office_director')->count());

        $jp = DB::table('job_positions')->where('role_id', $role->id)->get();
        $this->assertCount(1, $jp);
        $this->assertSame('ROLE_HQ_STUDIES_EXAMS_OFFICE_DIRECTOR', $jp[0]->code);

        $namesAfter = DB::table('roles')->where('name', '!=', 'hq_studies_exams_office_director')->orderBy('id')->pluck('name', 'id')->all();
        $this->assertSame($namesBefore, $namesAfter, 'no existing role name may change');
    }

    public function test_permission_matrix_grants(): void
    {
        $this->runAll();
        $codesOf = fn (string $role) => DB::table('role_permissions')
            ->join('roles', 'roles.id', '=', 'role_permissions.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('roles.name', $role)->pluck('permissions.code')->all();

        // approve_branch -> every role holding students.create at migration time
        $creators = DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('permissions.code', 'students.create')->pluck('role_id')->all();
        $this->assertNotEmpty($creators);
        $approveId = DB::table('permissions')->where('code', 'students.approve_branch')->value('id');
        foreach ($creators as $rid) {
            $this->assertTrue(DB::table('role_permissions')->where('role_id', $rid)->where('permission_id', $approveId)->exists());
        }

        // GLOBAL roles holding students.approve_hq + the new role get view_central and the 8 deciders; age_exception is SA-only
        $dir = $codesOf('hq_studies_exams_office_director');
        $this->assertContains('admin_requests.view_central', $dir);
        $this->assertContains('admin_requests.decide.transfer', $dir);
        $this->assertNotContains('admin_requests.decide.age_exception', $dir);
        $affairs = $codesOf('hq_student_affairs'); // holds students.approve_hq in the seeded matrix
        $this->assertContains('admin_requests.view_central', $affairs);
        $this->assertContains('admin_requests.decide.non_libyan', $affairs);
        $this->assertNotContains('admin_requests.decide.age_exception', $affairs);
        $this->assertNotContains('admin_requests.view_central', $codesOf('branch_manager'));
        $this->assertNotContains('admin_requests.decide.grade_level', $codesOf('branch_manager'));
        $this->assertContains('students.approve_branch', $codesOf('branch_manager'));
        $this->assertContains('students.approve_branch', $codesOf('branch_registrar'));
        $this->assertNotContains('students.approve_branch', $codesOf('hq_student_affairs'));
        $ageHolders = DB::table('role_permissions')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->join('roles', 'roles.id', '=', 'role_permissions.role_id')
            ->where('permissions.code', 'admin_requests.decide.age_exception')->pluck('roles.name')->all();
        $this->assertSame(['super_admin'], $ageHolders);
    }

    public function test_seeded_settings_exist_and_are_not_overwritten_on_reseed(): void
    {
        $this->runAll();
        $keys = ['registration.requirements', 'registration.core_fields', 'registration.deadline_alert_days',
            'registration.deadline_alerts_enabled', 'registration.legacy_request_number_enabled', 'registration.enforce_branch_approval_permission'];
        foreach ($keys as $k) {
            $this->assertTrue(DB::table('administrative_settings')->where('key', $k)->exists(), $k);
        }
        $this->assertSame('0', (string) DB::table('administrative_settings')->where('key', 'registration.enforce_branch_approval_permission')->value('value'));
        $this->assertSame('1', (string) DB::table('administrative_settings')->where('key', 'registration.legacy_request_number_enabled')->value('value'));
        $this->assertSame([7, 3, 1], json_decode(DB::table('administrative_settings')->where('key', 'registration.deadline_alert_days')->value('value'), true));
        $req = json_decode(DB::table('administrative_settings')->where('key', 'registration.requirements')->value('value'), true);
        $this->assertSame(1, $req['version']);
        $phone = collect($req['fields'])->firstWhere('key', 'phone');
        $this->assertTrue($phone['required'], 'C-4: phones stay mandatory');
        $basic = collect($req['documents'])->firstWhere('type', 'BASIC_EDUCATION_CERT');
        $this->assertTrue($basic['required'], 'C-5: basic education certificate required');

        DB::table('administrative_settings')->where('key', 'registration.deadline_alert_days')->update(['value' => '[5]']);
        DB::table('administrative_settings')->where('key', 'registration.enforce_branch_approval_permission')->update(['value' => '1']);
        $this->run_('2026_11_12_000006_seed_registration_settings');
        $this->assertSame('[5]', DB::table('administrative_settings')->where('key', 'registration.deadline_alert_days')->value('value'));
        $this->assertSame('1', (string) DB::table('administrative_settings')->where('key', 'registration.enforce_branch_approval_permission')->value('value'));
        $this->assertSame(6, DB::table('administrative_settings')->where('key', 'like', 'registration.%')->count());
    }

    public function test_backfill_creates_one_request_per_pending_student_and_is_idempotent(): void
    {
        $libyan = $this->makeStudentIn($this->branchA, '300000000001', 'PENDING_HQ');
        $foreign = $this->makeStudentIn($this->branchB, '300000000002', 'PENDING_HQ');
        Student::withoutGlobalScopes()->whereKey($foreign->id)->update(['nationality_category' => 'OTHER']);
        $enrolled = $this->makeStudentIn($this->branchA, '300000000003');
        $withRequest = $this->makeStudentIn($this->branchA, '300000000004', 'PENDING_HQ');
        AdministrativeRequest::forceCreate([
            'request_type' => 'NON_LIBYAN_REGISTRATION', 'status' => 'PENDING_HQ', 'branch_id' => $this->branchA->id,
            'subject_name' => 'x', 'justification' => 'x', 'student_id' => $withRequest->id,
        ]);
        $before = AdministrativeRequest::withoutGlobalScopes()->count();

        $this->run_('2026_11_12_000007_backfill_pending_registration_requests');
        $this->run_('2026_11_12_000007_backfill_pending_registration_requests');

        $this->assertSame($before + 2, AdministrativeRequest::withoutGlobalScopes()->count());
        $r1 = AdministrativeRequest::withoutGlobalScopes()->where('student_id', $libyan->id)->get();
        $r2 = AdministrativeRequest::withoutGlobalScopes()->where('student_id', $foreign->id)->get();
        $this->assertCount(1, $r1);
        $this->assertCount(1, $r2);
        $this->assertSame('LEGACY_REGISTRATION_REVIEW', $r1[0]->request_type);
        $this->assertSame('NON_LIBYAN_REGISTRATION', $r2[0]->request_type);
        $this->assertSame($this->branchA->id, (int) $r1[0]->branch_id);
        $this->assertSame($this->branchB->id, (int) $r2[0]->branch_id);
        $this->assertNull($r1[0]->requested_by);
        $this->assertSame('PENDING_HQ', $r1[0]->status);
        $this->assertTrue($r1[0]->payload['backfilled']);
        $this->assertMatchesRegularExpression('/^REQ-\d{4}-\d{6}$/', $r1[0]->request_no);
        $this->assertNotSame($r1[0]->request_no, $r2[0]->request_no);
        $this->assertSame(0, AdministrativeRequest::withoutGlobalScopes()->where('student_id', $enrolled->id)->count());
        $this->assertSame(1, AdministrativeRequest::withoutGlobalScopes()->where('student_id', $withRequest->id)->count());
        // students themselves untouched
        $this->assertSame('PENDING_HQ', Student::withoutGlobalScopes()->find($libyan->id)->academic_status);
    }

    public function test_legacy_requests_and_decisions_are_backfilled_without_changing_existing_values(): void
    {
        $req = AdministrativeRequest::forceCreate([
            'request_type' => 'GRADE_LEVEL_ENROLLMENT', 'status' => 'APPROVED', 'branch_id' => $this->branchA->id,
            'subject_name' => 'قديم', 'justification' => 'سبب', 'national_id' => '8880000001',
        ]);
        DB::table('administrative_requests')->where('id', $req->id)->update(['created_at' => '2026-03-01 10:00:00', 'request_no' => null]);
        DB::table('administrative_decisions')->insert([
            'decision_number' => 'AD-2026-000777', 'request_id' => $req->id, 'outcome' => 'APPROVED',
            'issued_at' => '2026-03-02 10:00:00', 'notes' => 'ملاحظة قديمة', 'created_at' => '2026-03-02 10:00:00', 'updated_at' => '2026-03-02 10:00:00',
        ]);
        $reqBefore = (array) DB::table('administrative_requests')->where('id', $req->id)->first();
        $decBefore = (array) DB::table('administrative_decisions')->where('request_id', $req->id)->first();

        $this->run_('2026_11_12_000002_extend_administrative_requests_and_decisions');
        $this->run_('2026_11_12_000002_extend_administrative_requests_and_decisions');

        $reqAfter = (array) DB::table('administrative_requests')->where('id', $req->id)->first();
        $decAfter = (array) DB::table('administrative_decisions')->where('request_id', $req->id)->first();
        $this->assertSame(sprintf('REQ-2026-%06d', $req->id), $reqAfter['request_no']);
        $this->assertSame('GRADE_LEVEL_ENROLLMENT', $decAfter['decision_type']);
        $this->assertEquals($this->branchA->id, $decAfter['branch_id']);
        foreach ($reqBefore as $k => $v) {
            if ($k !== 'request_no') {
                $this->assertEquals($v, $reqAfter[$k], "administrative_requests.$k changed");
            }
        }
        foreach ($decBefore as $k => $v) {
            if (! in_array($k, ['decision_type', 'branch_id'], true)) {
                $this->assertEquals($v, $decAfter[$k], "administrative_decisions.$k changed");
            }
        }
        // triggers are back in place after the backfill
        $this->expectException(\Throwable::class);
        DB::table('administrative_decisions')->where('request_id', $req->id)->update(['notes' => 'x']);
    }

    public function test_existing_rows_in_core_tables_are_unchanged_by_a_rerun(): void
    {
        $student = $this->makeStudentIn($this->branchA, '400000000001');
        $this->makeDocument($student);
        $req = $this->makePendingRequest($this->branchA);
        $tables = ['students', 'student_documents', 'administrative_requests', 'administrative_decisions'];
        $before = [];
        foreach ($tables as $t) {
            $before[$t] = $this->snapshot($t);
        }

        $this->runAll();

        foreach ($tables as $t) {
            $after = $this->snapshot($t);
            $this->assertCount(count($before[$t]), $after, "$t row count");
            foreach ($before[$t] as $i => $row) {
                foreach ($row as $col => $val) {
                    // request_no is the one allowed backfill on legacy requests
                    if ($t === 'administrative_requests' && $col === 'request_no') {
                        continue;
                    }
                    $this->assertEquals($val, $after[$i][$col], "$t.$col changed");
                }
            }
        }
        $this->assertNotNull($req);
    }
}
