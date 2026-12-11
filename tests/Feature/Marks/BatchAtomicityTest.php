<?php

namespace Tests\Feature\Marks;

use App\Contracts\Marks\MarksAuditor;
use App\Exceptions\AuditWriteFailedException;
use App\Services\Audit\AuditRecord;
use App\Support\Database\BusyRetry;
use Illuminate\Support\Facades\DB;

/** T039: a batch lands whole or not at all, a replay lands once, a busy database says "try later", a closed period stops the save. */
class BatchAtomicityTest extends MarksTestCase
{
    use BuildsEntryModes;
    use BuildsSheets;

    public function test_one_invalid_cell_saves_nothing_in_a_sheet_batch(): void
    {
        [$user, [$e, $f], $one] = $this->entryWorld(2);
        $before = $this->auditCount();

        $this->saveSheet($user, $one, [
            ['mark_id' => $this->markOf($one, $e)->id, 'value' => 10, 'expected_version' => 1],
            ['mark_id' => $this->markOf($one, $f)->id, 'value' => 9999, 'expected_version' => 1],
        ])->assertStatus(422)->assertJson(['code' => 'limit_exceeded']);

        $this->assertSame('EMPTY', $this->markOf($one, $e)->entry_status);
        $this->assertSame($before, $this->auditCount());
    }

