<?php

namespace Tests\Feature\Attendance;

use App\Models\AcademicYear;
use App\Models\AttendanceWarningNotice;
use App\Models\ExcuseRequest;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use App\Services\Attendance\WarningLockGuard;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Registration\RegistrationTestCase;

/**
 * Attendance cannot be edited on or before the day of the latest absence warning,
 * except by a user holding attendance.edit_after_warning (branch manager, general manager).
 */
class WarningLockTest extends RegistrationTestCase
{
    private const MESSAGE = 'لا يُعدَّل غياب هذا اليوم بعد صدور الإنذار. التعديل لمدير الفرع.';

    private User $recorder;

    protected function setUp(): void
    {
        parent::setUp();
        // The seeder re-applies the migration; running it again must change nothing.
        (require database_path('migrations/2027_01_22_000001_add_edit_attendance_after_warning_permission.php'))->up();

        // A branch-A user that holds attendance.record only (branch_registrar), not the override.
        $u = $this->managerA->replicate();
        $u->email = 'recorder.a@iiis.sch.ly';
        foreach (['national_id', 'employee_number', 'phone', 'username'] as $col) {
            if (array_key_exists($col, $u->getAttributes()) && $u->{$col} !== null) {
                $u->{$col} = $u->{$col} . 'r';
            }
        }
        $u->role_id = Role::where('name', 'branch_registrar')->value('id');
        $u->save();
        $u->forceFill(['must_change_password' => false])->save();
        $this->recorder = $u->fresh();
    }

    private function warn(Student $s, string $date = '2026-11-10'): void
    {
        AttendanceWarningNotice::withoutGlobalScopes()->forceCreate([
            'student_id' => $s->id, 'branch_id' => $s->branch_id,
            'academic_year_id' => AcademicYear::where('is_current', true)->value('id'),
            'notice_number' => 'N-' . $s->id . '-' . $date, 'warning_level' => 'FIRST_WARNING',
            'unexcused_days_count' => 3, 'total_absence_days' => 3, 'absence_percentage' => 10,
            'notice_date' => $date, 'admin_statement' => 'x', 'delivery_status' => 'DELIVERED_TO_GUARDIAN',
        ]);
    }

