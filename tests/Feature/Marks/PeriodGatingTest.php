<?php

namespace Tests\Feature\Marks;

use App\Models\Marks\Mark;
use App\Models\Marks\MarkSheet;
use App\Models\OperationalWindow;
use App\Services\Marks\MarksPeriodGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

/** T077: entry happens only inside an open period (US7.1, US7.2, SC-002, FR-023). */
class PeriodGatingTest extends MarksTestCase
{
    use BuildsCentralSheets;
    use BuildsEntryModes;
    use BuildsSheets;

    /** @return array<string, array{0: string, 1: int, 2: int}> period key => [key, level, subject official code] */
    public static function entryPeriods(): array
    {
        return [
            'S1_COURSEWORK' => ['S1_COURSEWORK', 1, 1101],
            'S1_EXAM' => ['S1_EXAM', 1, 1101],
            'S2_COURSEWORK' => ['S2_COURSEWORK', 1, 1101],
            'S2_EXAM' => ['S2_EXAM', 1, 1101],
            'SECOND_ROUND' => ['SECOND_ROUND', 1, 1101],
            'P1_COURSEWORK' => ['P1_COURSEWORK', 3, 3101],
            'P2_COURSEWORK' => ['P2_COURSEWORK', 3, 3101],
            'DIPLOMA_FINAL' => ['DIPLOMA_FINAL', 3, 3101],
            'SECOND_ROUND_DIPLOMA' => ['SECOND_ROUND_DIPLOMA', 3, 3101],
        ];
    }

    private function actorFor(string $period)
    {
        return str_contains($period, 'DIPLOMA') ? $this->hqExamsDirector() : $this->branchUser('branch_manager');
    }

    private function payloadFor(string $period, int $level, int $code): array
    {
        $extra = str_contains($period, 'DIPLOMA') ? ['branch_id' => $this->branchA->id] : [];

        return $this->sheetPayload($period, $level, $code, $extra);
    }

    #[DataProvider('entryPeriods')]
    public function test_creating_a_sheet_in_a_closed_period_is_422_and_shows_the_end_date(string $period, int $level, int $code): void
    {
        $this->readyMarks([]);
        $this->enrollmentFor($this->branchA, 'REGULAR', $level);
        $window = $this->openPeriod($period, null, false);

        $response = $this->createSheet($this->actorFor($period), $this->payloadFor($period, $level, $code));

        $response->assertStatus(422)->assertJson(['success' => false, 'code' => 'period_closed', 'errors' => ['period_key' => $period, 'reason_code' => 'CLOSED']]);
        $this->assertStringContainsString($window->end_at->format('Y-m-d'), $response->json('message'), 'the message names the end date');
        $this->assertNotNull($response->json('errors.until'));
        $this->assertSame(0, MarkSheet::withoutGlobalScopes()->count());
    }

    #[DataProvider('entryPeriods')]
    public function test_inside_the_window_every_period_opens_a_sheet(string $period, int $level, int $code): void
    {
        $this->readyMarks([$period]);
        $this->enrollmentFor($this->branchA, 'REGULAR', $level);

        $this->createSheet($this->actorFor($period), $this->payloadFor($period, $level, $code))->assertStatus(201);
    }

