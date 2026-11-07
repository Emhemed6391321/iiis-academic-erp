<?php

namespace Tests\Feature\Marks;

use App\Contracts\Marks\MarksAuditor;
use App\Exceptions\AuditWriteFailedException;
use App\Services\Audit\AuditRecord;
use App\Services\Marks\LedgerMarksAuditor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * T082 (US8.3, Constitution IV): when the protected audit cannot be written, the business change is rolled back on every
 * write path of feature 004 and the user gets a clear error. Also a static guard: nothing in app/Services/Marks (or the
 * marks controllers) writes the ledger around MarksAuditor.
 */
class AuditFailureRollbackTest extends MarksTestCase
{
    use BuildsCentralSheets;
    use BuildsSeats;
    use BuildsSheets;
    use BuildsUnlockRequests;

    private object $auditor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->auditor = new class(app(LedgerMarksAuditor::class)) implements MarksAuditor {
            public bool $failing = false;

            public function __construct(private readonly LedgerMarksAuditor $real) {}

            public function record(AuditRecord $record): int
            {
                return $this->failing ? throw new AuditWriteFailedException : $this->real->record($record);
            }

            public function recordMany(array $records): array
            {
                return $this->failing ? throw new AuditWriteFailedException : $this->real->recordMany($records);
            }
        };
        $this->app->instance(MarksAuditor::class, $this->auditor);
    }

    /** Everything a write path may touch, as plain arrays (compared before and after the failing action). */
    private function snapshot(): array
    {
        $dump = fn (string $table, string $order = 'id') => DB::table($table)->orderBy($order)->get()->map(fn ($r) => (array) $r)->all();

        return [
            'marks' => $dump('marks'),
            'sheets' => $dump('mark_sheets'),
            'events' => $dump('mark_approval_events'),
            'unlocks' => $dump('unlock_requests'),
            'admin_requests' => $dump('administrative_requests'),
            'decisions' => $dump('administrative_decisions'),
            'seats' => $dump('seat_numbers'),
            'seat_patterns' => $dump('seat_number_patterns'),
            'confidential' => $dump('confidential_numbers'),
            'enrollment_seats' => DB::table('student_enrollments')->orderBy('id')->pluck('seat_number', 'id')->all(),
            'audit_count' => DB::table('system_audit_trails')->count(),
        ];
    }

    /** Runs $action with the audit failing; the response is the clear Arabic error and nothing changed. */
    private function assertRollsBack(callable $action): void
    {
        $before = $this->snapshot();
        $this->auditor->failing = true;
        try {
            /** @var TestResponse $response */
            $response = $action();
        } finally {
            $this->auditor->failing = false;
        }
        $response->assertStatus(500)->assertJson(['success' => false, 'code' => 'AUDIT_WRITE_FAILED']);
        $this->assertNotSame('', (string) $response->json('message'), 'the user gets a readable message');
        $this->assertSame($before, $this->snapshot(), 'the business change was rolled back with the audit');
    }

    private function manager()
    {
        return $this->branchUser('branch_manager');
    }

    public function test_saving_marks_rolls_back(): void
    {
        $sheet = $this->filledSheet('S1_EXAM');
        [$cell] = $this->cells($sheet);

        $this->assertRollsBack(fn () => $this->saveCell($sheet, $cell, 11, $this->manager()));
        $this->assertEquals(20, $this->markNow($cell)->raw_value);
    }

    public function test_saving_an_empty_cell_rolls_back_too(): void
    {
        $this->centralWorld();
        $user = $this->manager();
        $sheet = $this->sheetFor($user, $this->sheetPayload('S2_EXAM', 1, 1103));
        $rows = $this->markRows($sheet);

        $this->assertRollsBack(fn () => $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", [
            'batch_uuid' => (string) Str::uuid(),
            'cells' => array_map(fn ($m) => ['mark_id' => $m['mark_id'], 'value' => 12, 'expected_version' => $m['version']], $rows),
        ]));
        $this->assertSame(0, DB::table('marks')->where('mark_sheet_id', $sheet->id)->whereNotNull('raw_value')->count());
    }

    public function test_branch_approval_rolls_back(): void
    {
        $sheet = $this->filledSheet('S2_EXAM');

        $this->assertRollsBack(fn () => $this->actingAs($this->manager())->postJson("/api/v1/marks/sheets/{$sheet->id}/approve-branch", ['version' => $sheet->version]));
        $this->assertSame('draft', $this->sheetNow($sheet)->status);
    }

    public function test_central_approval_and_return_roll_back(): void
    {
        $this->centralWorld();
        $sheet = $this->approvedSheet('S2_EXAM');
        $version = $this->sheetNow($sheet)->version;

        $this->assertRollsBack(fn () => $this->actingAs($this->hq())->postJson("/api/v1/marks/central/sheets/{$sheet->id}/approve", ['version' => $version]));
        $this->assertRollsBack(fn () => $this->actingAs($this->hq())->postJson("/api/v1/marks/central/sheets/{$sheet->id}/return", ['version' => $version, 'reason' => 'درجات المقرر تحتاج مراجعة']));
        $this->assertSame('branch_approved', $this->sheetNow($sheet)->status);
    }

    public function test_unlock_request_rolls_back_including_its_administrative_request(): void
    {
        $sheet = $this->lockedSheet();
        [$cell] = $this->cells($sheet);

        $this->assertRollsBack(fn () => $this->requestUnlock($cell));
        $this->assertSame(0, DB::table('unlock_requests')->count());
    }

    public function test_unlock_decision_rolls_back_both_outcomes_and_the_cancel(): void
    {
        $sheet = $this->lockedSheet();
        [$cell, $sibling] = $this->cells($sheet);
        $id = (int) $this->requestUnlock($cell)->assertStatus(201)->json('data.id');
        $other = (int) $this->requestUnlock($sibling)->assertStatus(201)->json('data.id');

        $this->assertRollsBack(fn () => $this->decideUnlock($id));
        $this->assertRollsBack(fn () => $this->decideUnlock($other, 'REJECTED', 'القيمة المدخلة صحيحة'));
        $this->assertRollsBack(fn () => $this->actingAs($this->asBranch())->postJson("/api/v1/marks/unlock-requests/{$other}/cancel"));
        $this->assertNull($this->markNow($cell)->unlock_request_id);
        $this->assertSame('PENDING', DB::table('unlock_requests')->where('id', $id)->value('status'));
    }

    public function test_reapproval_rolls_back_and_the_cell_stays_open(): void
    {
        $sheet = $this->lockedSheet();
        [$cell] = $this->cells($sheet);
        $unlock = $this->openCell($cell);
        $this->saveCell($sheet, $cell, 25)->assertOk();

        $this->assertRollsBack(fn () => $this->reapprove($sheet));
        $this->assertSame($unlock->id, (int) $this->markNow($cell)->unlock_request_id, 'the cell is still open');
        $this->assertSame('APPROVED', DB::table('unlock_requests')->where('id', $unlock->id)->value('status'));
    }

    public function test_editing_an_unlocked_cell_rolls_back(): void
    {
        $sheet = $this->lockedSheet();
        [$cell] = $this->cells($sheet);
        $this->openCell($cell);

        $this->assertRollsBack(fn () => $this->saveCell($sheet, $cell, 27));
        $this->assertEquals(20, $this->markNow($cell)->raw_value);
    }

    public function test_seat_issue_pattern_and_distribution_roll_back(): void
    {
        $this->seatWorld();
        $this->named($this->branchA, 'أحمد');
        $this->named($this->branchA, 'بلال');
        $diploma = $this->named($this->branchA, 'جاسم', 3);

        $this->assertRollsBack(fn () => $this->generateSeats($this->manager()));
        $this->assertSame(0, DB::table('seat_numbers')->count());

        $this->assertRollsBack(fn () => $this->actingAs($this->hqDirector())->postJson('/api/v1/marks/seats/generate-central', ['year' => $this->yearId]));
        $this->assertNull($this->seatOf($diploma, 'CENTRAL'));

        $this->actingAs($this->hqDirector())->postJson('/api/v1/marks/seats/generate-central', ['year' => $this->yearId])->assertOk();
        $this->assertRollsBack(fn () => $this->actingAs($this->hqDirector())->postJson('/api/v1/marks/seats/send-central', ['year' => $this->yearId]));
        $this->assertSame(0, DB::table('seat_numbers')->where('scope', 'CENTRAL')->whereNotNull('sent_to_branch_at')->count());

        // the pattern of a scope with no issued number yet can still change; the failing audit must undo that too
        $pattern = DB::table('seat_number_patterns')->where('academic_year_id', $this->yearId)->where('scope', 'BRANCH')->value('pattern');
        $this->assertRollsBack(fn () => $this->actingAs($this->hqDirector())->putJson('/api/v1/marks/seats/pattern', ['year' => $this->yearId, 'scope' => 'BRANCH', 'pattern' => '{branch_code}{level}{seq:4}']));
        $this->assertSame($pattern, DB::table('seat_number_patterns')->where('academic_year_id', $this->yearId)->where('scope', 'BRANCH')->value('pattern'));
    }

    public function test_confidential_number_rolls_back(): void
    {
        $this->seatWorld();
        $e = $this->named($this->branchA, 'أحمد', 3);

        $this->assertRollsBack(fn () => $this->actingAs($this->hqDirector())->putJson("/api/v1/marks/confidential/{$e->id}", ['code' => 'QX7391']));
        $this->assertSame(0, DB::table('confidential_numbers')->count());
    }

    public function test_roster_sync_rolls_back(): void
    {
        $this->centralWorld();
        $user = $this->manager();
        $sheet = $this->sheetFor($user, $this->sheetPayload('S1_EXAM', 1, 1101));
        $this->enrollmentFor($this->branchA); // a late enrollment: the sync has something to add

        $this->assertRollsBack(fn () => $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/sync-roster"));
    }

    public function test_a_super_admin_period_override_that_cannot_be_audited_creates_no_sheet(): void
    {
        $this->centralWorld();
        $this->openPeriod('S1_EXAM', null, false);

        $this->assertRollsBack(fn () => $this->createSheet($this->superAdmin(), $this->sheetPayload('S1_EXAM', 1, 1101, ['branch_id' => $this->branchA->id])));
        $this->assertSame(0, DB::table('mark_sheets')->count());
    }

    public function test_a_super_admin_override_on_a_closed_period_save_rolls_back_with_its_audit(): void
    {
        $this->centralWorld();
        $sheet = $this->sheetFor($this->manager(), $this->sheetPayload('S1_EXAM', 1, 1101));
        $this->openPeriod('S1_EXAM', null, false);
        $rows = $this->markRows($sheet);

        $this->assertRollsBack(fn () => $this->actingAs($this->superAdmin())->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", [
            'batch_uuid' => (string) Str::uuid(),
            'cells' => array_map(fn ($m) => ['mark_id' => $m['mark_id'], 'value' => 12, 'expected_version' => $m['version']], $rows),
        ]));
        $this->assertSame(0, DB::table('marks')->where('mark_sheet_id', $sheet->id)->whereNotNull('raw_value')->count());
    }

    public function test_no_marks_code_writes_the_audit_ledger_around_the_marks_auditor(): void
    {
        $roots = [app_path('Services/Marks'), app_path('Http/Controllers/Api/Marks'), app_path('Http/Controllers/Marks')];
        $found = [];
        foreach ($roots as $root) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $code = file_get_contents($file->getPathname());
                if (preg_match('/SystemAuditTrail::(log|create|insert)\b|table\(\s*[\'"]system_audit_trails[\'"]\s*\)\s*->\s*(insert|update|delete)|ForensicGradeLogger/', $code)) {
                    $found[] = $file->getPathname();
                }
            }
        }
        $this->assertSame([], $found, 'feature 004 audits only through MarksAuditor');
    }
}
