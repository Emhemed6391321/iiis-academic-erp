<?php

namespace Tests\Feature\Academic;

use App\Exceptions\Academic\EnrollmentLedgerException;
use App\Models\EnrollmentStatusChange;
use App\Models\StudentEnrollment;
use App\Services\Academic\EnrollmentLedger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicTestCase;
use Tests\Support\BuildsEnrollmentFixtures;

/** T101 / FR-028..029: the enrollment ledger rules. */
class EnrollmentLedgerTest extends AcademicTestCase
{
    use BuildsEnrollmentFixtures;

    private function ledger(): EnrollmentLedger
    {
        return app(EnrollmentLedger::class);
    }

    private function attrs(int $studentId, array $over = []): array
    {
        return array_merge([
            'student_id' => $studentId,
            'academic_year_id' => $this->currentYear()->id,
            'study_year_id' => $this->level(1)->id,
            'branch_id' => $this->branchA->id,
            'enrollment_type' => 'REGULAR',
            'source' => 'MANUAL',
        ], $over);
    }

    public function test_second_active_row_for_same_student_and_year_is_rejected(): void
    {
        $s = $this->enrollStudent($this->branchA);
        $this->ledger()->create($this->attrs($s->id));

        $this->expectException(QueryException::class);
        DB::table('student_enrollments')->insert($this->attrs($s->id, ['annual_status' => 'ENROLLED', 'active_slot' => 1, 'status_changed_at' => now(), 'created_at' => now(), 'updated_at' => now()]));
    }

    public function test_service_refuses_a_duplicate_with_an_arabic_error(): void
    {
        $s = $this->enrollStudent($this->branchA);
        $this->ledger()->create($this->attrs($s->id));

        try {
            $this->ledger()->create($this->attrs($s->id));
            $this->fail('duplicate must be refused');
        } catch (EnrollmentLedgerException $e) {
            $this->assertSame('ENROLLMENT_EXISTS', $e->errorCode);
        }
    }

    public function test_void_then_recreate_is_allowed(): void
    {
        $s = $this->enrollStudent($this->branchA);
        $first = $this->ledger()->create($this->attrs($s->id));
        $this->ledger()->void($first, 'قيد خاطئ أُدخل بالخطأ');

        $second = $this->ledger()->create($this->attrs($s->id));

        $this->assertNotSame($first->id, $second->id);
        $this->assertNull($first->fresh()->active_slot);
        $this->assertNotNull($first->fresh()->voided_at);
        $this->assertSame(1, (int) $second->active_slot);
        $this->assertSame(2, StudentEnrollment::withoutGlobalScopes()->where('student_id', $s->id)->count());
    }

    public function test_duplicate_seat_in_year_branch_level_is_rejected(): void
    {
        $a = $this->enrollStudent($this->branchA);
        $b = $this->enrollStudent($this->branchA);
        $one = $this->ledger()->create($this->attrs($a->id));
        $two = $this->ledger()->create($this->attrs($b->id));
        DB::table('student_enrollments')->where('id', $one->id)->update(['seat_number' => '0001']);

        $this->expectException(QueryException::class);
        DB::table('student_enrollments')->where('id', $two->id)->update(['seat_number' => '0001']);
    }

    public function test_identity_columns_are_immutable(): void
    {
        $s = $this->enrollStudent($this->branchA);
        $e = $this->ledger()->create($this->attrs($s->id));

        foreach ([
            'student_id' => $this->enrollStudent($this->branchA)->id,
            'academic_year_id' => $this->otherYear()->id,
            'study_year_id' => $this->level(2)->id,
            'branch_id' => $this->branchB->id,
            'enrollment_type' => 'INTISAB',
        ] as $column => $value) {
            $row = StudentEnrollment::withoutGlobalScopes()->find($e->id);
            $row->{$column} = $value;
            try {
                $row->save();
                $this->fail("{$column} must be immutable");
            } catch (\LogicException $ex) {
                $this->assertStringContainsString($column, $ex->getMessage());
            }
        }
    }

    public function test_enrollments_are_never_deleted(): void
    {
        $s = $this->enrollStudent($this->branchA);
        $e = $this->ledger()->create($this->attrs($s->id));

        $this->expectException(\LogicException::class);
        $e->delete();
    }

    public function test_mass_delete_is_refused_too(): void
    {
        $s = $this->enrollStudent($this->branchA);
        $this->ledger()->create($this->attrs($s->id));

        $this->expectException(\LogicException::class);
        StudentEnrollment::withoutGlobalScopes()->where('student_id', $s->id)->delete();
    }

    public function test_change_status_writes_an_append_only_change_and_an_audit_entry(): void
    {
        $actor = $this->superAdmin();
        $this->actingAs($actor);
        $s = $this->enrollStudent($this->branchA);
        $e = $this->ledger()->create($this->attrs($s->id));

        $this->ledger()->changeStatus($e, 'SUSPENDED', 'إيقاف قيد بقرار إداري');

        $this->assertSame('SUSPENDED', $e->fresh()->annual_status);
        $change = EnrollmentStatusChange::query()->where('enrollment_id', $e->id)->latest('id')->first();
        $this->assertSame('ENROLLED', $change->from_status);
        $this->assertSame('SUSPENDED', $change->to_status);
        $this->assertSame($actor->id, (int) $change->changed_by);
        $this->assertSame('إيقاف قيد بقرار إداري', $change->reason);
        $audit = DB::table('system_audit_trails')->where('event_type', 'ENROLLMENT_STATUS_CHANGED')->first();
        $this->assertNotNull($audit);
        $this->assertSame('إيقاف قيد بقرار إداري', $audit->reason);

        $this->expectException(\Throwable::class);
        $change->delete();
    }

