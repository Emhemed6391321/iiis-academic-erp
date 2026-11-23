<?php

namespace Tests\Feature\Rollover;

use App\Domain\Rules\Validation\PolicyShapeValidator;
use App\Models\StudentEnrollment;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\Fingerprint;

/**
 * T107/T108 (FR-029, N-2, M-20): the Intisab follow-up the rollover writes is PROVISIONAL; the branch confirms it within the number of
 * days the YEAR POLICY sets (enrollment_changes.intisab_renewal_days, 10 here as test data only); afterwards the daily command moves
 * the unconfirmed ones to DISCONTINUED through the ledger. Never deleted, idempotent, branch-isolated, legacy student columns untouched (M-19).
 */
class IntisabRenewalTest extends RolloverTestCase
{
    protected function withRepeatLimit(array $raw): array
    {
        $raw = parent::withRepeatLimit($raw);
        $raw['policy']['enrollment_changes'] = ['suspension_window_days' => null, 'intisab_renewal_days' => 10];

        return $raw;
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    /** M-23: the deadline counts from the start of the TARGET year's REGISTRATION period (test data: a real period row, never a default in code). */
    private function registrationStarts(\Illuminate\Support\Carbon $start, ?int $yearId = null): void
    {
        $yearId ??= $this->yearBId;
        \App\Models\OperationalWindow::provisionPeriodsForYear($yearId);
        \App\Models\OperationalWindow::where('academic_year_id', $yearId)->where('period_key', 'REGISTRATION')
            ->update(['start_at' => $start, 'end_at' => $start->copy()->addDays(60), 'is_active' => true]);
    }

    /** Rolls one Intisab and one Regular student of branch A (and an Intisab of branch B) into year B. @return array{intisab: StudentEnrollment, regular: StudentEnrollment, foreign: StudentEnrollment} */
    private function rolled(?\Illuminate\Support\Carbon $registrationStart = null): array
    {
        // day counts use the institute clock (Africa/Tripoli, UTC+2): pin the test clock to midday so UTC and Tripoli share the date
        if (! \Illuminate\Support\Carbon::hasTestNow()) {
            \Illuminate\Support\Carbon::setTestNow(now()->setTime(12, 0));
        }
        $this->registrationStarts($registrationStart ?? now()->startOfDay());
        $i = $this->enrolled('PROMOTED', 1, 'INTISAB');
        $r = $this->enrolled('PROMOTED', 1, 'REGULAR');
        $f = $this->enrolled('PROMOTED', 1, 'INTISAB', $this->branchB);
        $this->release($this->branchA);
        $this->release($this->branchB);
        $this->finish($this->startRun($this->plan($this->branchA)));
        $this->finish($this->startRun($this->plan($this->branchB)));

        return ['intisab' => $this->next($i), 'regular' => $this->next($r), 'foreign' => $this->next($f)];
    }

    private function next(StudentEnrollment $source): StudentEnrollment
    {
        return StudentEnrollment::withoutGlobalScopes()->where('previous_enrollment_id', $source->id)->firstOrFail();
    }

    private ?\App\Models\User $manager = null;

    private function bm(): \App\Models\User
    {
        return $this->manager ??= $this->resultsUser('branch_manager', $this->branchA);
    }

    public function test_the_rollover_writes_the_intisab_followup_as_provisional_and_the_regular_one_as_enrolled(): void
    {
        $w = $this->rolled();

        $this->assertSame('PROVISIONAL', $w['intisab']->annual_status);
        $this->assertSame('ENROLLED', $w['regular']->annual_status);
        $this->assertFalse(StudentEnrollment::query()->where('academic_year_id', $this->yearBId)->active()->whereKey($w['intisab']->id)->exists(), 'not on the active roster');
    }

    public function test_the_branch_confirms_inside_the_window_through_the_ledger_with_audit_and_without_touching_students(): void
    {
        $w = $this->rolled();
        $before = Fingerprint::take(['students']);
        $beforeRow = collect((array) DB::table('student_enrollments')->find($w['intisab']->id))->except(['annual_status', 'status_changed_at', 'updated_at'])->all();

        $this->actingAs($this->bm())->postJson("/api/v1/rollover/intisab/{$w['intisab']->id}/confirm")->assertOk()->assertJsonPath('data.annual_status', 'ENROLLED');

        $this->assertSame('ENROLLED', $w['intisab']->fresh()->annual_status);
        $this->assertSame($beforeRow, collect((array) DB::table('student_enrollments')->find($w['intisab']->id))->except(['annual_status', 'status_changed_at', 'updated_at'])->all(), 'only the status moved');
        $this->assertSame([], Fingerprint::diff($before, Fingerprint::take(['students'])), 'the legacy student columns are not touched (M-19)');
        $this->assertDatabaseHas('enrollment_status_changes', ['enrollment_id' => $w['intisab']->id, 'from_status' => 'PROVISIONAL', 'to_status' => 'ENROLLED']);
        $audit = DB::table('system_audit_trails')->where('event_type', 'ENROLLMENT_STATUS_CHANGED')->where('entity_id', $w['intisab']->id)->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame($this->bm()->id, (int) $audit->user_id);
        $this->assertNotEmpty($audit->reason);
        $this->actingAs($this->bm())->postJson("/api/v1/rollover/intisab/{$w['intisab']->id}/confirm")->assertStatus(409);   // already confirmed
    }

    public function test_bulk_confirm_handles_each_row_on_its_own(): void
    {
        $w = $this->rolled();

        $res = $this->actingAs($this->bm())->postJson('/api/v1/rollover/intisab/confirm', ['ids' => [$w['intisab']->id, $w['foreign']->id, $w['regular']->id]])->assertOk();

        $this->assertSame([$w['intisab']->id], $res->json('data.confirmed'));
        $this->assertCount(2, $res->json('data.failed'));
        $this->assertSame('PROVISIONAL', $w['foreign']->fresh()->annual_status, 'a foreign branch row is never confirmed');
    }

    public function test_confirming_after_the_window_is_refused(): void
    {
        $w = $this->rolled();
        \Illuminate\Support\Carbon::setTestNow(now()->addDays(11));

        $this->actingAs($this->bm())->postJson("/api/v1/rollover/intisab/{$w['intisab']->id}/confirm")->assertStatus(409);

        $this->assertSame('PROVISIONAL', $w['intisab']->fresh()->annual_status);
    }

    public function test_the_pending_list_shows_a_branch_its_own_and_hq_all_with_days_remaining(): void
    {
        $w = $this->rolled();
        \Illuminate\Support\Carbon::setTestNow(now()->addDays(4));

        $own = $this->actingAs($this->bm())->getJson('/api/v1/rollover/intisab/pending')->assertOk();
        $this->assertSame([$w['intisab']->id], array_column($own->json('data.rows'), 'enrollment_id'));
        $this->assertSame(6, $own->json('data.rows.0.days_remaining'));
        $this->assertFalse($own->json('data.rows.0.expired'));
        $this->assertSame([], $own->json('data.unconfigured_years'));

        $hq = $this->actingAs($this->director())->getJson('/api/v1/rollover/intisab/pending')->assertOk();
        $this->assertEqualsCanonicalizing([$w['intisab']->id, $w['foreign']->id], array_column($hq->json('data.rows'), 'enrollment_id'));
    }

    public function test_isolation_permission_and_module_switch(): void
    {
        $w = $this->rolled();
        $other = $this->resultsUser('branch_manager', $this->branchB);

        $this->actingAs($other)->postJson("/api/v1/rollover/intisab/{$w['intisab']->id}/confirm")->assertNotFound();
        $this->assertSame('PROVISIONAL', $w['intisab']->fresh()->annual_status);

        $blank = $this->userWithPermissions(['marks.view'], $this->branchA);
        $this->actingAs($blank)->postJson("/api/v1/rollover/intisab/{$w['intisab']->id}/confirm")->assertForbidden();
        $this->actingAs($blank)->postJson('/api/v1/rollover/intisab/confirm', ['ids' => [$w['intisab']->id]])->assertForbidden();
        $this->actingAs($blank)->getJson('/api/v1/rollover/intisab/pending')->assertForbidden();
        // M-24: the HQ director confirms through enrollment_changes.decide (see the HQ tests below); a global user without it may not
        $hqBlank = $this->userWithPermissions(['marks.view'], null, 'GLOBAL_SCOPE');
        $this->actingAs($hqBlank)->postJson("/api/v1/rollover/intisab/{$w['intisab']->id}/confirm")->assertForbidden();

        FeatureSwitch::set('results_rollover', false);
        $this->actingAs($this->bm())->postJson("/api/v1/rollover/intisab/{$w['intisab']->id}/confirm")->assertStatus(423);
        $this->actingAs($this->bm())->getJson('/api/v1/rollover/intisab/pending')->assertStatus(423);
    }

    public function test_after_the_window_the_command_discontinues_only_the_unconfirmed_through_the_ledger(): void
    {
        $w = $this->rolled();
        $this->actingAs($this->bm())->postJson("/api/v1/rollover/intisab/{$w['intisab']->id}/confirm")->assertOk();
        $enrollmentsBefore = DB::table('student_enrollments')->count();
        $studentsBefore = Fingerprint::take(['students']);

        \Illuminate\Support\Carbon::setTestNow(now()->addDays(10));      // the last day of the window: nothing yet
        $this->assertSame(0, Artisan::call('results:close-intisab-renewals'));
        $this->assertSame('PROVISIONAL', $w['foreign']->fresh()->annual_status);

        \Illuminate\Support\Carbon::setTestNow(now()->addDays(1));
        $this->assertSame(0, Artisan::call('results:close-intisab-renewals', ['--dry-run' => true]));
        $this->assertSame('PROVISIONAL', $w['foreign']->fresh()->annual_status, 'dry run writes nothing');

        Artisan::call('results:close-intisab-renewals');

        $this->assertSame('DISCONTINUED', $w['foreign']->fresh()->annual_status);
        $this->assertSame('ENROLLED', $w['intisab']->fresh()->annual_status, 'the confirmed one stays');
        $this->assertSame('ENROLLED', $w['regular']->fresh()->annual_status, 'Regular students are unaffected');
        $this->assertSame($enrollmentsBefore, DB::table('student_enrollments')->count(), 'nothing is deleted');
        $this->assertSame([], Fingerprint::diff($studentsBefore, Fingerprint::take(['students'])));
        $this->assertDatabaseHas('enrollment_status_changes', ['enrollment_id' => $w['foreign']->id, 'from_status' => 'PROVISIONAL', 'to_status' => 'DISCONTINUED']);
        $audit = DB::table('system_audit_trails')->where('event_type', 'ENROLLMENT_STATUS_CHANGED')->where('entity_id', $w['foreign']->id)->latest('id')->first();
        $this->assertStringContainsString('لم يُؤكَّد تجديد قيد المنتسب', (string) $audit->reason);

        $once = Fingerprint::take(['student_enrollments', 'system_audit_trails', 'students']);
        Artisan::call('results:close-intisab-renewals');
        $this->assertSame([], Fingerprint::diff($once, Fingerprint::take(['student_enrollments', 'system_audit_trails', 'students'])), 'a second run changes nothing');
    }

    public function test_the_deadline_counts_from_the_registration_period_start_not_from_the_followup_creation(): void
    {
        $w = $this->rolled(now()->subDays(5)->startOfDay());   // registration opened 5 days ago, window 10 days -> last day = today + 5
        $list = $this->actingAs($this->bm())->getJson('/api/v1/rollover/intisab/pending')->assertOk();
        $this->assertSame(now()->addDays(5)->format('Y-m-d'), $list->json('data.rows.0.deadline'));
        $this->assertSame(5, $list->json('data.rows.0.days_remaining'));

        \Illuminate\Support\Carbon::setTestNow(now()->addDays(5));    // last day: still allowed
        $this->actingAs($this->bm())->postJson("/api/v1/rollover/intisab/{$w['intisab']->id}/confirm")->assertOk();

        \Illuminate\Support\Carbon::setTestNow(now()->addDays(1));    // the follow-up is only 6 days old, yet the window is over
        $this->assertSame(0, Artisan::call('results:close-intisab-renewals'));
        $this->assertSame('DISCONTINUED', $w['foreign']->fresh()->annual_status);
        $this->actingAs($this->resultsUser('branch_manager', $this->branchB))->postJson("/api/v1/rollover/intisab/{$w['foreign']->id}/confirm")->assertStatus(409);
    }

    public function test_one_deadline_for_every_branch_even_with_a_branch_extension_on_the_registration_period(): void
    {
        $w = $this->rolled();
        $window = \App\Models\OperationalWindow::forPeriod($this->yearBId, 'REGISTRATION');
        \App\Models\OperationalWindowException::forceCreate(['window_id' => $window->id, 'branch_id' => $this->branchB->id, 'extended_until' => now()->addDays(90), 'granted_by' => $this->director()->id, 'reason' => 'تمديد اختبار']);

        $hq = $this->actingAs($this->director())->getJson('/api/v1/rollover/intisab/pending')->assertOk();
        $this->assertCount(2, $hq->json('data.rows'));
        $this->assertCount(1, array_unique(array_column($hq->json('data.rows'), 'deadline')));
    }

    public function test_without_a_registration_start_nothing_expires_and_the_list_names_what_is_missing(): void
    {
        $w = $this->rolled();
        \App\Models\OperationalWindow::where('academic_year_id', $this->yearBId)->where('period_key', 'REGISTRATION')->delete();
        $before = Fingerprint::take(['student_enrollments', 'system_audit_trails']);

        \Illuminate\Support\Carbon::setTestNow(now()->addYears(2));
        Artisan::call('results:close-intisab-renewals');
        $this->assertSame([], Fingerprint::diff($before, Fingerprint::take(['student_enrollments', 'system_audit_trails'])));

        $list = $this->actingAs($this->bm())->getJson('/api/v1/rollover/intisab/pending')->assertOk();
        $this->assertNull($list->json('data.rows.0.deadline'));
        $this->assertNotEmpty($list->json('data.unconfigured_years'));
        $this->assertStringContainsString('تاريخ بداية فترة التسجيل', $list->json('data.warnings.0.message'));
        $this->assertStringNotContainsString('عدد أيام', $list->json('data.warnings.0.message'));
        $this->actingAs($this->bm())->get('/rollover')->assertOk()->assertSee('تاريخ بداية فترة التسجيل');
    }

    public function test_an_unset_placeholder_registration_period_counts_as_no_start_date(): void
    {
        $w = $this->rolled();
        \App\Models\OperationalWindow::where('academic_year_id', $this->yearBId)->where('period_key', 'REGISTRATION')
            ->update(['start_at' => now(), 'end_at' => now(), 'is_active' => false]);   // what provisionPeriodsForYear writes

        $list = $this->actingAs($this->bm())->getJson('/api/v1/rollover/intisab/pending')->assertOk();

        $this->assertNull($list->json('data.rows.0.deadline'));
        $this->assertStringContainsString('تاريخ بداية فترة التسجيل', $list->json('data.warnings.0.message'));
    }

    public function test_hq_director_and_super_admin_confirm_any_branch_while_branch_users_stay_isolated(): void
    {
        $w = $this->rolled();

        $this->actingAs($this->director())->postJson("/api/v1/rollover/intisab/{$w['foreign']->id}/confirm")->assertOk()->assertJsonPath('data.annual_status', 'ENROLLED');
        $audit = DB::table('system_audit_trails')->where('event_type', 'ENROLLMENT_STATUS_CHANGED')->where('entity_id', $w['foreign']->id)->latest('id')->first();
        $this->assertSame($this->director()->id, (int) $audit->user_id);

        $this->actingAs($this->superAdmin())->postJson('/api/v1/rollover/intisab/confirm', ['ids' => [$w['intisab']->id, $w['regular']->id]])->assertOk()
            ->assertJsonPath('data.confirmed', [$w['intisab']->id]);
        $this->assertSame('ENROLLED', $w['intisab']->fresh()->annual_status);
        $this->actingAs($this->director())->get('/rollover')->assertOk();
    }

    public function test_a_branch_user_holding_decide_is_still_limited_to_their_own_branch(): void
    {
        $w = $this->rolled();
        $branchDecider = $this->userWithPermissions(['enrollment_changes.decide'], $this->branchA);

        $this->actingAs($branchDecider)->postJson("/api/v1/rollover/intisab/{$w['foreign']->id}/confirm")->assertNotFound();
        $this->actingAs($branchDecider)->postJson("/api/v1/rollover/intisab/{$w['intisab']->id}/confirm")->assertOk();
        $this->assertSame('PROVISIONAL', $w['foreign']->fresh()->annual_status);
    }

    public function test_the_rollover_page_lists_the_pending_renewals_in_arabic(): void
    {
        $w = $this->rolled();

        $this->actingAs($this->bm())->get('/rollover')->assertOk()
            ->assertSee('تجديد قيد المنتسبين المؤقت')->assertSee('تأكيد تجديد المحدَّدين')
            ->assertSee(trim(\App\Models\Student::withoutGlobalScopes()->find($w['intisab']->student_id)->full_name))
            ->assertDontSee(trim(\App\Models\Student::withoutGlobalScopes()->find($w['foreign']->student_id)->full_name));
    }

    public function test_the_command_is_scheduled_daily(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'results:close-intisab-renewals'));

        $this->assertCount(1, $events);
        $this->assertSame('30 7 * * *', $events->first()->expression);
    }

    public function test_the_policy_validator_accepts_null_or_a_positive_count_only(): void
    {
        $base = json_decode((string) file_get_contents(base_path('tests/Fixtures/academic/rulesets/y2018_plus.json')), true)['policy'];
        $codes = function (mixed $value) use ($base): array {
            $p = $base;
            $p['enrollment_changes']['intisab_renewal_days'] = $value;

            return array_map(fn ($v) => $v->path, (new PolicyShapeValidator)->validate($p));
        };

        $this->assertSame([], $codes(null));
        $this->assertSame([], $codes(30));
        $this->assertContains('enrollment_changes.intisab_renewal_days', $codes(0));
        $this->assertContains('enrollment_changes.intisab_renewal_days', $codes(-3));
        $this->assertContains('enrollment_changes.intisab_renewal_days', $codes('ten'));
    }
}
