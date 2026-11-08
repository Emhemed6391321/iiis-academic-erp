<?php

namespace Tests\Feature\Import;

use App\Events\HistoricalImportExecuted;
use App\Models\Branch;
use App\Services\Import\BatchRollbackService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;
use Tests\Support\BuildsExecutionFixtures;
use Tests\Support\BuildsImportFixtures;

/** T053: a whole-batch rollback only VOIDS (import_voided_at); nothing is deleted, nothing untouched changes, and it is refused once the data was used. */
class RollbackTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;
    use BuildsExecutionFixtures;
    use BuildsImportFixtures;

    private const TABLES = ['students', 'legacy_study_numbers', 'student_enrollments', 'mark_sheets', 'marks', 'enrollment_results', 'subject_results'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->execSetup();
    }

    protected function tearDown(): void
    {
        BatchRollbackService::$afterChunkHook = null;
        $this->cleanImport();
        parent::tearDown();
    }

    private function enrollRow(int $i, string $year = '2018-2019', int $level = 1, array $o = []): array
    {
        return $o + ['student_key' => $this->studentRow($i)['identity_national_id'], 'academic_year' => $year, 'study_level' => (string) $level, 'branch_code' => '201', 'enrollment_type_code' => '1'];
    }

    private function markRow(int $i, string $code = '1101'): array
    {
        return ['student_key' => $this->studentRow($i)['identity_national_id'], 'academic_year' => '2018-2019', 'study_level' => '1', 'subject_code' => $code, 'term' => 'S1', 'round' => '1',
            'coursework_mark' => '12.5', 'exam_mark' => '30', 'absence_flag' => '0'];
    }

    /** students + enrollments (with official results) + marks, all executed. @return array{students: int, enrollments: int, marks: int} batch ids */
    private function fullImport(int $n = 4): array
    {
        $students = $this->stageApproved('students', array_map(fn ($i) => $this->studentRow($i), range(1, $n)));
        $this->execute($students)->assertExitCode(0);
        $enrollments = $this->stageApproved('enrollments', array_map(fn ($i) => $this->enrollRow($i, '2018-2019', 1, ['official_result' => 'ناجح', 'official_percentage' => '70']), range(1, $n)));
        $this->execute($enrollments)->assertExitCode(0);
        $marks = $this->stageApproved('marks', array_map(fn ($i) => $this->markRow($i), range(1, $n)));
        $this->execute($marks)->assertExitCode(0);

        return ['students' => $students, 'enrollments' => $enrollments, 'marks' => $marks];
    }

    /** @return array<string, int> table => number of rows INCLUDING voided ones */
    private function rawCounts(): array
    {
        $out = [];
        foreach (self::TABLES as $t) {
            $out[$t] = DB::table($t)->count();
        }

        return $out;
    }

    /** @return array<string, int> table => rows that are not voided */
    private function liveCounts(): array
    {
        $out = [];
        foreach (self::TABLES as $t) {
            $out[$t] = DB::table($t)->whereNull('import_voided_at')->count();
        }

        return $out;
    }

    private function rollback(int $batch, string $reason = 'تراجع تجريبي لاختبار الدفعة', array $options = [])
    {
        return $this->artisan('import:rollback', ['batch' => $batch, '--reason' => $reason, '--chunk' => 2] + $options);
    }

    public function test_rollback_voids_everything_in_reverse_order_and_deletes_nothing(): void
    {
        $ids = $this->fullImport();
        $before = $this->rawCounts();
        $this->assertGreaterThan(0, $before['marks']);
        $this->assertGreaterThan(0, $before['enrollment_results']);

        $deletes = [];
        DB::listen(function ($q) use (&$deletes) {
            if (preg_match('/^\s*delete\s+from\s+"?(students|legacy_study_numbers|student_enrollments|mark_sheets|marks|enrollment_results|subject_results|import_(?!runtime_locks)[a-z_]+)"?/i', $q->sql)) {
                $deletes[] = $q->sql;
            }
        });
        // newest batch first: marks, then enrollments (with results), then students
        foreach ([$ids['marks'], $ids['enrollments'], $ids['students']] as $batch) {
            $this->rollback($batch)->assertExitCode(0);
            $this->assertSame('rolled_back', DB::table('import_batches')->where('id', $batch)->value('status'));
        }

        $this->assertSame([], $deletes, 'no DELETE statement touched live or staging tables');
        $this->assertSame($before, $this->rawCounts(), 'every row is still there');
        $this->assertSame(array_fill_keys(self::TABLES, 0), $this->liveCounts(), 'all of them are voided');
        $this->assertSame(0, DB::table('import_rows')->whereIn('import_batch_id', array_values($ids))->where('status', 'committed')->count());
        $this->assertGreaterThan(0, DB::table('import_rows')->whereIn('import_batch_id', array_values($ids))->where('status', 'voided')->count());
        $this->assertSame(0, \App\Models\Student::query()->withoutGlobalScopes()->whereNull('import_voided_at')->where('import_batch_id', $ids['students'])->count());

        $b = DB::table('import_batches')->where('id', $ids['students'])->first();
        $this->assertNotNull($b->rolled_back_at);
        $this->assertSame('تراجع تجريبي لاختبار الدفعة', $b->rolled_back_reason);
    }

    public function test_voiding_follows_the_reverse_order_numbering_results_marks_enrollments_legacy_students(): void
    {
        $this->fullImport(3);
        $order = [];
        BatchRollbackService::$afterChunkHook = function (string $stage) use (&$order) {
            if ($order === [] || end($order) !== $stage) {
                $order[] = $stage;
            }
        };
        // one combined batch is not available; roll the batches back newest first and collect the stage order of each
        foreach ([3, 2, 1] as $batch) {
            $order = [];
            $this->rollback($batch)->assertExitCode(0);
            $expected = ['marks' => ['marks'], 'enrollments' => ['results', 'enrollments'], 'students' => ['legacy', 'students']][DB::table('import_batches')->where('id', $batch)->value('template_type')];
            $this->assertSame($expected, $order, "stage order for batch {$batch}");
        }
    }

    public function test_untouched_rows_stay_byte_identical_and_the_live_counts_return_to_the_snapshot(): void
    {
        $live = $this->liveStudent(['national_id' => '219800000999']);
        DB::table('student_enrollments')->insert(['student_id' => $live->id, 'academic_year_id' => $this->yearId('2026-2027'), 'study_year_id' => $this->level(1)->id, 'branch_id' => $this->branchA->id,
            'enrollment_type' => 'REGULAR', 'source' => 'MANUAL', 'annual_status' => 'ENROLLED', 'active_slot' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $snapshot = $this->liveCounts();
        $students = $this->rowSnapshot('students');
        $enrollments = $this->rowSnapshot('student_enrollments');
        $audit = \Tests\Support\Fingerprint::take(['administrative_requests', 'administrative_decisions', 'student_grades']);

        $ids = $this->fullImport();
        foreach ([$ids['marks'], $ids['enrollments'], $ids['students']] as $batch) {
            $this->rollback($batch)->assertExitCode(0);
        }

        $this->assertSame($snapshot, $this->liveCounts(), 'unlike count snapshot equality with the pre-execution state');
        $this->assertSame($students, $this->rowSnapshot('students', array_keys($students)), 'pre-existing students unchanged');
        $this->assertSame($enrollments, $this->rowSnapshot('student_enrollments', array_keys($enrollments)), 'pre-existing enrollments unchanged');
        $this->assertSame([], \Tests\Support\Fingerprint::diff($audit, \Tests\Support\Fingerprint::take(['administrative_requests', 'administrative_decisions', 'student_grades'])));
    }

    public function test_overwritten_fields_of_a_linked_student_are_restored_exactly_and_a_changed_value_is_a_conflict(): void
    {
        $live = $this->liveStudent(['first_name' => 'أحمد', 'father_name' => 'عبد الله', 'grandfather_name' => 'سالم', 'family_name' => 'الفيتوري', 'birth_date' => '2001-05-05', 'birth_place' => 'طرابلس', 'phone' => '0920000000']);
        $id = $this->stage('students', [$this->studentRow(1, [
            'identity_national_id' => '219800000777', 'first_name' => 'احمد', 'father_name' => 'عبدالله', 'grandfather_name' => 'سالم', 'family_name' => 'الفيتورى', 'birth_date' => '2001-05-05',
            'birth_place' => 'مصراتة', 'phone' => '0910000000',
        ])]);
        $row = (int) DB::table('import_rows')->where('import_batch_id', $id)->value('id');
        $this->actingAs($this->itUser())->postJson("/api/v1/import/batches/{$id}/matches/{$row}/resolve", [
            'decision' => 'link', 'student_id' => $live->id, 'fields' => ['birth_place' => 'overwrite', 'phone' => 'overwrite'],
        ])->assertOk();
        $this->approveBatch($id)->assertOk();
        $this->execute($id)->assertExitCode(0);
        $this->assertSame('مصراتة', DB::table('students')->where('id', $live->id)->value('birth_place'));
        $untouched = (array) DB::table('students')->where('id', $live->id)->first();

        // someone edited the phone after the import: that field must NOT be reverted
        DB::table('students')->where('id', $live->id)->update(['phone' => '0933333333']);
        $this->rollback($id)->assertExitCode(0);

        $fresh = DB::table('students')->where('id', $live->id)->first();
        $this->assertSame('طرابلس', $fresh->birth_place, 'restored to the exact old value');
        $this->assertSame('0933333333', $fresh->phone, 'a value changed since the import is left alone');
        $this->assertNull($fresh->import_voided_at, 'the pre-existing student is never voided');
        $this->assertSame($untouched['first_name'], $fresh->first_name);
        $changes = DB::table('import_field_changes')->where('import_batch_id', $id)->get()->keyBy('field');
        $this->assertNotNull($changes['birth_place']->reverted_at);
        $this->assertFalse((bool) $changes['birth_place']->revert_conflict);
        $this->assertTrue((bool) $changes['phone']->revert_conflict);
        $this->assertNull($changes['phone']->reverted_at);
        $this->assertSame(1, DB::table('students')->count(), 'nothing was deleted');
    }

    public function test_a_mark_changed_through_an_unlock_blocks_the_rollback_and_lists_it(): void
    {
        $ids = $this->fullImport(2);
        DB::table('marks')->where('import_batch_id', $ids['marks'])->orderBy('id')->limit(1)->update(['version' => 2]);
        $before = $this->rowSnapshot('marks');

        $r = $this->actingAs($this->approver())->postJson("/api/v1/import/batches/{$ids['marks']}/rollback", ['reason' => 'محاولة تراجع بعد تعديل']);
        $r->assertStatus(422)->assertJsonPath('code', 'ROLLBACK_BLOCKED');
        $codes = collect($r->json('data.usages'))->pluck('code')->all();
        $this->assertContains('MARKS_EDITED', $codes);
        $this->assertNotEmpty(collect($r->json('data.usages'))->firstWhere('code', 'MARKS_EDITED')['label']);
        $this->assertSame($before, $this->rowSnapshot('marks'));
        $this->assertSame('executed', DB::table('import_batches')->where('id', $ids['marks'])->value('status'));
        $this->rollback($ids['marks'])->assertExitCode(6);
    }

    public function test_an_issued_document_a_rollover_and_a_central_release_each_block(): void
    {
        $ids = $this->fullImport(2);
        $this->rollback($ids['marks'])->assertExitCode(0); // the later marks must go first
        $enrollment = DB::table('student_enrollments')->where('import_batch_id', $ids['enrollments'])->orderBy('id')->first();
        $detector = app(\App\Services\Import\RollbackUsageDetector::class);
        $codes = fn (int $batch) => collect($detector->usages(\App\Models\Import\ImportBatch::findOrFail($batch)))->pluck('code')->all();
        $this->assertSame([], $codes($ids['enrollments']));

        // 006: issued_documents is soft-checked by hasTable (006 may not be installed)
        // the real 006 archive table exists now: a real row (via the serial assigner) bound to the imported enrollment/student
        $issuer = \App\Models\User::factory()->create();
        $doc = app(\App\Services\Documents\DocumentSerialAssigner::class)->allocate(\App\Models\DocumentType::query()->firstOrFail(), 2019, [
            'branch_id' => $enrollment->branch_id, 'student_id' => $enrollment->student_id, 'enrollment_id' => $enrollment->id,
            'academic_year_id' => $enrollment->academic_year_id, 'issued_by' => $issuer->id,
        ]);
        DB::table('issued_documents')->where('id', $doc->id)->update(['status' => 'VALID']);
        $this->assertContains('DOCUMENT_ISSUED', $codes($ids['enrollments']));
        DB::table('issued_documents')->update(['status' => 'VOID']);
        $this->assertNotContains('DOCUMENT_ISSUED', $codes($ids['enrollments']), 'a void document is not a use');

        $run = DB::table('rollover_runs')->insertGetId(['branch_id' => $enrollment->branch_id, 'from_year_id' => $enrollment->academic_year_id, 'to_year_id' => $this->yearId('2019-2020'), 'status' => 'COMPLETED', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('rollover_items')->insert(['run_id' => $run, 'branch_id' => $enrollment->branch_id, 'source_enrollment_id' => $enrollment->id, 'outcome' => 'PROMOTED', 'status' => 'DONE', 'source_fingerprint' => str_repeat('a', 64), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertContains('ROLLOVER_RAN', $codes($ids['enrollments']));

        DB::table('result_releases')->insert(['branch_id' => $enrollment->branch_id, 'academic_year_id' => $enrollment->academic_year_id, 'round' => 'FIRST', 'state' => 'ANNOUNCED', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertContains('RESULT_RELEASED', $codes($ids['enrollments']));
    }

    public function test_data_that_a_later_operation_hangs_on_blocks_the_students_rollback(): void
    {
        $ids = $this->fullImport(2);
        $r = $this->actingAs($this->approver())->postJson("/api/v1/import/batches/{$ids['students']}/rollback", ['reason' => 'تراجع قبل التراجع عن القيود']);
        $r->assertStatus(422)->assertJsonPath('code', 'ROLLBACK_BLOCKED');
        $this->assertContains('LATER_RECORDS', collect($r->json('data.usages'))->pluck('code')->all(), 'enrollments of a later batch depend on these students');
    }

    public function test_a_killed_rollback_resumes_and_a_second_rollback_changes_nothing(): void
    {
        Event::fake([HistoricalImportExecuted::class]);
        $ids = $this->fullImport(5);
        $before = $this->rawCounts();

        $n = 0;
        BatchRollbackService::$afterChunkHook = function () use (&$n) {
            if (++$n === 2) {
                throw new RuntimeException('simulated kill');
            }
        };
        $this->rollback($ids['marks'])->assertExitCode(2);
        $this->assertSame('rolling_back', DB::table('import_batches')->where('id', $ids['marks'])->value('status'), 'a half-done rollback stays resumable');
        $partial = DB::table('marks')->whereNotNull('import_voided_at')->count();
        $this->assertGreaterThan(0, $partial);
        $this->assertLessThan($before['marks'], $partial);

        BatchRollbackService::$afterChunkHook = null;
        $this->rollback($ids['marks'])->assertExitCode(0);
        $this->assertSame($before, $this->rawCounts());
        $this->assertSame(0, DB::table('marks')->whereNull('import_voided_at')->count());
        $this->assertSame(0, DB::table('mark_sheets')->whereNull('import_voided_at')->count());

        $snapshot = $this->rowSnapshot('marks') + $this->rowSnapshot('students');
        $audits = DB::table('system_audit_trails')->count();
        $this->rollback($ids['marks'])->expectsOutputToContain('تم التراجع عنها سابقاً')->assertExitCode(0);
        $this->assertSame($snapshot, $this->rowSnapshot('marks') + $this->rowSnapshot('students'));
        $this->assertSame($audits, DB::table('system_audit_trails')->count(), 'the second rollback is a true no-op');
        Event::assertDispatchedTimes(HistoricalImportExecuted::class, 4 /* 3 executions + 1 rollback */);
    }

    public function test_the_reason_is_mandatory_and_the_rollback_is_audited_per_chunk(): void
    {
        $ids = $this->fullImport(4);
        $this->rollback($ids['marks'], '')->assertExitCode(6);
        $this->actingAs($this->approver())->postJson("/api/v1/import/batches/{$ids['marks']}/rollback", ['reason' => 'ab'])->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->assertSame('executed', DB::table('import_batches')->where('id', $ids['marks'])->value('status'));

        $this->rollback($ids['marks'], 'سبب التراجع المكتوب بوضوح')->assertExitCode(0);
        $events = DB::table('system_audit_trails')->whereIn('event_type', ['IMPORT_ROLLBACK_STARTED', 'IMPORT_ROLLBACK_CHUNK', 'IMPORT_ROLLED_BACK'])->orderBy('id')->get();
        $this->assertSame('IMPORT_ROLLBACK_STARTED', $events->first()->event_type);
        $this->assertSame('IMPORT_ROLLED_BACK', $events->last()->event_type);
        $this->assertGreaterThanOrEqual(2, $events->where('event_type', 'IMPORT_ROLLBACK_CHUNK')->count());
        $this->assertSame('سبب التراجع المكتوب بوضوح', $events->last()->reason);
        $this->assertSame('سبب التراجع المكتوب بوضوح', DB::table('import_batches')->where('id', $ids['marks'])->value('rolled_back_reason'));
    }

    public function test_the_event_is_dispatched_after_a_rollback_with_the_affected_years_and_branches(): void
    {
        $ids = $this->fullImport(2);
        Event::fake([HistoricalImportExecuted::class]);
        $this->rollback($ids['marks'])->assertExitCode(0);
        Event::assertDispatched(HistoricalImportExecuted::class, fn ($e) => $e->batchId === $ids['marks'] && $e->academicYearIds === [$this->yearId('2018-2019')] && $e->branchIds === [$this->branchA->id]);
    }

    public function test_the_endpoint_needs_import_rollback_and_a_central_role_and_runs_small_batches(): void
    {
        $ids = $this->fullImport(2);
        $this->actingAs($this->userWithRole('hq_studies_exams_office_director'))->postJson("/api/v1/import/batches/{$ids['marks']}/rollback", ['reason' => 'سبب كافٍ للتراجع'])->assertStatus(403);
        $this->actingAs($this->userWithRole('branch_manager', $this->branchA))->postJson("/api/v1/import/batches/{$ids['marks']}/rollback", ['reason' => 'سبب كافٍ للتراجع'])->assertStatus(403);

        $r = $this->actingAs($this->approver())->postJson("/api/v1/import/batches/{$ids['marks']}/rollback", ['reason' => 'سبب كافٍ للتراجع'])->assertOk();
        $this->assertSame('rolled_back', $r->json('data.status'));
        $this->actingAs($this->approver())->postJson("/api/v1/import/batches/{$ids['marks']}/rollback", ['reason' => 'سبب كافٍ للتراجع'])->assertOk();
    }

    public function test_only_executed_or_failed_batches_can_be_rolled_back_and_big_ones_are_left_to_the_command(): void
    {
        $id = $this->stageApproved('students', [$this->studentRow(1)]);
        $this->actingAs($this->approver())->postJson("/api/v1/import/batches/{$id}/rollback", ['reason' => 'لم تُنفَّذ بعد'])->assertStatus(409)->assertJsonPath('code', 'BATCH_STATE');
        $this->execute($id)->assertExitCode(0);
        config(['import.http_max_rows' => 0]);
        $this->actingAs($this->approver())->postJson("/api/v1/import/batches/{$id}/rollback", ['reason' => 'دفعة كبيرة للأمر'])->assertStatus(409)->assertJsonPath('code', 'TOO_LARGE_FOR_HTTP');
    }

    public function test_voided_marks_and_enrollments_never_reach_the_results_computation(): void
    {
        $ids = $this->fullImport(2);
        $enrollment = DB::table('student_enrollments')->where('import_batch_id', $ids['enrollments'])->orderBy('id')->first();
        $reader = app(\App\Services\Marks\MarkReader::class);
        $this->assertNotEmpty($reader->approvedMarksFor((int) $enrollment->id), 'imported marks are readable while live');

        $this->rollback($ids['marks'])->assertExitCode(0);
        $this->assertSame([], $reader->approvedMarksFor((int) $enrollment->id), 'voided marks are invisible to the results service');

        $this->rollback($ids['enrollments'])->assertExitCode(0);
        $report = app(\App\Services\Results\ResultComputationService::class)->computeBranch((int) $enrollment->branch_id, (int) $enrollment->academic_year_id, 'FIRST');
        $this->assertSame([], $report->computed, 'a voided enrollment is not computed');
        $this->assertSame(0, DB::table('enrollment_results')->where('source', 'COMPUTED')->count());
    }

    public function test_voided_students_are_gone_from_the_legacy_number_search_but_still_reserve_their_numbers(): void
    {
        $ids = $this->fullImport(2);
        $this->rollback($ids['marks'])->assertExitCode(0);
        $this->rollback($ids['enrollments'])->assertExitCode(0);
        $this->rollback($ids['students'])->assertExitCode(0);
        $legacy = $this->studentRow(1)['legacy_study_number'];
        $this->actingAs($this->superAdmin())->getJson('/api/v1/import/students/search?legacy_number=' . $legacy)->assertOk()->assertJsonCount(0, 'data.items');
        $this->assertSame(1, DB::table('legacy_study_numbers')->where('number', $legacy)->count(), 'the row stays for the record');
    }
}
