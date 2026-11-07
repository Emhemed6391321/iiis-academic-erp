<?php

namespace Tests\Feature\Marks;

use App\Models\Marks\MarkSheet;
use Illuminate\Support\Facades\DB;
use Tests\Support\DbSnapshot;

/**
 * M-5 / legacy-ownership-plan section 4: the audited switch of the grade system of one academic year.
 * LEGACY -> MARKS is refused while a legacy batch is in flight; MARKS -> LEGACY is refused once a sheet exists;
 * legacy rows are never touched; every switch writes the year row and a ledger entry with the reason.
 */
class SetGradeSystemCommandTest extends MarksTestCase
{
    private const LEGACY_TABLES = ['grade_batches', 'student_grades', 'grade_logs'];

    private function system(): ?string
    {
        return DB::table('academic_year_grade_systems')->where('academic_year_id', $this->yearId)->value('system');
    }

    private function setSystem(string $system): void
    {
        DB::table('academic_year_grade_systems')->updateOrInsert(['academic_year_id' => $this->yearId], ['system' => $system, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function legacyBatch(string $status): int
    {
        $dept = DB::table('departments')->value('id') ?? DB::table('departments')->insertGetId(['name' => 'ق', 'code' => 'LG-D', 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('grade_batches')->insertGetId([
            'batch_code' => 'LB-' . random_int(100000, 999999), 'branch_id' => $this->branchA->id,
            'academic_year_id' => $this->yearId, 'study_year_id' => $this->level(1)->id, 'department_id' => $dept,
            'semester' => 1, 'exam_type' => 'REGULAR', 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function switchTo(string $system, array $extra = [])
    {
        return $this->artisan('marks:set-grade-system', ['year' => '2031-2032', 'system' => $system] + $extra);
    }

    private function auditCount(): int
    {
        return DB::table('system_audit_trails')->where('event_type', 'ACADEMIC_YEAR_GRADE_SYSTEM_SET')->count();
    }

    public function test_a_year_created_by_the_lifecycle_service_gets_a_marks_row(): void
    {
        $this->assertSame('MARKS', $this->system());
    }

    public function test_the_event_is_registered_and_needs_a_reason(): void
    {
        $this->assertContains('ACADEMIC_YEAR_GRADE_SYSTEM_SET', config('audit.events'));
        $this->assertContains('ACADEMIC_YEAR_GRADE_SYSTEM_SET', config('audit.reason_required_events'));
    }

    public function test_legacy_to_marks_switches_audits_and_never_touches_legacy_rows(): void
    {
        $this->setSystem('LEGACY');
        $this->legacyBatch('HQ_APPROVED');
        $before = DbSnapshot::capture(self::LEGACY_TABLES);
        $admin = $this->superAdmin();

        $this->switchTo('MARKS', ['--reason' => 'بدء العام على نظام الدرجات الجديد', '--by' => (string) $admin->id])->assertExitCode(0);

        $this->assertSame('MARKS', $this->system());
        $row = DB::table('academic_year_grade_systems')->where('academic_year_id', $this->yearId)->first();
        $this->assertSame($admin->id, (int) $row->decided_by);
        $this->assertStringContainsString('بدء العام', (string) $row->note);
        $this->assertSame(1, $this->auditCount());
        $audit = DB::table('system_audit_trails')->where('event_type', 'ACADEMIC_YEAR_GRADE_SYSTEM_SET')->first();
        $this->assertStringContainsString('بدء العام', (string) $audit->reason);
        $this->assertStringContainsString('LEGACY', (string) $audit->old_values);
        $this->assertStringContainsString('MARKS', (string) $audit->new_values);
        $this->assertSame($before, DbSnapshot::capture(self::LEGACY_TABLES), 'legacy rows are byte-identical');
    }

    public function test_legacy_to_marks_is_refused_while_a_legacy_batch_is_in_flight_and_lists_it(): void
    {
        $this->setSystem('LEGACY');
        $draft = $this->legacyBatch('DRAFT');
        $submitted = $this->legacyBatch('SUBMITTED_TO_HQ');
        $rejected = $this->legacyBatch('HQ_REJECTED');
        $this->legacyBatch('FINAL_ARCHIVED');
        $before = DbSnapshot::capture(self::LEGACY_TABLES);

        $this->switchTo('MARKS', ['--reason' => 'بدء العام على نظام الدرجات الجديد', '--by' => (string) $this->superAdmin()->id])
            ->expectsOutputToContain((string) DB::table('grade_batches')->where('id', $draft)->value('batch_code'))
            ->expectsOutputToContain((string) DB::table('grade_batches')->where('id', $submitted)->value('batch_code'))
            ->expectsOutputToContain((string) DB::table('grade_batches')->where('id', $rejected)->value('batch_code'))
            ->assertExitCode(1);

        $this->assertSame('LEGACY', $this->system());
        $this->assertSame(0, $this->auditCount());
        $this->assertSame($before, DbSnapshot::capture(self::LEGACY_TABLES));
    }

    public function test_marks_to_legacy_is_refused_once_a_sheet_exists_and_allowed_before(): void
    {
        $this->setSystem('MARKS');
        $admin = (string) $this->superAdmin()->id;

        $this->switchTo('LEGACY', ['--reason' => 'تراجع قبل أي رصد', '--by' => $admin])->assertExitCode(0);
        $this->assertSame('LEGACY', $this->system());

        $this->setSystem('MARKS');
        MarkSheet::factory()->create(['academic_year_id' => $this->yearId]);
        $this->switchTo('LEGACY', ['--reason' => 'محاولة بعد وجود كشف', '--by' => $admin])->assertExitCode(1);
        $this->assertSame('MARKS', $this->system());
        $this->assertSame(1, $this->auditCount(), 'only the first, allowed switch was audited');
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->setSystem('LEGACY');

        $this->switchTo('MARKS', ['--reason' => 'تجربة فقط بلا كتابة', '--dry-run' => true])->assertExitCode(0);

        $this->assertSame('LEGACY', $this->system());
        $this->assertSame(0, $this->auditCount());
    }

    public function test_reason_system_year_and_actor_are_validated(): void
    {
        $this->setSystem('LEGACY');
        $admin = (string) $this->superAdmin()->id;

        $this->switchTo('MARKS', ['--by' => $admin])->assertExitCode(1);
        $this->switchTo('MARKS', ['--reason' => 'abc', '--by' => $admin])->assertExitCode(1);
        $this->switchTo('SOMETHING', ['--reason' => 'سبب كافٍ للاختبار', '--by' => $admin])->assertExitCode(1);
        $this->artisan('marks:set-grade-system', ['year' => '1999-2000', 'system' => 'MARKS', '--reason' => 'سبب كافٍ للاختبار', '--by' => $admin])->assertExitCode(1);
        $this->switchTo('MARKS', ['--reason' => 'سبب كافٍ للاختبار'])->assertExitCode(1); // a real run needs --by
        $this->switchTo('MARKS', ['--reason' => 'سبب كافٍ للاختبار', '--by' => (string) $this->branchUser('branch_manager')->id])->assertExitCode(1); // not a super_admin

        $this->assertSame('LEGACY', $this->system());
        $this->assertSame(0, $this->auditCount());
    }

    public function test_switching_to_the_same_system_is_a_no_op(): void
    {
        $this->setSystem('MARKS');

        $this->switchTo('MARKS', ['--reason' => 'تأكيد الحالة الحالية', '--by' => (string) $this->superAdmin()->id])->assertExitCode(0);

        $this->assertSame(0, $this->auditCount());
    }
}
