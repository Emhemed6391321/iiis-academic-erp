<?php

namespace Tests\Feature\Import;

use App\Models\Import\ImportBatch;
use App\Exceptions\AuditWriteFailedException;
use App\Services\Import\ImportAuditor;
use App\Services\Import\ImportRunner;
use App\Services\Safety\DeletionGuard;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;

/** T003-T005 (config) and T020 (auditor). */
class ImportAuditorAndConfigTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;

    private const EVENTS = [
        'IMPORT_UPLOADED', 'IMPORT_VALIDATED', 'IMPORT_CODE_CHANGED', 'IMPORT_APPROVED', 'IMPORT_REJECTED', 'IMPORT_STARTED',
        'IMPORT_CHUNK_COMMITTED', 'IMPORT_CHUNK_FAILED', 'IMPORT_COMPLETED', 'IMPORT_ROLLED_BACK',
    ];

    public function test_import_config_has_the_planned_keys_and_values(): void
    {
        $c = config('import');
        $this->assertSame(5000, $c['http_max_rows']);
        $this->assertSame(20000, $c['direct_parse_rows']);
        $this->assertSame(100000, $c['max_file_rows']);
        $this->assertSame([500, 1000, 100, 2000], [$c['chunk_default'], $c['chunk_marks'], $c['chunk_min'], $c['chunk_max']]);
        $this->assertSame(120, $c['heartbeat_dead_seconds']);
        $this->assertSame(50, $c['wal_checkpoint_every_chunks']);
        $this->assertSame('2026-2027', $c['numbering_year_label']);
        $this->assertSame('storage/app/private/imports/inbox', str_replace('\\', '/', ltrim(str_replace(base_path(), '', $c['inbox_path']), '/\\')));
        foreach (['max_file_mb', 'allowed_hours', 'spool_dir'] as $key) {
            $this->assertArrayHasKey($key, $c);
        }
        $this->assertSame('Africa/Tripoli', $c['allowed_hours']['timezone']);
        $this->assertSame(['20:00', '06:00'], [$c['allowed_hours']['from'], $c['allowed_hours']['to']]);
    }

    public function test_the_module_key_is_registered_and_closed_by_default(): void
    {
        $this->assertArrayHasKey('historical_import', config('feature_modules.keys'));
        $this->assertTrue(FeatureSwitch::isClosed('historical_import'));
    }

    public function test_the_ten_audit_event_types_are_registered_with_their_requirements(): void
    {
        foreach (self::EVENTS as $type) {
            $this->assertContains($type, config('audit.events'), $type);
        }
        foreach (['IMPORT_REJECTED', 'IMPORT_ROLLED_BACK', 'IMPORT_CODE_CHANGED'] as $type) {
            $this->assertContains($type, config('audit.reason_required_events'), $type);
        }
        $this->assertContains('IMPORT_APPROVED', config('audit.approver_required_events'));
    }

    public function test_the_deletion_guard_blocks_students_and_enrollments_that_hold_import_records(): void
    {
        $guard = config('deletion_guard.entities');
        $this->assertContains('legacy_study_numbers', collect($guard['students']['blockers'])->where('fk', 'student_id')->pluck('table')->all());
        $this->assertContains('import_discrepancies', collect($guard['student_enrollments']['blockers'])->pluck('table')->all());
        $this->assertArrayHasKey('import_batches', $guard);
        foreach (['import_rows', 'import_issues', 'import_field_changes', 'import_discrepancies', 'legacy_study_numbers'] as $table) {
            $this->assertContains($table, collect($guard['import_batches']['blockers'])->pluck('table')->all(), $table);
        }

        $this->actingAs($this->superAdmin());
        $s = $this->enrollStudent($this->branchA);
        DB::table('students')->where('id', $s->id)->update(['academic_number' => null]);
        DB::table('legacy_study_numbers')->insert(['student_id' => $s->id, 'number' => '012345678', 'format' => '9', 'source' => 'import', 'created_at' => now(), 'updated_at' => now()]);
        $check = app(DeletionGuard::class)->check('students', $s->id);
        $this->assertFalse($check->allowed);
    }

    public function test_a_chunk_entry_carries_the_row_range_count_and_ids_hash(): void
    {
        $this->actingAs($this->userWithRole('hq_it_office'));
        $batch = ImportBatch::createWithNumber(['template_type' => 'students', 'status' => 'executing', 'phase' => 'students']);

        $id = app(ImportAuditor::class)->chunkCommitted($batch, 'students', 101, 600, [11, 12, 13]);

        $row = DB::table('system_audit_trails')->where('id', $id)->first();
        $this->assertSame('IMPORT_CHUNK_COMMITTED', $row->event_type);
        $this->assertSame('import_batch', $row->entity_type);
        $this->assertSame((string) $batch->id, (string) $row->entity_id);
        $payload = json_decode($row->payload, true);
        $this->assertSame(101, $payload['first_row_no']);
        $this->assertSame(600, $payload['last_row_no']);
        $this->assertSame(3, $payload['count']);
        $this->assertSame('students', $payload['phase']);
        $this->assertSame(hash('sha256', '11,12,13'), $payload['ids_sha256']);
        $this->assertSame($batch->public_no, $payload['public_no']);
    }

    public function test_batch_level_events_are_written_and_the_console_may_run_without_a_user(): void
    {
        $batch = ImportBatch::createWithNumber(['template_type' => 'students', 'status' => 'executing', 'phase' => 'students']);
        $id = app(ImportAuditor::class)->batchEvent('IMPORT_STARTED', $batch, ['holder' => 'artisan:1']);

        $this->assertSame('IMPORT_STARTED', DB::table('system_audit_trails')->where('id', $id)->value('event_type'));
        $this->assertNull(DB::table('system_audit_trails')->where('id', $id)->value('user_id'));
    }

    public function test_a_failed_audit_write_fails_and_rolls_back_the_chunk(): void
    {
        $this->actingAs($this->userWithRole('hq_it_office'));
        config(['import.sleep_ms_between_chunks' => 0]);
        $this->app->bind(ImportAuditor::class, fn () => new class extends ImportAuditor {
            public function __construct() {}

            public function chunkCommitted($batch, $phase, $firstRowNo, $lastRowNo, array $ids): int
            {
                throw new AuditWriteFailedException('forced');
            }
        });
        $batch = ImportBatch::createWithNumber(['template_type' => 'students', 'status' => 'executing', 'phase' => 'students']);
        $runner = app(ImportRunner::class);
        $runner->registerPhase('students', function () use ($batch) {
            DB::table('import_row_keys')->insert(['import_batch_id' => $batch->id, 'natural_key' => str_repeat('a', 64), 'import_row_id' => 1]);

            return ['processed' => 1, 'done' => true, 'cursor' => 1, 'first_row_no' => 1, 'last_row_no' => 1, 'ids' => [1]];
        });

        try {
            $runner->runSlice($batch, 5);
            $this->fail('the chunk must fail');
        } catch (AuditWriteFailedException) {
        }
        $this->assertSame(0, DB::table('import_row_keys')->count(), 'the chunk work was rolled back with the failed audit');
        $this->assertSame(0, (int) $batch->fresh()->committed_count);
    }
}