    public function test_by_student_saves_the_valid_cells_and_returns_the_refused_ones_with_reasons(): void
    {
        [$user, [$e], $one, $two] = $this->entryWorld(1);
        $before = $this->auditCount();

        $r = $this->saveByStudent($user, $e, [
            ['mark_id' => $this->markOf($one, $e)->id, 'value' => 10, 'expected_version' => 1],
            ['mark_id' => $this->markOf($two, $e)->id, 'value' => -3, 'expected_version' => 1],
        ]);

        $r->assertOk()->assertJson(['data' => ['saved' => 1]]);
        $this->assertSame($this->markOf($two, $e)->id, $r->json('data.refused.0.mark_id'));
        $this->assertNotEmpty($r->json('data.refused.0.message'));
        $this->assertNotEmpty($r->json('data.refused.0.code'));
        $this->assertSame('خانات حُفظت: 1، وخانات رُفضت: 1.', $r->json('message'));
        $this->assertSame('10.00', $this->markOf($one, $e)->raw_value);
        $this->assertSame('EMPTY', $this->markOf($two, $e)->entry_status);
        $this->assertSame($before + 1, $this->auditCount(), 'audit only for the saved cell');
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'MARK_ENTERED')->count());
    }

    public function test_by_student_with_every_cell_refused_saves_nothing(): void
    {
        [$user, [$e], $one, $two] = $this->entryWorld(1);
        $before = $this->auditCount();

        $r = $this->saveByStudent($user, $e, [
            ['mark_id' => $this->markOf($one, $e)->id, 'value' => 9999, 'expected_version' => 1],
            ['mark_id' => $this->markOf($two, $e)->id, 'value' => -3, 'expected_version' => 1],
        ]);

        $r->assertOk()->assertJson(['data' => ['saved' => 0]]);
        $this->assertCount(2, $r->json('data.refused'));
        $this->assertSame('EMPTY', $this->markOf($one, $e)->entry_status);
        $this->assertSame('EMPTY', $this->markOf($two, $e)->entry_status);
        $this->assertSame($before, $this->auditCount());
    }

    public function test_by_student_with_every_cell_valid_has_an_empty_refused_list(): void
    {
        [$user, [$e], $one, $two] = $this->entryWorld(1);

        $r = $this->saveByStudent($user, $e, [
            ['mark_id' => $this->markOf($one, $e)->id, 'value' => 10, 'expected_version' => 1],
            ['mark_id' => $this->markOf($two, $e)->id, 'value' => 11, 'expected_version' => 1],
        ]);

        $r->assertOk()->assertJson(['message' => 'تم حفظ الدرجات.', 'data' => ['saved' => 2, 'refused' => []]]);
    }

    public function test_one_stale_cell_in_a_by_student_batch_is_refused_and_the_other_sheets_still_save(): void
    {
        [$user, [$e], $one, $two] = $this->entryWorld(1);
        $this->saveSheet($user, $two, [['mark_id' => $this->markOf($two, $e)->id, 'value' => 7, 'expected_version' => 1]])->assertOk();
        $before = $this->auditCount();

        $r = $this->saveByStudent($user, $e, [
            ['mark_id' => $this->markOf($one, $e)->id, 'value' => 10, 'expected_version' => 1],
            ['mark_id' => $this->markOf($two, $e)->id, 'value' => 11, 'expected_version' => 1],
        ]);

        $r->assertOk()->assertJson(['data' => ['saved' => 1]]);
        $this->assertSame($this->markOf($two, $e)->id, $r->json('data.refused.0.mark_id'));
        $this->assertSame('version_conflict', $r->json('data.refused.0.code'));
        $this->assertSame(2, (int) $r->json('data.refused.0.server_version'));
        $this->assertSame('10.00', $this->markOf($one, $e)->raw_value);
        $this->assertSame('7.00', $this->markOf($two, $e)->raw_value);
        $this->assertSame($before + 1, $this->auditCount());
    }

    public function test_replaying_a_by_student_batch_with_the_same_uuid_applies_it_once_with_one_audit_set(): void
    {
        [$user, [$e], $one, $two] = $this->entryWorld(1);
        $uuid = (string) \Illuminate\Support\Str::uuid();
        $cells = [
            ['mark_id' => $this->markOf($one, $e)->id, 'value' => 10, 'expected_version' => 1],
            ['mark_id' => $this->markOf($two, $e)->id, 'status' => 'ABSENT_EXCUSED', 'expected_version' => 1],
        ];

        $this->saveByStudent($user, $e, $cells, $uuid)->assertOk();
        $audit = $this->auditCount();
        $replay = $this->saveByStudent($user, $e, $cells, $uuid);

        $replay->assertOk()->assertJson(['data' => ['saved' => 0]]);
        $this->assertSame(2, (int) $this->markOf($one, $e)->version);
        $this->assertSame(2, (int) $this->markOf($two, $e)->version);
        $this->assertSame($audit, $this->auditCount(), 'no second audit set');
        $this->assertSame(2, DB::table('system_audit_trails')->where('event_type', 'MARK_ENTERED')->count());
    }

    public function test_a_failing_audit_write_rolls_the_by_student_batch_back(): void
    {
        [$user, [$e], $one, $two] = $this->entryWorld(1);
        $this->app->bind(MarksAuditor::class, fn () => new class implements MarksAuditor {
            public function record(AuditRecord $record): int
            {
                throw new AuditWriteFailedException;
            }

            public function recordMany(array $records): array
            {
                throw new AuditWriteFailedException;
            }
        });

        $r = $this->saveByStudent($user, $e, [
            ['mark_id' => $this->markOf($one, $e)->id, 'value' => 10, 'expected_version' => 1],
            ['mark_id' => $this->markOf($two, $e)->id, 'value' => 11, 'expected_version' => 1],
        ]);

        $this->assertGreaterThanOrEqual(500, $r->status());
        $this->assertSame('EMPTY', $this->markOf($one, $e)->entry_status);
        $this->assertSame('EMPTY', $this->markOf($two, $e)->entry_status);
    }

    public function test_a_database_that_stays_busy_answers_503_retry_later_and_nothing_is_half_written(): void
    {
        [$user, [$e], $one, $two] = $this->entryWorld(1);
        BusyRetry::$sleeper = fn (int $micro) => null;
        $this->app->bind(MarksAuditor::class, fn () => new class implements MarksAuditor {
            public function record(AuditRecord $record): int
            {
                throw new \RuntimeException('SQLSTATE[HY000]: General error: 5 busy');
            }

            public function recordMany(array $records): array
            {
                throw new \RuntimeException('SQLSTATE[HY000]: General error: 5 busy');
            }
        });

        try {
            $this->saveByStudent($user, $e, [
                ['mark_id' => $this->markOf($one, $e)->id, 'value' => 10, 'expected_version' => 1],
                ['mark_id' => $this->markOf($two, $e)->id, 'value' => 11, 'expected_version' => 1],
            ])->assertStatus(503)->assertJson(['code' => 'retry_later']);
        } finally {
            BusyRetry::$sleeper = null;
        }
        $this->assertSame('EMPTY', $this->markOf($one, $e)->entry_status);
        $this->assertSame('EMPTY', $this->markOf($two, $e)->entry_status);
    }

    public function test_a_closed_period_on_any_sheet_rejects_the_whole_by_student_batch_and_leaves_other_sheets_alone(): void
    {
        [$user, [$e], $one] = $this->entryWorld(1);
        $coursework = $this->sheetFor($user, $this->sheetPayload('S1_COURSEWORK', 1, 1101));
        $this->saveSheet($user, $one, [['mark_id' => $this->markOf($one, $e)->id, 'value' => 12, 'expected_version' => 1]])->assertOk();
        $this->openPeriod('S1_COURSEWORK', null, false);
        $audit = $this->auditCount();

        $this->saveByStudent($user, $e, [
            ['mark_id' => $this->markOf($one, $e)->id, 'value' => 15, 'expected_version' => 2],
            ['mark_id' => $this->markOf($coursework, $e)->id, 'value' => 5, 'expected_version' => 1],
        ])->assertStatus(422)->assertJson(['code' => 'period_closed']);

        $this->assertSame('12.00', $this->markOf($one, $e)->raw_value, 'the sheet whose period is still open is not touched');
        $this->assertSame('EMPTY', $this->markOf($coursework, $e)->entry_status);
        $this->assertSame($audit, $this->auditCount());

        // the open sheet alone still saves
        $this->saveSheet($user, $one, [['mark_id' => $this->markOf($one, $e)->id, 'value' => 15, 'expected_version' => 2]])->assertOk();
    }

    public function test_more_than_the_cell_cap_across_sheets_is_rejected(): void
    {
        [$user, [$e], $one] = $this->entryWorld(1);
        $cells = array_fill(0, 201, ['mark_id' => $this->markOf($one, $e)->id, 'value' => 1, 'expected_version' => 1]);

        $this->saveByStudent($user, $e, $cells)->assertStatus(422);
    }
}
