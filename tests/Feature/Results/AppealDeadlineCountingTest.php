<?php

namespace Tests\Feature\Results;

use App\Exceptions\Results\ResultsException;
use App\Models\Results\ResultRelease;
use App\Models\RuleSetVersion;
use App\Services\Results\AppealDeadlineCalculator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * T049 (C-3): `appeals.day_counting` of the YEAR policy decides the appeal deadline. Announcement on Sunday 2030-03-03,
 * 3 days: ANNOUNCEMENT_IS_DAY_1 -> 3 Mar + 2 = Tue 5 Mar; NEXT_DAY -> Wed 6 Mar; WORKING_DAYS skip the weekend setting and
 * the year's official holidays. Nothing is hard-coded: an unknown mode refuses.
 */
class AppealDeadlineCountingTest extends ResultsTestCase
{
    private static int $seq = 2040;

    private function announceWith(string $mode, int $days = 3, string $now = '2030-03-03 10:00:00'): ResultRelease
    {
        $from = self::$seq++;
        $yearId = $this->yearWithPolicy("{$from}-" . ($from + 1), function (array $raw) use ($mode, $days): array {
            $raw['policy']['appeals'] = ['max_subjects' => 3, 'deadline_days' => $days, 'failed_only' => true, 'day_counting' => $mode];

            return $raw;
        });
        $version = RuleSetVersion::query()->whereHas('ruleSet', fn ($q) => $q->where('academic_year_id', $yearId))->firstOrFail();
        $release = ResultRelease::withoutGlobalScopes()->create([
            'branch_id' => $this->branchA->id, 'academic_year_id' => $yearId, 'round' => 'FIRST', 'state' => 'CENTRAL_APPROVED',
            'central_approved_at' => now(), 'rule_set_version_id' => $version->id,
        ]);
        $this->openResultsModule();
        Carbon::setTestNow(Carbon::parse($now));
        $this->actingAs($this->resultsUser('branch_manager', $this->branchA))->postJson("/api/v1/releases/{$release->id}/announce")->assertOk();
        Carbon::setTestNow();

        return $release->fresh();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_announcement_is_day_one(): void
    {
        $r = $this->announceWith('ANNOUNCEMENT_IS_DAY_1');
        $this->assertSame('2030-03-05 23:59:59', $r->appeal_deadline_at->format('Y-m-d H:i:s'));
        $this->assertSame(3, (int) $r->appeal_days_snapshot);
        $this->assertSame(3, (int) $r->appeal_max_subjects_snapshot);
    }

    public function test_next_day_starts_counting_tomorrow(): void
    {
        $this->assertSame('2030-03-06 23:59:59', $this->announceWith('NEXT_DAY')->appeal_deadline_at->format('Y-m-d H:i:s'));
    }

    public function test_working_days_skip_the_weekend(): void
    {
        // announced Wed 2030-03-06: Thu 7 = 1, Fri 8 / Sat 9 skipped, Sun 10 = 2, Mon 11 = 3
        $r = $this->announceWith('WORKING_DAYS', 3, '2030-03-06 10:00:00');
        $this->assertSame('2030-03-11 23:59:59', $r->appeal_deadline_at->format('Y-m-d H:i:s'));
    }

    public function test_working_days_also_skip_official_holidays(): void
    {
        $calc = app(AppealDeadlineCalculator::class);
        $this->assertSame(
            '2030-03-12 23:59:59',
            $calc->compute(Carbon::parse('2030-03-06 10:00:00'), 3, 'WORKING_DAYS', ['friday', 'saturday'], ['2030-03-11'])->format('Y-m-d H:i:s'),
            'Mon 11 is a holiday: Sun 10 = 2, Tue 12 = 3'
        );
    }

    public function test_the_three_modes_give_different_deadlines(): void
    {
        $calc = app(AppealDeadlineCalculator::class);
        $at = Carbon::parse('2030-03-03 10:00:00'); // Sunday
        $out = [];
        foreach (['ANNOUNCEMENT_IS_DAY_1', 'NEXT_DAY', 'WORKING_DAYS'] as $mode) {
            $out[$mode] = $calc->compute($at, 3, $mode, ['friday', 'saturday'], [])->format('Y-m-d');
        }
        $this->assertSame(['ANNOUNCEMENT_IS_DAY_1' => '2030-03-05', 'NEXT_DAY' => '2030-03-06', 'WORKING_DAYS' => '2030-03-06'], $out);
        $this->assertSame('2030-03-09', $calc->compute(Carbon::parse('2030-03-06 10:00:00'), 3, 'NEXT_DAY', ['friday', 'saturday'], [])->format('Y-m-d'), 'calendar modes ignore weekends');
        $this->assertSame('2030-03-11', $calc->compute(Carbon::parse('2030-03-06 10:00:00'), 3, 'WORKING_DAYS', ['friday', 'saturday'], [])->format('Y-m-d'));
    }

    public function test_the_weekend_comes_from_the_central_setting(): void
    {
        DB::table('system_central_settings')->updateOrInsert(['setting_key' => 'weekend_days'], ['setting_value' => json_encode(['sunday'])]);
        $r = $this->announceWith('WORKING_DAYS', 2, '2030-03-02 10:00:00'); // Sat 2: Sun 3 skipped -> Mon 4 = 1, Tue 5 = 2
        $this->assertSame('2030-03-05 23:59:59', $r->appeal_deadline_at->format('Y-m-d H:i:s'));
    }

    public function test_an_unknown_mode_refuses_instead_of_guessing(): void
    {
        $this->expectException(ResultsException::class);
        app(AppealDeadlineCalculator::class)->compute(Carbon::parse('2030-03-03'), 3, 'SOMETHING', [], []);
    }

    public function test_the_policy_of_the_release_year_governs_and_the_stored_value_is_shown(): void
    {
        $r = $this->announceWith('ANNOUNCEMENT_IS_DAY_1');
        $manager = $this->resultsUser('branch_manager', $this->branchA);
        $page = $this->actingAs($manager)->get("/releases?year={$r->academic_year_id}&round=FIRST")->assertOk()->getContent();
        $this->assertStringContainsString('2030-03-05', $page);
    }
}
