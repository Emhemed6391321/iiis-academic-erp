<?php

namespace Tests\Feature\Attendance;

use App\Models\AcademicYear;
use App\Models\AttendanceWarningNotice;
use App\Models\Branch;
use App\Models\Department;
use App\Models\StudyYear;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AttendanceFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private int $branch;
    private int $year;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        User::query()->update(['must_change_password' => false]);
        DB::table('students')->delete();
        $this->admin = User::whereHas('role', fn ($q) => $q->where('name', 'super_admin'))->first();
        $this->branch = Branch::value('id');
        $this->year = AcademicYear::where('is_current', true)->value('id') ?? AcademicYear::value('id');
    }

    private function student(int $i): int
    {
        return DB::table('students')->insertGetId([
            'academic_number' => 'T' . $i,
            'national_id' => '1' . str_pad((string) $i, 11, '0', STR_PAD_LEFT),
            'branch_id' => $this->branch,
            'department_id' => Department::value('id'),
            'current_study_year_id' => StudyYear::value('id'),
            'enrolled_academic_year_id' => $this->year,
            'first_name' => 'اسم' . $i, 'father_name' => 'أب', 'grandfather_name' => 'جد',
            'family_name' => 'عائلة', 'mother_name' => 'أم', 'gender' => 'MALE',
            'birth_date' => '2005-01-01', 'birth_place' => 'طرابلس',
            'phone' => '0911111111', 'guardian_phone' => '0922222222',
            'study_type' => 'REGULAR', 'academic_status' => 'ENROLLED_ACTIVE',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_ui_statuses_can_be_saved(): void
    {
        $a = $this->student(1);
        $b = $this->student(2);
        $this->actingAs($this->admin)->postJson('/api/v1/attendance/batch-save', [
            'date' => '2026-11-02',
            'records' => [
                ['student_id' => $a, 'status' => 'ABSENT_UNEXCUSED'],
                ['student_id' => $b, 'status' => 'ABSENT_EXCUSED'],
            ],
        ])->assertOk();
        $this->assertSame(2, DB::table('student_attendance')->count());
    }

    public function test_batch_save_skips_not_set_and_does_not_invent_check_in(): void
    {
        $a = $this->student(1);
        $b = $this->student(2);
        $this->actingAs($this->admin)->postJson('/api/v1/attendance/batch-save', [
            'date' => '2026-11-02',
            'records' => [
                ['student_id' => $a, 'status' => 'PRESENT'],
                ['student_id' => $b, 'status' => 'NOT_SET'],
            ],
        ])->assertOk()->assertJsonPath('saved_count', 1);
        $this->assertSame(1, DB::table('student_attendance')->count());
        $this->assertNull(DB::table('student_attendance')->where('student_id', $a)->value('check_in_time'));
    }

    public function test_batch_save_rejects_unknown_status(): void
    {
        $a = $this->student(1);
        $this->actingAs($this->admin)->postJson('/api/v1/attendance/batch-save', [
            'date' => '2026-11-02',
            'records' => [['student_id' => $a, 'status' => 'WHATEVER']],
        ])->assertStatus(422);
        $this->assertSame(0, DB::table('student_attendance')->count());
    }

    public function test_biometric_dry_run_writes_nothing(): void
    {
        $a = $this->student(1);
        $this->actingAs($this->admin)->postJson('/api/v1/attendance/biometric-sync', [
            'device_id' => 'TEST',
            'dry_run' => true,
            'logs' => [['user_code' => 'T1', 'timestamp' => '2026-11-02 08:00:00', 'type' => 'IN']],
        ])->assertOk()->assertJsonPath('success', true)->assertJsonPath('dry_run', true);
        $this->assertSame(0, DB::table('student_attendance')->count());

        $this->actingAs($this->admin)->postJson('/api/v1/attendance/biometric-sync', [
            'device_id' => 'TEST',
            'logs' => [['user_code' => 'T1', 'timestamp' => '2026-11-02 08:00:00', 'type' => 'IN']],
        ])->assertOk();
        $this->assertSame(1, DB::table('student_attendance')->count());
    }

    public function test_qr_scan_lateness_uses_libya_time(): void
    {
        $a = $this->student(1);
        // 06:30 UTC = 08:30 Tripoli (UTC+2): 15 minutes after the 08:15 cut-off.
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-11-02 06:30:00', 'UTC'));
        try {
            $this->actingAs($this->admin)->postJson('/api/v1/attendance/scan', ['code' => 'T1', 'action' => 'CHECK_IN'])
                ->assertOk()->assertJsonPath('data.status', 'LATE')->assertJsonPath('data.late_minutes', 15);
            $row = DB::table('student_attendance')->where('student_id', $a)->first();
            $this->assertSame('08:30', substr($row->check_in_time, 0, 5));
            $this->assertSame('2026-11-02', substr($row->record_date, 0, 10));

            // 05:00 UTC = 07:00 Tripoli: on time.
            DB::table('student_attendance')->delete();
            \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-11-02 05:00:00', 'UTC'));
            $this->actingAs($this->admin)->postJson('/api/v1/attendance/scan', ['code' => 'T1', 'action' => 'CHECK_IN'])
                ->assertOk()->assertJsonPath('data.status', 'PRESENT');

            // 22:30 UTC on the 2nd = 00:30 on the 3rd in Tripoli: the record belongs to the 3rd.
            DB::table('student_attendance')->delete();
            \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-11-02 22:30:00', 'UTC'));
            $this->actingAs($this->admin)->postJson('/api/v1/attendance/scan', ['code' => 'T1', 'action' => 'CHECK_IN'])->assertOk();
            $this->assertSame('2026-11-03', substr(DB::table('student_attendance')->value('record_date'), 0, 10));
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function test_warning_notice_recomputes_days_and_blocks_same_level_twice(): void
    {
        $a = $this->student(1);
        for ($d = 1; $d <= 4; $d++) {
            DB::table('student_attendance')->insert([
                'student_id' => $a, 'branch_id' => $this->branch, 'academic_year_id' => $this->year,
                'record_date' => "2026-10-0{$d}", 'status' => 'ABSENT_UNEXCUSED',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->actingAs($this->admin)->postJson("/api/v1/attendance/issue-warning/{$a}", [
            'warning_level' => 'FIRST_WARNING', 'unexcused_days' => 99, 'total_absence' => 99,
        ])->assertOk();
        $notice = AttendanceWarningNotice::where('student_id', $a)->first();
        $this->assertSame(4, $notice->unexcused_days_count);
        $this->assertSame(4, $notice->total_absence_days);

        $this->actingAs($this->admin)->postJson("/api/v1/attendance/issue-warning/{$a}", [
            'warning_level' => 'FIRST_WARNING', 'unexcused_days' => 4,
        ])->assertStatus(422);
        $this->assertSame(1, AttendanceWarningNotice::where('student_id', $a)->count());
    }

    public function test_single_day_report_is_not_a_period_and_dashboard_stats_work(): void
    {
        $this->student(1);
        $res = $this->actingAs($this->admin)->getJson('/api/v1/attendance/reports?report_type=DAILY_SHEET&date=2026-11-02&from_date=2026-11-02&to_date=2026-11-20')
            ->assertOk();
        $this->assertSame('2026-11-02', $res->json('report.date_info.from_date'));
        $this->assertSame('2026-11-02', $res->json('report.date_info.to_date'));

        $this->actingAs($this->admin)->getJson('/api/v1/attendance/dashboard-stats?date=2026-11-02')
            ->assertOk()->assertJsonPath('success', true);
    }

    public function test_student_history_rate_is_null_without_records(): void
    {
        $a = $this->student(1);
        $res = $this->actingAs($this->admin)->getJson("/api/v1/attendance/student/{$a}")->assertOk();
        $this->assertNull($res->json('stats.attendance_rate'));
    }
}