    public function test_all_twelve_period_keys_are_judged_by_the_gate_and_no_assessment_period_symbol_exists(): void
    {
        $this->readyMarks([]);
        $gate = app(MarksPeriodGate::class);
        foreach (OperationalWindow::PERIOD_KEYS as $key) {
            $this->openPeriod($key, null, false);
            $this->assertFalse($gate->isOpen($key, $this->branchA->id, $this->yearId, 1), "{$key} closed");
            $this->openPeriod($key);
            $this->assertTrue($gate->isOpen($key, $this->branchA->id, $this->yearId, 1), "{$key} open");
        }
        $this->assertCount(12, OperationalWindow::PERIOD_KEYS);

        $this->assertFalse(class_exists('App\Models\AssessmentPeriod'));
        foreach ([app_path('Services/Marks'), app_path('Models/Marks'), app_path('Http/Controllers/Api/Marks')] as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() === 'php') {
                    $this->assertDoesNotMatchRegularExpression('/(class|new)\s+AssessmentPeriod|AssessmentPeriod::/', file_get_contents($file->getPathname()), $file->getPathname());
                }
            }
        }
    }

    public function test_a_branch_extension_opens_only_that_branch(): void
    {
        $this->readyMarks([]);
        $this->openPeriodForBranchAOnly('S1_EXAM');
        $this->enrollmentFor($this->branchA);
        $this->enrollmentFor($this->branchB);

        $this->createSheet($this->branchUser('branch_manager'), $this->sheetPayload('S1_EXAM'))->assertStatus(201);
        $this->createSheet($this->otherBranchManager(), $this->sheetPayload('S1_EXAM'))->assertStatus(422)->assertJson(['code' => 'period_closed']);
    }

    public function test_save_and_approval_after_the_window_closes_are_blocked_and_change_nothing(): void
    {
        [$user, , $one] = $this->entryWorld(2);
        $cells = array_map(fn ($m) => ['mark_id' => $m['mark_id'], 'value' => 10, 'expected_version' => $m['version']], $this->markRows($one));
        $this->saveSheet($user, $one, $cells)->assertOk();
        $this->openPeriod('S1_EXAM', null, false);

        $rows = $this->markRows($one);
        $audit = DB::table('system_audit_trails')->count();
        $this->saveSheet($user, $one, [['mark_id' => $rows[0]['mark_id'], 'value' => 12, 'expected_version' => $rows[0]['version']]])
            ->assertStatus(422)->assertJson(['code' => 'period_closed']);
        $fresh = MarkSheet::withoutGlobalScopes()->find($one->id);
        $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$one->id}/approve-branch", ['version' => $fresh->version])
            ->assertStatus(422)->assertJson(['code' => 'period_closed']);

        $this->assertSame('10.00', Mark::withoutGlobalScopes()->find($rows[0]['mark_id'])->raw_value);
        $this->assertSame('draft', MarkSheet::withoutGlobalScopes()->find($one->id)->status);
        $this->assertSame($audit, DB::table('system_audit_trails')->count());
    }

    public function test_the_branch_extension_keeps_save_and_approval_working_for_that_branch(): void
    {
        [$user, , $one] = $this->entryWorld(1);
        $this->openPeriodForBranchAOnly('S1_EXAM');
        $cells = array_map(fn ($m) => ['mark_id' => $m['mark_id'], 'value' => 10, 'expected_version' => $m['version']], $this->markRows($one));

        $this->saveSheet($user, $one, $cells)->assertOk();
        $v = MarkSheet::withoutGlobalScopes()->find($one->id)->version;
        $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$one->id}/approve-branch", ['version' => $v])->assertOk();
    }

    public function test_a_super_admin_override_is_audited_for_create_save_and_approve(): void
    {
        $this->readyMarks([]);
        $this->enrollmentFor($this->branchA);
        $this->openPeriod('S1_EXAM', null, false);
        $admin = $this->superAdmin();
        $count = fn () => DB::table('system_audit_trails')->where('event_type', 'PERIOD_OVERRIDE_USED')->count();

        $sheet = $this->sheetFor($admin, $this->sheetPayload('S1_EXAM', 1, 1101, ['branch_id' => $this->branchA->id]));
        $this->assertSame(1, $count(), 'create');

        $cells = array_map(fn ($m) => ['mark_id' => $m['mark_id'], 'value' => 10, 'expected_version' => $m['version']], $this->markRows($sheet));
        $this->actingAs($admin)->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", ['batch_uuid' => (string) Str::uuid(), 'cells' => $cells])->assertOk();
        $this->assertSame(2, $count(), 'save');

        $v = MarkSheet::withoutGlobalScopes()->find($sheet->id)->version;
        $this->actingAs($admin)->postJson("/api/v1/marks/sheets/{$sheet->id}/approve-branch", ['version' => $v])->assertOk();
        $this->assertSame(3, $count(), 'approve');
    }

    public function test_an_open_period_writes_no_override_entry_even_for_a_super_admin(): void
    {
        $this->readyMarks(['S1_EXAM']);
        $this->enrollmentFor($this->branchA);
        $this->sheetFor($this->superAdmin(), $this->sheetPayload('S1_EXAM', 1, 1101, ['branch_id' => $this->branchA->id]));

        $this->assertSame(0, DB::table('system_audit_trails')->where('event_type', 'PERIOD_OVERRIDE_USED')->count());
    }

    public function test_central_approval_is_not_bound_by_the_branch_window(): void
    {
        $sheet = $this->approvedSheet('S2_EXAM');
        $this->openPeriod('S2_EXAM', null, false);

        $this->actingAs($this->hq())->postJson("/api/v1/marks/central/sheets/{$sheet->id}/approve", ['version' => $this->sheetNow($sheet)->version])->assertOk();
        $this->assertSame('central_approved', $this->sheetNow($sheet)->status);
    }

    public function test_the_sheet_view_exposes_window_closes_at(): void
    {
        [$user, , $one] = $this->entryWorld(1);
        $window = OperationalWindow::where('academic_year_id', $this->yearId)->where('period_key', 'S1_EXAM')->firstOrFail();

        $data = $this->actingAs($user)->getJson("/api/v1/marks/sheets/{$one->id}")->assertOk()->json('data');
        $this->assertSame($window->end_at->toIso8601String(), \Carbon\Carbon::parse($data['window_closes_at'])->toIso8601String());

        $this->openPeriod('S1_EXAM', null, false);
        $closed = $this->actingAs($user)->getJson("/api/v1/marks/sheets/{$one->id}")->assertOk()->json('data');
        $this->assertFalse($closed['period']['open']);
        $this->assertNotNull($closed['window_closes_at'], 'a closed period still shows when it ended');
    }

    public function test_the_sheet_page_carries_the_period_banner_and_countdown(): void
    {
        [$user, , $one] = $this->entryWorld(1);

        $this->actingAs($user)->get("/marks/sheets/{$one->id}")->assertOk()
            ->assertSee('id="period-banner"', false)->assertSee('countdownText()', false)->assertSee('windowClosesAt', false);
    }
}
