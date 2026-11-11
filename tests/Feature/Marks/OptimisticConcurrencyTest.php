<?php

namespace Tests\Feature\Marks;

use App\Models\Marks\Mark;
use App\Support\Database\BusyRetry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** T027: per-cell optimistic concurrency, all-or-nothing batches, idempotent retry and unchanged cells. */
class OptimisticConcurrencyTest extends MarksTestCase
{
    use BuildsSheets;

    private function fixture(int $students = 2): array
    {
        $this->readyMarks();
        for ($i = 0; $i < $students; $i++) {
            $this->enrollmentFor($this->branchA);
        }
        $first = $this->branchUser('branch_manager');
        $second = $this->branchUser('branch_exams_officer');
        $sheet = $this->sheetFor($first, $this->sheetPayload());
        $marks = Mark::withoutGlobalScopes()->where('mark_sheet_id', $sheet->id)->orderBy('id')->get();

        return [$first, $second, $sheet, $marks];
    }

    private function save($user, $sheet, array $cells, ?string $uuid = null)
    {
        return $this->actingAs($user)->postJson("/api/v1/marks/sheets/{$sheet->id}/marks", ['batch_uuid' => $uuid ?? (string) Str::uuid(), 'cells' => $cells]);
    }

    public function test_the_second_writer_with_a_stale_version_gets_409_with_the_server_state_and_the_winner_is_untouched(): void
    {
        [$first, $second, $sheet, $marks] = $this->fixture();
        $cell = $marks[0];

        $this->save($first, $sheet, [['mark_id' => $cell->id, 'value' => 20, 'expected_version' => 1]])->assertOk();
        $r = $this->save($second, $sheet, [['mark_id' => $cell->id, 'value' => 25, 'expected_version' => 1]]);

        $r->assertStatus(409)->assertJson(['success' => false, 'code' => 'version_conflict']);
        $conflict = $r->json('errors.conflicts.0');
        $this->assertSame($cell->id, $conflict['mark_id']);
        $this->assertEquals(20, $conflict['server_value']);
        $this->assertSame('VALUE', $conflict['server_status']);
        $this->assertSame(2, $conflict['server_version']);
        $this->assertSame($first->id, $conflict['updated_by']['id'] ?? $conflict['updated_by']);
        $this->assertNotEmpty($conflict['updated_at']);

        $this->assertSame('20.00', Mark::withoutGlobalScopes()->find($cell->id)->raw_value);
    }

    public function test_the_whole_batch_is_rolled_back_when_one_cell_conflicts(): void
    {
        [$first, $second, $sheet, $marks] = $this->fixture();
        $this->save($first, $sheet, [['mark_id' => $marks[0]->id, 'value' => 20, 'expected_version' => 1]])->assertOk();
        $auditBefore = DB::table('system_audit_trails')->count();

        $r = $this->save($second, $sheet, [
            ['mark_id' => $marks[1]->id, 'value' => 11, 'expected_version' => 1],
            ['mark_id' => $marks[0]->id, 'value' => 25, 'expected_version' => 1],
        ]);

        $r->assertStatus(409);
        $this->assertCount(1, $r->json('errors.conflicts'));
        $this->assertSame('EMPTY', Mark::withoutGlobalScopes()->find($marks[1]->id)->entry_status, 'the non-conflicting cell is not saved either');
        $this->assertSame($auditBefore, DB::table('system_audit_trails')->count());
    }

    public function test_an_unchanged_cell_makes_no_write_and_no_audit_row(): void
    {
        [$first, , $sheet, $marks] = $this->fixture();
        $this->save($first, $sheet, [['mark_id' => $marks[0]->id, 'value' => 20, 'expected_version' => 1]])->assertOk();
        $auditBefore = DB::table('system_audit_trails')->count();

        $r = $this->save($first, $sheet, [['mark_id' => $marks[0]->id, 'value' => 20.0, 'status' => 'VALUE', 'expected_version' => 2]]);

        $r->assertOk()->assertJson(['data' => ['saved' => 0, 'cells' => [['mark_id' => $marks[0]->id, 'version' => 2]]]]);
        $this->assertSame($auditBefore, DB::table('system_audit_trails')->count());
        $this->assertSame(2, (int) Mark::withoutGlobalScopes()->find($marks[0]->id)->version);
    }

    public function test_a_retried_batch_with_the_same_uuid_is_idempotent(): void
    {
        [$first, , $sheet, $marks] = $this->fixture();
        $uuid = (string) Str::uuid();
        $cells = [['mark_id' => $marks[0]->id, 'value' => 20, 'expected_version' => 1]];

        $this->save($first, $sheet, $cells, $uuid)->assertOk();
        $retry = $this->save($first, $sheet, $cells, $uuid);

        $retry->assertOk()->assertJson(['data' => ['cells' => [['mark_id' => $marks[0]->id, 'version' => 2]]]]);
        $this->assertSame(2, (int) Mark::withoutGlobalScopes()->find($marks[0]->id)->version, 'applied once');
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'MARK_ENTERED')->count());
    }

    public function test_a_database_that_stays_busy_gives_503_and_saves_nothing(): void
    {
        [$first, , $sheet, $marks] = $this->fixture();
        BusyRetry::$sleeper = fn (int $micro) => null;
        $this->app->bind(\App\Contracts\Marks\MarksAuditor::class, fn () => new class implements \App\Contracts\Marks\MarksAuditor {
            public function record(\App\Services\Audit\AuditRecord $record): int
            {
                throw new \RuntimeException('SQLSTATE[HY000]: General error: 5 busy');
            }

            public function recordMany(array $records): array
            {
                throw new \RuntimeException('SQLSTATE[HY000]: General error: 5 busy');
            }
        });

        try {
            $this->save($first, $sheet, [['mark_id' => $marks[0]->id, 'value' => 20, 'expected_version' => 1]])
                ->assertStatus(503)->assertJson(["code" => "retry_later"]);
        } finally {
            BusyRetry::$sleeper = null;
        }
        $this->assertSame('EMPTY', Mark::withoutGlobalScopes()->find($marks[0]->id)->entry_status);
    }

    public function test_a_mark_that_belongs_to_another_sheet_is_rejected(): void
    {
        [$first, , $sheet] = $this->fixture();
        $other = $this->sheetFor($first, $this->sheetPayload('S1_EXAM', 1, 1102));
        $foreign = Mark::withoutGlobalScopes()->where('mark_sheet_id', $other->id)->firstOrFail();

        $this->save($first, $sheet, [['mark_id' => $foreign->id, 'value' => 5, 'expected_version' => 1]])->assertStatus(422);
        $this->assertSame('EMPTY', Mark::withoutGlobalScopes()->find($foreign->id)->entry_status);
    }
}
