<?php

namespace Tests\Feature\Rollover;

use App\Models\StudentEnrollment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\Fingerprint;

/**
 * M-20: a year whose policy sets no renewal window never expires anything (no default in code); the pending list warns, and the
 * branch can still confirm whenever it likes.
 */
class IntisabRenewalUnconfiguredTest extends RolloverTestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_without_a_configured_window_nothing_auto_expires_and_the_list_warns(): void
    {
        $i = $this->enrolled('PROMOTED', 1, 'INTISAB');
        $this->release($this->branchA);
        $this->finish($this->startRun($this->plan()));
        $next = StudentEnrollment::withoutGlobalScopes()->where('previous_enrollment_id', $i->id)->firstOrFail();
        $before = Fingerprint::take(['student_enrollments', 'system_audit_trails', 'students']);

        Carbon::setTestNow(now()->addYears(2));
        Artisan::call('results:close-intisab-renewals');

        $this->assertSame([], Fingerprint::diff($before, Fingerprint::take(['student_enrollments', 'system_audit_trails', 'students'])));
        $this->assertSame('PROVISIONAL', $next->fresh()->annual_status);

        $bm = $this->resultsUser('branch_manager', $this->branchA);
        $list = $this->actingAs($bm)->getJson('/api/v1/rollover/intisab/pending')->assertOk();
        $this->assertCount(1, $list->json('data.rows'));
        $this->assertNull($list->json('data.rows.0.days_remaining'));
        $this->assertNotEmpty($list->json('data.unconfigured_years'));

        $this->actingAs($bm)->postJson("/api/v1/rollover/intisab/{$next->id}/confirm")->assertOk();
        $this->assertSame('ENROLLED', $next->fresh()->annual_status);
        $this->assertSame(1, DB::table('enrollment_status_changes')->where('enrollment_id', $next->id)->count());
    }
}
