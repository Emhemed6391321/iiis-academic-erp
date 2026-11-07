<?php

namespace Tests\Feature\Registration;

use App\Models\AcademicYear;
use App\Models\BranchNotice;
use App\Models\OperationalWindow;
use App\Models\OperationalWindowException;
use App\Services\AdminSettingsService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Registration\Concerns\SubmitsExceptionalRegistrations;

/**
 * T071 / US5 / FR-029..033 / SC-006: deadline alerts are idempotent, branch-scoped, and driven by the windows table.
 * The command is run directly (artisan), never through schedule:run - the production server does not run the scheduler yet.
 */
class DeadlineAlertsTest extends RegistrationTestCase
{
    use SubmitsExceptionalRegistrations;

    /** The REGISTRATION window of the current year ends exactly 8 days after T0 (it started one day before T0). */
    private Carbon $t0;
    private OperationalWindow $window;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t0 = Carbon::parse('2027-03-01 08:00:00');
        Carbon::setTestNow($this->t0);
        $this->window = $this->windowEndingAt($this->t0->copy()->addDays(8));
        // Only this window is active: the seeded windows of the year would otherwise alert too.
        OperationalWindow::where('id', '!=', $this->window->id)->update(['is_active' => false]);
        // Only the two branches of the fixture are active (the seeded institute has more branches).
        \App\Models\Branch::whereNotIn('id', [$this->branchA->id, $this->branchB->id])->update(['is_active' => false]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function windowEndingAt(Carbon $end, bool $active = true, ?Carbon $start = null): OperationalWindow
    {
        $year = AcademicYear::where('is_current', true)->firstOrFail();
        OperationalWindow::where('academic_year_id', $year->id)->where('window_type', 'REGISTRATION')->delete();

        return OperationalWindow::create([
            'academic_year_id' => $year->id,
            'window_type' => 'REGISTRATION',
            'title' => 'نافذة التسجيل',
            'start_at' => $start ?? $this->t0->copy()->subDay(),
            'end_at' => $end,
            'is_active' => $active,
            'created_by' => $this->gm->id,
        ]);
    }

    private function runAlerts(array $args = []): void
    {
        $this->artisan('windows:send-deadline-alerts', $args)->assertExitCode(0);
    }

    private function notices(): Collection
    {
        return BranchNotice::orderBy('id')->get(['branch_id', 'title', 'body']);
    }

    private function sentRows(): Collection
    {
        return DB::table('deadline_alerts')->where('status', 'SENT')->get();
    }

    #[Test]
    public function the_alert_days_default_to_seven_three_and_one(): void
    {
        $this->assertSame([7, 3, 1], json_decode((string) AdminSettingsService::getSetting('registration.deadline_alert_days'), true));
    }

    #[Test]
    public function each_threshold_notifies_each_branch_once_and_the_closing_notice_follows_the_end(): void
    {
        $this->runAlerts();                                        // 8 days left: nothing due
        $this->assertCount(0, $this->notices());

        Carbon::setTestNow($this->t0->copy()->addDay());     // 7 days left
        $this->runAlerts();
        $this->assertCount(2, $this->notices(), 'one notice per active branch');
        $this->assertSame([(int) $this->branchA->id, (int) $this->branchB->id], $this->notices()->pluck('branch_id')->map(fn ($v) => (int) $v)->sort()->values()->all());

        Carbon::setTestNow($this->t0->copy()->addDays(5));   // 3 days left
        $this->runAlerts();
        $this->assertCount(4, $this->notices());

        Carbon::setTestNow($this->t0->copy()->addDays(7));   // 1 day left
        $this->runAlerts();
        $this->assertCount(6, $this->notices());

        Carbon::setTestNow($this->t0->copy()->addDays(8));   // closed
        $this->runAlerts();
        $this->assertCount(8, $this->notices());
        $close = $this->notices()->last();
        $this->assertStringContainsString('أُغلقت', $close->body, 'the closing notice says the system is closed');
        $this->assertStringContainsString('مدير المعهد يتحمل المسؤولية', $close->body, 'FR-032: the institute director bears the responsibility');
    }

    #[Test]
    public function a_second_run_at_the_same_time_sends_nothing(): void
    {
        Carbon::setTestNow($this->t0->copy()->addDay());
        $this->runAlerts();
        $this->runAlerts();
        $this->runAlerts(['--dry-run' => true]);

        $this->assertCount(2, $this->notices(), 'no duplicate for the same window, branch and threshold');
        $this->assertCount(2, $this->sentRows());
    }

    #[Test]
    public function a_dry_run_lists_what_would_be_sent_and_writes_nothing(): void
    {
        Carbon::setTestNow($this->t0->copy()->addDay());
        $this->artisan('windows:send-deadline-alerts', ['--dry-run' => true])->expectsOutputToContain('DRY RUN')->assertExitCode(0);

        $this->assertCount(0, $this->notices());
        $this->assertSame(0, DB::table('deadline_alerts')->count());
    }

    #[Test]
    public function a_late_scheduler_resume_sends_one_notice_and_marks_the_older_threshold_skipped(): void
    {
        // 1.5 days before the end: the due threshold is 3; the 7-day threshold was crossed and must never be sent later.
        Carbon::setTestNow($this->t0->copy()->addDays(6)->addHours(12));
        $this->runAlerts();

        $this->assertCount(2, $this->notices(), 'one notice per branch, not one per crossed threshold');
        $this->assertSame(2, DB::table('deadline_alerts')->where('status', 'SENT')->where('threshold_days', 3)->count());
        $this->assertSame(2, DB::table('deadline_alerts')->where('status', 'SKIPPED')->where('threshold_days', 7)->count());
    }

    #[Test]
    public function an_extension_of_one_branch_re_arms_its_alerts_only(): void
    {
        Carbon::setTestNow($this->t0->copy()->addDays(7));   // both branches: the 1-day notice (end = T0+8)
        $this->runAlerts();
        $this->assertCount(2, $this->notices());

        // Branch A is granted an extension to T0+10 after its 1-day notice.
        OperationalWindowException::create([
            'window_id' => $this->window->id, 'branch_id' => $this->branchA->id,
            'granted_by' => $this->gm->id, 'extended_until' => $this->t0->copy()->addDays(10), 'reason' => 'تمديد استثنائي للفرع',
        ]);

        Carbon::setTestNow($this->t0->copy()->addDays(9));   // A: 1 day left on the new end; B: closed
        $this->runAlerts();

        $after = $this->notices();
        $this->assertCount(4, $after);
        $this->assertSame(2, $after->where('branch_id', $this->branchA->id)->count(), 'A gets its re-armed 1-day notice');
        $this->assertSame(2, $after->where('branch_id', $this->branchB->id)->count(), 'B gets only its closing notice');
    }

    #[Test]
    public function disabled_and_undated_windows_are_silent(): void
    {
        $this->windowEndingAt($this->t0->copy()->addDays(8), false);   // disabled
        Carbon::setTestNow($this->t0->copy()->addDay());
        $this->runAlerts();
        $this->assertCount(0, $this->notices());

        $when = $this->t0->copy()->addDay();
        $this->windowEndingAt($when, true, $when);                     // start == end: undated
        Carbon::setTestNow($this->t0->copy()->addDays(2));
        $this->runAlerts();
        $this->assertCount(0, $this->notices(), 'an undated window never produces an alert');
    }

    #[Test]
    public function the_thresholds_and_the_switch_are_editable_and_apply_to_later_alerts(): void
    {
        $this->actingAs($this->gm)->putJson('/api/v1/settings/deadline-alerts', ['enabled' => true, 'days' => [5]])->assertOk();

        Carbon::setTestNow($this->t0->copy()->addDays(3));   // 5 days left
        $this->runAlerts();
        $this->assertCount(2, $this->notices());
        $this->assertSame([5], $this->sentRows()->pluck('threshold_days')->unique()->values()->all());

        $this->actingAs($this->gm)->putJson('/api/v1/settings/deadline-alerts', ['enabled' => false, 'days' => [5]])->assertOk();
        Carbon::setTestNow($this->t0->copy()->addDays(7));
        $this->runAlerts();
        $this->assertCount(2, $this->notices(), 'a disabled switch sends nothing');
    }

    #[Test]
    public function a_level_one_registration_after_the_window_closed_is_routed_to_late_registration(): void
    {
        // T075 / US5.4: a closed REGISTRATION window routes a level-1 registration to LATE_REGISTRATION (never a silent refusal).
        $this->setRegistrationWindow('closed');
        $this->actingAs($this->managerA)->postJson('/api/v1/students', $this->registrationPayload([], $this->branchA->id))
            ->assertStatus(409)->assertJsonPath('reasons.0.type', 'LATE_REGISTRATION');
    }

    #[Test]
    public function a_window_that_closed_long_ago_gets_no_closing_notice(): void
    {
        // History, not news: the first run after the release must not announce every old window still flagged active.
        Carbon::setTestNow($this->t0->copy()->addDays(8 + 10));
        $this->runAlerts();
        $this->assertCount(0, $this->notices());
    }
}