    public function test_status_change_trigger_blocks_raw_updates(): void
    {
        $s = $this->enrollStudent($this->branchA);
        $e = $this->ledger()->create($this->attrs($s->id));
        $this->ledger()->changeStatus($e, 'SUSPENDED', 'إيقاف مؤقت للقيد');

        $this->expectException(QueryException::class);
        DB::table('enrollment_status_changes')->where('enrollment_id', $e->id)->update(['reason' => 'tamper']);
    }

    public function test_change_status_requires_a_reason_and_a_known_status(): void
    {
        $s = $this->enrollStudent($this->branchA);
        $e = $this->ledger()->create($this->attrs($s->id));

        foreach ([['SUSPENDED', ''], ['SUSPENDED', 'abc'], ['NOT_A_STATUS', 'سبب كافٍ للتغيير']] as [$to, $reason]) {
            try {
                $this->ledger()->changeStatus($e, $to, $reason);
                $this->fail("{$to}/{$reason} must be refused");
            } catch (EnrollmentLedgerException $ex) {
                $this->assertContains($ex->errorCode, ['REASON_REQUIRED', 'STATUS_UNKNOWN']);
            }
        }
        $this->assertSame('ENROLLED', $e->fresh()->annual_status);
        $this->assertSame(0, EnrollmentStatusChange::query()->count());
    }

    public function test_void_requires_a_reason_and_audits(): void
    {
        $this->actingAs($this->superAdmin());
        $s = $this->enrollStudent($this->branchA);
        $e = $this->ledger()->create($this->attrs($s->id));

        try {
            $this->ledger()->void($e, '');
            $this->fail('reason required');
        } catch (EnrollmentLedgerException $ex) {
            $this->assertSame('REASON_REQUIRED', $ex->errorCode);
        }
        $this->ledger()->void($e, 'قيد مكرر بالخطأ');
        $this->assertNotNull(DB::table('system_audit_trails')->where('event_type', 'ENROLLMENT_VOIDED')->first());
        $this->assertTrue($e->fresh()->isVoided());
    }

    public function test_vocabularies(): void
    {
        $this->assertSame(
            ['ENROLLED', 'PROVISIONAL', 'SUSPENDED', 'DISCONTINUED', 'TRANSFERRED', 'PROMOTED', 'HELD_BACK', 'FAILED', 'GRADUATED'],
            StudentEnrollment::STATUSES
        );
        $this->assertSame(['BACKFILL', 'PROMOTION', 'MANUAL', 'REGISTRATION', 'IMPORT'], StudentEnrollment::SOURCES);

        $s = $this->enrollStudent($this->branchA);
        $this->expectException(EnrollmentLedgerException::class);
        $this->ledger()->create($this->attrs($s->id, ['source' => 'WHATEVER']));
    }

    public function test_create_audits_and_is_active(): void
    {
        $this->actingAs($this->superAdmin());
        $s = $this->enrollStudent($this->branchA);
        $e = $this->ledger()->create($this->attrs($s->id));

        $this->assertSame('ENROLLED', $e->annual_status);
        $this->assertNotNull(DB::table('system_audit_trails')->where('event_type', 'ENROLLMENT_CREATED')->where('entity_id', (string) $e->id)->first());
    }

    public function test_active_scope_is_enrolled_and_not_voided(): void
    {
        $this->actingAs($this->superAdmin());
        $a = $this->ledger()->create($this->attrs($this->enrollStudent($this->branchA)->id));
        $b = $this->ledger()->create($this->attrs($this->enrollStudent($this->branchA)->id));
        $c = $this->ledger()->create($this->attrs($this->enrollStudent($this->branchA)->id));
        $p = $this->ledger()->create($this->attrs($this->enrollStudent($this->branchA)->id, ['annual_status' => 'PROVISIONAL']));
        $this->ledger()->changeStatus($b, 'SUSPENDED', 'إيقاف مؤقت للقيد');
        $this->ledger()->void($c, 'قيد خاطئ أُدخل بالخطأ');

        $ids = StudentEnrollment::active()->pluck('id')->all();

        $this->assertSame([$a->id], $ids);
        $this->assertNotContains($p->id, $ids, 'a provisional enrollment is not on the active roster');
    }

    public function test_branch_scope_hides_other_branches(): void
    {
        $a = $this->ledger()->create($this->attrs($this->enrollStudent($this->branchA)->id));
        $b = $this->ledger()->create($this->attrs($this->enrollStudent($this->branchB)->id, ['branch_id' => $this->branchB->id]));

        $this->actingAs($this->userWithRole('branch_manager', $this->branchA));
        $this->assertSame([$a->id], StudentEnrollment::query()->pluck('id')->all());

        $this->actingAs($this->userWithRole('branch_manager', $this->branchB));
        $this->assertSame([$b->id], StudentEnrollment::query()->pluck('id')->all());
    }

    public function test_foreign_keys_restrict(): void
    {
        $s = $this->enrollStudent($this->branchA);
        $this->ledger()->create($this->attrs($s->id));

        $this->expectException(QueryException::class);
        DB::table('students')->where('id', $s->id)->delete();
    }

    public function test_deletion_guard_registry_knows_enrollments(): void
    {
        $tables = collect(config('deletion_guard.entities.academic_years.blockers'))->pluck('table')->all();
        $this->assertContains('student_enrollments', $tables);
    }
}
