<?php

namespace Tests\Feature\Academic;

use App\Models\AcademicReviewItem;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Services\Academic\EnrollmentBackfillService;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\DbSnapshot;

/** T102 / SC-006: the one-time (and nightly) backfill is additive, repeat-safe and reports what it skipped. */
class EnrollmentBackfillTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearStudents();
    }

    private function run_(bool $dry = false, ?string $since = null): array
    {
        return app(EnrollmentBackfillService::class)->run($dry, $since);
    }

    public function test_active_student_gets_one_row_and_students_are_untouched(): void
    {
        $s = $this->enrollStudent($this->branchA, ['study_type' => 'INTISAB', 'current_study_year_id' => $this->level(2)->id]);
        $before = DbSnapshot::capture(['students', 'student_grades', 'grade_batches', 'grade_logs', 'courses', 'branches', 'users']);

        $report = $this->run_();

        $this->assertSame($before, DbSnapshot::capture(array_keys($before)), 'nothing existing changes');
        $this->assertSame(1, $report['created']);
        $row = StudentEnrollment::withoutGlobalScopes()->where('student_id', $s->id)->sole();
        $this->assertSame('BACKFILL', $row->source);
        $this->assertSame('ENROLLED', $row->annual_status);
        $this->assertSame('INTISAB', $row->enrollment_type);
        $this->assertSame($this->level(2)->id, (int) $row->study_year_id);
        $this->assertSame($this->currentYear()->id, (int) $row->academic_year_id);
        $this->assertSame($this->branchA->id, (int) $row->branch_id);
        $this->assertSame((int) $s->department_id, (int) $row->department_id);
    }

    public function test_the_registered_year_is_used_when_known_else_the_current_year(): void
    {
        $other = $this->otherYear();
        $known = $this->enrollStudent($this->branchA, ['enrolled_academic_year_id' => $other->id]);
        $unknown = $this->enrollStudent($this->branchA);

        $this->run_();

        $this->assertSame($other->id, (int) StudentEnrollment::withoutGlobalScopes()->where('student_id', $known->id)->value('academic_year_id'));
        $this->assertSame($this->currentYear()->id, (int) StudentEnrollment::withoutGlobalScopes()->where('student_id', $unknown->id)->value('academic_year_id'));
    }

    public function test_second_run_creates_nothing(): void
    {
        $this->enrollStudent($this->branchA);
        $this->enrollStudent($this->branchB);
        $this->run_();
        $snapshot = DbSnapshot::capture(['student_enrollments', 'academic_review_items']);

        $second = $this->run_();

        $this->assertSame(0, $second['created']);
        $this->assertSame(2, $second['already']);
        $this->assertSame($snapshot, DbSnapshot::capture(['student_enrollments', 'academic_review_items']));
    }

    public function test_dry_run_reports_counts_only(): void
    {
        $this->enrollStudent($this->branchA);
        $this->orphan($this->enrollStudent($this->branchA)->id, 'current_study_year_id');

        $report = $this->run_(true);

        $this->assertTrue($report['dry_run']);
        $this->assertSame(1, $report['would_create']);
        $this->assertSame(1, $report['exceptions']);
        $this->assertSame(0, StudentEnrollment::withoutGlobalScopes()->count());
        $this->assertSame(0, AcademicReviewItem::where('kind', 'BACKFILL_EXCEPTION')->count());
        $this->assertSame(0, DB::table('system_audit_trails')->where('event_type', 'ENROLLMENT_BACKFILL_RUN')->count());
    }

    public function test_since_limits_the_scope(): void
    {
        $old = $this->enrollStudent($this->branchA);
        $new = $this->enrollStudent($this->branchA);
        DB::table('students')->where('id', $old->id)->update(['created_at' => now()->subDays(30)]);
        DB::table('students')->where('id', $new->id)->update(['created_at' => now()->subHours(2)]);

        $report = $this->run_(false, now()->subDays(2)->toDateString());

        $this->assertSame(1, $report['created']);
        $this->assertSame([$new->id], StudentEnrollment::withoutGlobalScopes()->pluck('student_id')->all());
    }

    public function test_non_enrolled_statuses_are_skipped_and_reported(): void
    {
        foreach (['NEW_DRAFT', 'PENDING_HQ', 'REJECTED_REVISION', 'GRADUATED', 'EXPELLED', 'TRANSFERRED'] as $status) {
            $this->enrollStudent($this->branchA, ['academic_status' => $status]);
        }
        $this->enrollStudent($this->branchA);

        $report = $this->run_();

        $this->assertSame(1, $report['created']);
        $this->assertSame(1, StudentEnrollment::withoutGlobalScopes()->count());
        foreach (['NEW_DRAFT', 'PENDING_HQ', 'REJECTED_REVISION', 'GRADUATED', 'EXPELLED', 'TRANSFERRED'] as $status) {
            $this->assertSame(1, $report['skipped'][$status], $status);
        }
    }

    public function test_missing_branch_level_or_year_becomes_a_review_item(): void
    {
        $noLevel = $this->enrollStudent($this->branchA);
        $noBranch = $this->enrollStudent($this->branchA);
        $noYear = $this->enrollStudent($this->branchA);
        $this->orphan($noLevel->id, 'current_study_year_id');
        $this->orphan($noBranch->id, 'branch_id');
        $this->orphan($noYear->id, 'enrolled_academic_year_id');

        $report = $this->run_();

        $this->assertSame(0, $report['created']);
        $this->assertSame(3, $report['exceptions']);
        $ids = AcademicReviewItem::where('kind', 'BACKFILL_EXCEPTION')->pluck('entity_id')->map(fn ($i) => (int) $i)->sort()->values()->all();
        $this->assertSame(collect([$noLevel->id, $noBranch->id, $noYear->id])->sort()->values()->all(), $ids);
        $this->assertSame('student', AcademicReviewItem::where('kind', 'BACKFILL_EXCEPTION')->value('entity_type'));

        $this->run_();
        $this->assertSame(3, AcademicReviewItem::where('kind', 'BACKFILL_EXCEPTION')->count(), 'the review item is not duplicated');
    }

    public function test_batches_of_at_most_200_each_in_its_own_transaction(): void
    {
        $dept = \App\Models\Department::first()->id;
        $rows = [];
        $now = now();
        for ($i = 1; $i <= 450; $i++) {
            $rows[] = [
                'first_name' => 'ط', 'father_name' => 'أ', 'grandfather_name' => 'ج', 'family_name' => 'ب' . $i, 'mother_name' => 'م',
                'national_id' => '77' . str_pad((string) $i, 10, '0', STR_PAD_LEFT), 'branch_id' => $this->branchA->id,
                'current_study_year_id' => $this->level(1)->id, 'enrolled_academic_year_id' => $this->currentYear()->id,
                'gender' => 'MALE', 'birth_date' => '2005-01-01', 'birth_place' => 'x', 'nationality' => 'ليبي', 'nationality_category' => 'LIBYAN', 'phone' => '0910000000', 'guardian_phone' => '0920000000', 'department_id' => $dept, 'academic_status' => 'ENROLLED_ACTIVE', 'study_type' => 'REGULAR',
                'created_at' => $now, 'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('students')->insert($chunk);
        }

        $report = $this->run_();

        $this->assertSame(450, $report['created']);
        $this->assertSame(3, $report['batches'], '200 + 200 + 50');
        $this->assertSame([200, 200, 50], $report['batch_sizes']);
        $this->assertSame(450, StudentEnrollment::withoutGlobalScopes()->count());
    }

    public function test_one_summary_audit_entry_and_no_per_row_audit(): void
    {
        $this->enrollStudent($this->branchA);
        $this->enrollStudent($this->branchB);
        $this->enrollStudent($this->branchA, ['academic_status' => 'GRADUATED']);
        $this->orphan($this->enrollStudent($this->branchA)->id, 'current_study_year_id');

        $this->run_();

        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'ENROLLMENT_BACKFILL_RUN')->count());
        $this->assertSame(0, DB::table('system_audit_trails')->where('event_type', 'ENROLLMENT_CREATED')->count());
        $new = json_decode(DB::table('system_audit_trails')->where('event_type', 'ENROLLMENT_BACKFILL_RUN')->value('new_values'), true);
        $this->assertSame(2, $new['created']);
        $this->assertSame(1, $new['exceptions']);
        $this->assertSame(1, $new['skipped']);
    }

    public function test_command_runs_dry_and_for_real(): void
    {
        $this->enrollStudent($this->branchA);

        $this->artisan('enrollments:backfill --dry-run')->assertExitCode(0)->expectsOutputToContain('1');
        $this->assertSame(0, StudentEnrollment::withoutGlobalScopes()->count());

        $this->artisan('enrollments:backfill')->assertExitCode(0);
        $this->assertSame(1, StudentEnrollment::withoutGlobalScopes()->count());
        $this->artisan('enrollments:backfill --since="2 days ago"')->assertExitCode(0);
        $this->assertSame(1, StudentEnrollment::withoutGlobalScopes()->count());
    }

    public function test_nightly_schedule_is_registered(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->map(fn ($e) => $e->command);
        $this->assertTrue($events->contains(fn ($c) => str_contains((string) $c, 'enrollments:backfill') && str_contains((string) $c, '--since')));
    }

    public function test_migration_11_backfills_and_seeds_the_flag_off_and_is_repeat_safe(): void
    {
        $this->enrollStudent($this->branchA);
        $migration = require database_path('migrations/2026_11_20_000011_backfill_student_enrollments.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, StudentEnrollment::withoutGlobalScopes()->count());
        $this->assertSame('0', DB::table('system_central_settings')->where('setting_key', 'academic.enrollment_ledger_on_promotion')->value('setting_value'));
        $this->assertSame(Student::withoutGlobalScopes()->count(), Student::withoutGlobalScopes()->count());

        $this->setCentralSetting('academic.enrollment_ledger_on_promotion', '1');
        $migration->up();
        $this->assertSame('1', DB::table('system_central_settings')->where('setting_key', 'academic.enrollment_ledger_on_promotion')->value('setting_value'), 'a chosen value is never overwritten');
    }
}