    private function mark(Student $s, string $date, string $status): void
    {
        DB::table('student_attendance')->insert([
            'student_id' => $s->id, 'branch_id' => $s->branch_id,
            'academic_year_id' => AcademicYear::where('is_current', true)->value('id'),
            'record_date' => $date, 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function statusOf(Student $s, string $date): ?string
    {
        return DB::table('student_attendance')->where('student_id', $s->id)->whereDate('record_date', $date)->value('status');
    }

    public function test_single_record_on_a_locked_day_is_refused(): void
    {
        $this->warn($this->studentA);
        $this->mark($this->studentA, '2026-11-09', 'ABSENT_UNEXCUSED');

        $this->actingAs($this->recorder)->postJson("/api/v1/attendance/single-record/{$this->studentA->id}", [
            'record_date' => '2026-11-09', 'status' => 'PRESENT',
        ])->assertStatus(422)->assertJsonPath('code', 'LOCKED_AFTER_WARNING')->assertJsonPath('message', self::MESSAGE);
        $this->assertSame('ABSENT_UNEXCUSED', $this->statusOf($this->studentA, '2026-11-09'));

        // A missing record for a day before the notice cannot be created either.
        $this->actingAs($this->recorder)->postJson("/api/v1/attendance/single-record/{$this->studentA->id}", [
            'record_date' => '2026-11-08', 'status' => 'PRESENT',
        ])->assertStatus(422)->assertJsonPath('code', 'LOCKED_AFTER_WARNING');
        $this->assertNull($this->statusOf($this->studentA, '2026-11-08'));
    }

    public function test_first_record_on_the_notice_day_is_free_but_a_second_change_is_locked(): void
    {
        $this->warn($this->studentA);

        $this->actingAs($this->recorder)->postJson("/api/v1/attendance/single-record/{$this->studentA->id}", [
            'record_date' => '2026-11-10', 'status' => 'PRESENT',
        ])->assertOk();
        $this->assertSame('PRESENT', $this->statusOf($this->studentA, '2026-11-10'));

        $this->actingAs($this->recorder)->postJson("/api/v1/attendance/single-record/{$this->studentA->id}", [
            'record_date' => '2026-11-10', 'status' => 'ABSENT_UNEXCUSED',
        ])->assertStatus(422)->assertJsonPath('code', 'LOCKED_AFTER_WARNING');
        $this->assertSame('PRESENT', $this->statusOf($this->studentA, '2026-11-10'));
        $this->assertSame(0, DB::table('system_audit_trails')->where('event_type', 'ATTENDANCE_EDITED_AFTER_WARNING')->count());
    }

    public function test_single_record_after_the_notice_day_is_saved(): void
    {
        $this->warn($this->studentA);

        $this->actingAs($this->recorder)->postJson("/api/v1/attendance/single-record/{$this->studentA->id}", [
            'record_date' => '2026-11-11', 'status' => 'ABSENT_UNEXCUSED',
        ])->assertOk();
        $this->assertSame('ABSENT_UNEXCUSED', $this->statusOf($this->studentA, '2026-11-11'));
    }

    public function test_the_latest_notice_decides(): void
    {
        $this->warn($this->studentA, '2026-11-03');
        $this->warn($this->studentA, '2026-11-08');
        $this->mark($this->studentA, '2026-11-06', 'ABSENT_UNEXCUSED');

        $this->actingAs($this->recorder)->postJson("/api/v1/attendance/single-record/{$this->studentA->id}", [
            'record_date' => '2026-11-06', 'status' => 'PRESENT',
        ])->assertStatus(422)->assertJsonPath('code', 'LOCKED_AFTER_WARNING');
    }

    public function test_batch_save_skips_locked_rows_and_saves_the_rest(): void
    {
        $other = $this->makeStudentIn($this->branchA, '100000000021');
        $this->warn($this->studentA);

        $res = $this->actingAs($this->recorder)->postJson('/api/v1/attendance/batch-save', [
            'date' => '2026-11-09',
            'records' => [
                ['student_id' => $this->studentA->id, 'status' => 'ABSENT_UNEXCUSED'],
                ['student_id' => $other->id, 'status' => 'ABSENT_UNEXCUSED'],
            ],
        ])->assertOk();

        $res->assertJsonPath('saved_count', 1)->assertJsonPath('locked_message', self::MESSAGE)
            ->assertJsonPath('locked.0.student_id', $this->studentA->id)
            ->assertJsonPath('locked.0.date', '2026-11-09')
            ->assertJsonPath('locked.0.student_name', $this->studentA->full_name);
        $this->assertCount(1, $res->json('locked'));
        $this->assertNull($this->statusOf($this->studentA, '2026-11-09'));
        $this->assertSame('ABSENT_UNEXCUSED', $this->statusOf($other, '2026-11-09'));
    }

    public function test_student_without_a_notice_is_unaffected(): void
    {
        $res = $this->actingAs($this->recorder)->postJson('/api/v1/attendance/batch-save', [
            'date' => '2026-11-09',
            'records' => [['student_id' => $this->studentA->id, 'status' => 'ABSENT_UNEXCUSED']],
        ])->assertOk();

        $res->assertJsonPath('saved_count', 1)->assertJsonPath('locked', [])->assertJsonMissingPath('locked_message');
        $this->assertSame('ABSENT_UNEXCUSED', $this->statusOf($this->studentA, '2026-11-09'));
    }

    public function test_a_write_that_changes_nothing_is_not_refused(): void
    {
        $this->warn($this->studentA);
        $this->mark($this->studentA, '2026-11-09', 'ABSENT_UNEXCUSED');

        $res = $this->actingAs($this->recorder)->postJson('/api/v1/attendance/batch-save', [
            'date' => '2026-11-09',
            'records' => [['student_id' => $this->studentA->id, 'status' => 'ABSENT_UNEXCUSED']],
        ])->assertOk();
        $res->assertJsonPath('saved_count', 1)->assertJsonPath('locked', []);

        $this->actingAs($this->recorder)->postJson("/api/v1/attendance/single-record/{$this->studentA->id}", [
            'record_date' => '2026-11-09', 'status' => 'ABSENT_UNEXCUSED',
        ])->assertOk();
        $this->assertSame(0, DB::table('system_audit_trails')->where('event_type', 'ATTENDANCE_EDITED_AFTER_WARNING')->count());
    }

    public function test_departure_writes_are_never_locked(): void
    {
        $this->warn($this->studentA);
        $this->mark($this->studentA, '2026-11-09', 'PRESENT');

        $res = $this->actingAs($this->recorder)->postJson('/api/v1/attendance/batch-departure', [
            'date' => '2026-11-09',
            'records' => [['student_id' => $this->studentA->id, 'departure_status' => 'EARLY_DEPARTURE']],
        ])->assertOk();

        $res->assertJsonPath('updated_count', 1)->assertJsonMissingPath('locked');
        $this->assertSame('EARLY_DEPARTURE', DB::table('student_attendance')->where('student_id', $this->studentA->id)->value('departure_status'));
        $this->assertSame(0, DB::table('system_audit_trails')->where('event_type', 'ATTENDANCE_EDITED_AFTER_WARNING')->count());
    }

    public function test_biometric_out_and_offline_departure_merge_are_never_locked(): void
    {
        $this->warn($this->studentA);
        $this->mark($this->studentA, '2026-11-09', 'PRESENT');
        DB::table('student_attendance')->where('student_id', $this->studentA->id)->update(['check_in_time' => '08:00']);

        $this->actingAs($this->recorder)->postJson('/api/v1/attendance/biometric-sync', [
            'device_id' => 'D1',
            'logs' => [['user_code' => (string) $this->studentA->academic_number, 'timestamp' => '2026-11-09 13:00:00', 'type' => 'OUT']],
        ])->assertOk()->assertJsonPath('processed_count', 1)->assertJsonPath('locked', []);
        $this->assertSame('DEPARTED', DB::table('student_attendance')->where('student_id', $this->studentA->id)->value('departure_status'));

        DB::table('student_attendance')->where('student_id', $this->studentA->id)->update(['check_out_time' => null, 'departure_status' => 'NOT_DEPARTED']);
        $this->actingAs($this->recorder)->postJson('/api/v1/attendance/batch-sync', [
            'batch_id' => 'B-DEP-1',
            'records' => [['student_id' => $this->studentA->id, 'record_date' => '2026-11-09', 'check_out_time' => '13:30', 'client_uuid' => 'u-dep']],
        ])->assertOk()->assertJsonPath('locked', []);
        $this->assertSame('13:30', substr((string) DB::table('student_attendance')->where('student_id', $this->studentA->id)->value('check_out_time'), 0, 5));
        $this->assertSame(0, DB::table('system_audit_trails')->where('event_type', 'ATTENDANCE_EDITED_AFTER_WARNING')->count());
    }

    public function test_branch_manager_can_edit_a_locked_day_and_it_is_audited(): void
    {
        $this->warn($this->studentA);
        $this->mark($this->studentA, '2026-11-09', 'ABSENT_UNEXCUSED');

        $this->actingAs($this->managerA)->postJson("/api/v1/attendance/single-record/{$this->studentA->id}", [
            'record_date' => '2026-11-09', 'status' => 'PRESENT',
        ])->assertOk();
        $this->assertSame('PRESENT', $this->statusOf($this->studentA, '2026-11-09'));

        $res = $this->actingAs($this->managerA)->postJson('/api/v1/attendance/batch-save', [
            'date' => '2026-11-08',
            'records' => [['student_id' => $this->studentA->id, 'status' => 'ABSENT_UNEXCUSED']],
        ])->assertOk();
        $res->assertJsonPath('saved_count', 1)->assertJsonPath('locked', []);

        $rows = DB::table('system_audit_trails')->where('event_type', 'ATTENDANCE_EDITED_AFTER_WARNING')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $payload = json_decode($rows[0]->payload, true);
        $this->assertSame($this->studentA->id, $payload['student_id']);
        $this->assertSame('2026-11-09', $payload['date']);
        $this->assertSame('ABSENT_UNEXCUSED', $payload['old_status']);
        $this->assertSame('PRESENT', $payload['new_status']);
        $this->assertSame($this->managerA->id, $payload['user_id']);
        $this->assertSame($this->managerA->id, (int) $rows[0]->user_id);
    }

    public function test_branch_manager_override_stays_inside_the_own_branch(): void
    {
        $this->warn($this->studentB);

        $this->actingAs($this->managerA)->postJson('/api/v1/attendance/batch-save', [
            'date' => '2026-11-09',
            'records' => [['student_id' => $this->studentB->id, 'status' => 'ABSENT_UNEXCUSED']],
        ])->assertOk()->assertJsonPath('saved_count', 0);
        $this->assertNull($this->statusOf($this->studentB, '2026-11-09'));

        $guard = app(WarningLockGuard::class);
        $this->assertSame(WarningLockGuard::LOCKED, $guard->decide($this->managerA, $this->studentB, '2026-11-09', null, 'PRESENT'));
        $this->assertSame(WarningLockGuard::OVERRIDE, $guard->decide($this->gm, $this->studentB, '2026-11-09', null, 'PRESENT'));
    }

    public function test_student_file_attendance_is_locked_too(): void
    {
        $this->warn($this->studentA);

        $this->actingAs($this->recorder)->postJson("/api/v1/students/{$this->studentA->id}/file/attendance", [
            'record_date' => '2026-11-09', 'status' => 'ABSENT',
        ])->assertStatus(422)->assertJsonPath('code', 'LOCKED_AFTER_WARNING');

        $this->actingAs($this->managerA)->postJson("/api/v1/students/{$this->studentA->id}/file/attendance", [
            'record_date' => '2026-11-09', 'status' => 'ABSENT',
        ])->assertOk();
    }

    public function test_offline_sync_skips_locked_rows(): void
    {
        $other = $this->makeStudentIn($this->branchA, '100000000022');
        $this->warn($this->studentA);

        $res = $this->actingAs($this->recorder)->postJson('/api/v1/attendance/batch-sync', [
            'batch_id' => 'B-LOCK-1',
            'records' => [
                ['student_id' => $this->studentA->id, 'record_date' => '2026-11-09', 'status' => 'ABSENT_UNEXCUSED', 'client_uuid' => 'u-1'],
                ['student_id' => $other->id, 'record_date' => '2026-11-09', 'status' => 'ABSENT_UNEXCUSED', 'client_uuid' => 'u-2'],
            ],
        ])->assertOk();

        $res->assertJsonPath('locked.0.student_id', $this->studentA->id)->assertJsonPath('locked_message', self::MESSAGE)
            ->assertJsonPath('data.synced', 1);
        $this->assertNull($this->statusOf($this->studentA, '2026-11-09'));
        $this->assertSame('ABSENT_UNEXCUSED', $this->statusOf($other, '2026-11-09'));
    }

    public function test_biometric_sync_skips_locked_rows(): void
    {
        $this->warn($this->studentA);

        $res = $this->actingAs($this->recorder)->postJson('/api/v1/attendance/biometric-sync', [
            'device_id' => 'D1',
            'logs' => [['user_code' => (string) $this->studentA->academic_number, 'timestamp' => '2026-11-09 08:00:00', 'type' => 'IN']],
        ])->assertOk();

        $res->assertJsonPath('processed_count', 0)->assertJsonPath('locked.0.student_id', $this->studentA->id);
        $this->assertNull($this->statusOf($this->studentA, '2026-11-09'));
    }

    public function test_excuse_approval_still_converts_absences_of_a_warned_student(): void
    {
        $this->warn($this->studentA);
        $this->mark($this->studentA, '2026-11-05', 'ABSENT_UNEXCUSED');
        $excuse = ExcuseRequest::forceCreate([
            'student_id' => $this->studentA->id, 'start_date' => '2026-11-05', 'end_date' => '2026-11-05',
            'reason' => 'مرض', 'status' => 'PENDING', 'submitted_by' => $this->gm->id,
        ]);

        $this->actingAs($this->gm)->postJson("/api/v1/excuses/{$excuse->id}/review", ['status' => 'APPROVED'])->assertOk();

        $this->assertSame('EXCUSED', $this->statusOf($this->studentA, '2026-11-05'));
    }

    public function test_migration_attaches_the_permission_to_branch_manager_and_super_admin_only(): void
    {
        $perm = DB::table('permissions')->where('code', 'attendance.edit_after_warning')->first();
        $this->assertNotNull($perm);
        $this->assertSame('تعديل الغياب بعد الإنذار', $perm->display_name);

        $roles = DB::table('role_permissions')->join('roles', 'roles.id', '=', 'role_permissions.role_id')
            ->where('permission_id', $perm->id)->pluck('roles.name')->sort()->values()->all();
        $this->assertSame(['branch_manager', 'super_admin'], $roles);

        // Running it again changes nothing.
        (require database_path('migrations/2027_01_22_000001_add_edit_attendance_after_warning_permission.php'))->up();
        $this->assertSame(2, DB::table('role_permissions')->where('permission_id', $perm->id)->count());
        $this->assertSame(1, DB::table('permissions')->where('code', 'attendance.edit_after_warning')->count());
    }
}
